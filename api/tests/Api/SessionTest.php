<?php

namespace App\Tests\Api;

use App\Repository\UserRepository;
use App\Security\TokenService;
use App\Tests\ApiTestCase;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Symfony\Component\BrowserKit\Cookie;

/**
 * Jetons de connexion (15/12/2026) : jeton d'accès court + cookie de renouvellement HttpOnly avec rotation,
 * révocation par version, déconnexion de tous les appareils, compte désactivé, anciens jetons de 30 jours.
 */
final class SessionTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createUser();
    }

    private function login(bool $remember = true): array
    {
        $r = $this->api('POST', '/api/login', ['email' => 'infirmiere@exemple.fr', 'password' => self::PASSWORD, 'remember' => $remember]);
        self::assertResponseIsSuccessful();

        return $r;
    }

    private function cookie(): ?Cookie
    {
        return $this->client->getCookieJar()->get(TokenService::COOKIE, '/api/auth', 'localhost');
    }

    private function refresh(): array
    {
        return $this->api('POST', '/api/auth/refresh', []);
    }

    /** Appel avec un jeton d'accès donné (sans toucher au jeton gardé par ApiTestCase). */
    private function withToken(string $token, string $method, string $uri): int
    {
        $this->client->request($method, $uri, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], content: '{}');

        return $this->client->getResponse()->getStatusCode();
    }

    public function testLoginGivesAShortAccessTokenAndAProtectedRenewalCookie(): void
    {
        $r = $this->login();
        $payload = static::getContainer()->get(JWTEncoderInterface::class)->decode($r['token']);
        self::assertSame(900, $payload['exp'] - $payload['iat'], "Jeton d'accès : 15 minutes");
        self::assertSame(0, $payload['tv']);

        $set = $this->client->getResponse()->headers->getCookies()[0];
        self::assertSame(TokenService::COOKIE, $set->getName());
        self::assertTrue($set->isHttpOnly(), 'Illisible par le JavaScript');
        self::assertSame('strict', $set->getSameSite(), "Jamais envoyé depuis un autre site");
        self::assertSame('/api/auth', $set->getPath(), 'Envoyé seulement aux routes de session');
        self::assertSame(strtotime('2026-11-15 10:00:00 Europe/Paris') + 60 * 86400, $set->getExpiresTime(), '« Rester connectée » : 60 jours');
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $set->getValue());
        self::assertNotContains($set->getValue(), static::getContainer()->get('doctrine')->getConnection()->fetchFirstColumn('SELECT token_hash FROM refresh_token'), 'Seule son empreinte est en base');

        $this->client->getCookieJar()->clear();
        $this->login(false);
        self::assertSame(0, $this->client->getResponse()->headers->getCookies()[0]->getExpiresTime(), 'Sans « Rester connectée » : oublié à la fermeture');
    }

    public function testRenewalRotatesTheCookieAndGivesANewAccessToken(): void
    {
        $this->login();
        $first = $this->cookie()->getValue();
        $r = $this->refresh();
        self::assertResponseIsSuccessful();
        self::assertSame(200, $this->withToken($r['token'], 'GET', '/api/planning'));
        self::assertNotSame($first, $this->cookie()->getValue(), 'Nouveau cookie à chaque renouvellement');
    }

    public function testReusingAnOldCookieAfterItsReplacementWasUsedClosesTheSessions(): void
    {
        $this->login();
        $stolen = $this->cookie()->getValue();
        $this->refresh(); // l'appareil légitime renouvelle…
        $this->refresh(); // … et utilise le nouveau cookie
        $legit = $this->cookie()->getValue();

        // Quelqu'un rejoue l'ancien cookie : toute la famille est révoquée, y compris le cookie légitime.
        $this->client->getCookieJar()->set(new Cookie(TokenService::COOKIE, $stolen, null, '/api/auth', 'localhost'));
        $r = $this->refresh();
        self::assertSame(401, $this->httpStatus());
        self::assertSame('Session expirée : reconnectez-vous.', $r['error']);
        $this->client->getCookieJar()->set(new Cookie(TokenService::COOKIE, $legit, null, '/api/auth', 'localhost'));
        $this->refresh();
        self::assertSame(401, $this->httpStatus());
    }

    public function testLostResponseDuringRenewalDoesNotDisconnect(): void
    {
        $this->login();
        $old = $this->cookie()->getValue();
        $this->refresh(); // réponse perdue (réseau coupé) : l'appareil n'a jamais reçu le nouveau cookie
        $this->client->getCookieJar()->set(new Cookie(TokenService::COOKIE, $old, null, '/api/auth', 'localhost'));
        $this->refresh();
        self::assertResponseIsSuccessful("Le remplaçant n'ayant jamais servi, l'appareil peut recommencer");
    }

    public function testLogoutAndExpiry(): void
    {
        $this->login();
        $this->api('POST', '/api/auth/logout', []);
        self::assertSame(204, $this->httpStatus());
        $this->refresh();
        self::assertSame(401, $this->httpStatus(), 'Après déconnexion, plus de renouvellement');

        $this->login(false);
        static::mockTime('2026-11-17 10:00:00 Europe/Paris'); // plus de 24 heures après, sans « Rester connectée »
        $this->refresh();
        self::assertSame(401, $this->httpStatus());
    }

    public function testExpiredAccessTokenIsRefused(): void
    {
        $expired = static::getContainer()->get(JWTEncoderInterface::class)->encode(['username' => 'infirmiere@exemple.fr', 'roles' => ['ROLE_USER'], 'tv' => 0, 'iat' => time() - 1000, 'exp' => time() - 100]);
        self::assertSame(401, $this->withToken($expired, 'GET', '/api/planning'), 'Jeton de plus de 15 minutes');
        $forged = substr($this->login()['token'], 0, -4).'abcd';
        self::assertSame(401, $this->withToken($forged, 'GET', '/api/planning'), 'Signature fausse');
    }

    public function testLogoutEverywhereRevokesAllTokens(): void
    {
        $phone = $this->login();
        $phoneCookie = $this->cookie()->getValue();
        $this->client->getCookieJar()->clear();
        $computer = $this->login();

        self::assertSame(204, $this->withToken($computer['token'], 'POST', '/api/auth/logout-all'));
        self::assertSame(401, $this->withToken($phone['token'], 'GET', '/api/planning'), "Jeton d'accès du téléphone refusé tout de suite");
        self::assertSame(401, $this->withToken($computer['token'], 'GET', '/api/planning'));
        $this->client->getCookieJar()->set(new Cookie(TokenService::COOKIE, $phoneCookie, null, '/api/auth', 'localhost'));
        $this->refresh();
        self::assertSame(401, $this->httpStatus(), 'Plus de renouvellement possible');
        $this->login();
        self::assertSame(1, static::getContainer()->get(JWTEncoderInterface::class)->decode($this->api('POST', '/api/auth/refresh', [])['token'])['tv']);
    }

    public function testDisabledAccountCannotLogInNorRenew(): void
    {
        $r = $this->login();
        $users = static::getContainer()->get(UserRepository::class);
        $u = $users->findOneBy(['email' => 'infirmiere@exemple.fr']);
        $u->setDisabled(true, new \DateTimeImmutable());
        $this->em()->flush();

        self::assertSame(401, $this->withToken($r['token'], 'GET', '/api/planning'));
        $this->refresh();
        self::assertSame(401, $this->httpStatus());
        $r = $this->api('POST', '/api/login', ['email' => 'infirmiere@exemple.fr', 'password' => self::PASSWORD]);
        self::assertSame("Ce compte est désactivé. Contactez l'administrateur.", $r['error']);
        $r = $this->api('POST', '/api/login', ['email' => 'infirmiere@exemple.fr', 'password' => 'mauvais']);
        self::assertSame('Adresse e-mail ou mot de passe incorrect.', $r['error'], 'Sans le bon mot de passe, rien ne dit que le compte est désactivé');
    }

    public function testConnectionsOpenedBeforeTheChangeKeepWorking(): void
    {
        // Ancien jeton de 30 jours, sans version : accepté, et échangé contre un cookie de renouvellement.
        $u = static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'infirmiere@exemple.fr']);
        $legacy = static::getContainer()->get(JWTEncoderInterface::class)->encode(['username' => $u->getEmail(), 'roles' => ['ROLE_USER'], 'iat' => time(), 'exp' => time() + 30 * 86400]);
        self::assertSame(200, $this->withToken($legacy, 'GET', '/api/planning'));
        self::assertSame(200, $this->withToken($legacy, 'POST', '/api/auth/session'));
        $this->refresh();
        self::assertResponseIsSuccessful();

        // Après « Se déconnecter de tous les appareils », les anciens jetons sont refusés aussi.
        $this->withToken($legacy, 'POST', '/api/auth/logout-all');
        self::assertSame(401, $this->withToken($legacy, 'GET', '/api/planning'));
    }

    public function testSessionRoutesOnlyAcceptJson(): void
    {
        $this->login();
        $this->client->request('POST', '/api/auth/refresh', ['a' => 'b']); // formulaire envoyé par un autre site
        self::assertSame(415, $this->httpStatus());
    }
}
