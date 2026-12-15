<?php

namespace App\Tests\Api;

use App\Account\AccountMailer;
use App\Account\AccountService;
use App\Repository\UserRepository;
use App\Tests\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;

/**
 * Comptes (15/12/2026) : inscription par invitation seulement, mot de passe oublié, vérification d'adresse,
 * changement de mot de passe ou d'adresse, export, suppression. Aujourd'hui = 15/11/2026 10:00 (voir ApiTestCase).
 */
final class AccountTest extends ApiTestCase
{
    private const NEW_PASSWORD = 'une phrase assez longue';

    private function command(string $name, array $args = [], array $inputs = []): CommandTester
    {
        $t = new CommandTester((new Application(static::$kernel))->find($name));
        $t->setInputs($inputs);
        $t->execute($args);

        return $t;
    }

    /** Lance app:invite et renvoie le jeton contenu dans le lien affiché. */
    private function invite(?string $email = null, int $days = 7): string
    {
        $t = $this->command('app:invite', array_filter(['email' => $email, '--jours' => $days]));
        self::assertSame(0, $t->getStatusCode(), $t->getDisplay());
        self::assertMatchesRegularExpression('~http://localhost/#invitation=([0-9a-f]{64})~', $t->getDisplay());
        preg_match('~#invitation=([0-9a-f]{64})~', $t->getDisplay(), $m);

        return $m[1];
    }

    /** Jeton contenu dans le dernier e-mail envoyé (lien « #action=… »). */
    private function tokenFromMail(string $action): string
    {
        $all = self::getMailerMessages();
        $mail = end($all);
        self::assertInstanceOf(Email::class, $mail);
        self::assertMatchesRegularExpression("~#$action=([0-9a-f]{64})~", $mail->getTextBody());
        preg_match("~#$action=([0-9a-f]{64})~", $mail->getTextBody(), $m);

        return $m[1];
    }

    public function testInvitationIsTheOnlyWayToCreateAnAccount(): void
    {
        $token = $this->invite('Marie.Dupont@Exemple.fr ');
        self::assertSame(['email' => 'marie.dupont@exemple.fr'], $this->api('POST', '/api/auth/invitation', ['token' => $token]));

        // Mot de passe trop court, trop courant ou contenant l'adresse : refusé, invitation toujours valable.
        foreach (['court', 'motdepasse123', 'marie.dupont 2026'] as $bad) {
            $r = $this->api('POST', '/api/auth/signup', ['token' => $token, 'password' => $bad]);
            self::assertSame(422, $this->httpStatus(), $bad);
        }
        self::assertSame('Le mot de passe doit faire au moins 12 caractères.', $this->api('POST', '/api/auth/signup', ['token' => $token, 'password' => 'court'])['error']);

        // L'adresse prévue par l'invitation s'impose, même si une autre est envoyée.
        $r = $this->api('POST', '/api/auth/signup', ['token' => $token, 'email' => 'autre@exemple.fr', 'password' => self::NEW_PASSWORD]);
        self::assertSame(201, $this->httpStatus());
        self::assertSame('marie.dupont@exemple.fr', $r['email']);
        self::assertResponseHasCookie('planning_refresh', '/api/auth');
        self::assertSame(200, $this->statusWith('GET', '/api/planning', $r['token']), 'Compte ouvert sur cet appareil');
        self::assertTrue(static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'marie.dupont@exemple.fr'])->isEmailVerified(), "Invitation adressée par l'administrateur : adresse vérifiée");

        // À usage unique.
        $this->api('POST', '/api/auth/signup', ['token' => $token, 'password' => self::NEW_PASSWORD]);
        self::assertSame(422, $this->httpStatus());
        self::assertSame(['error' => "Cette invitation n'est plus valable. Demandez-en une nouvelle à l'administrateur."], $this->api('POST', '/api/auth/invitation', ['token' => $token]));

        // Sans invitation valable : rien.
        $this->api('POST', '/api/auth/signup', ['token' => str_repeat('a', 64), 'email' => 'x@exemple.fr', 'password' => self::NEW_PASSWORD]);
        self::assertSame(422, $this->httpStatus());
    }

    public function testInvitationExpiresAndOpenInvitationNeedsAVerifiedAddress(): void
    {
        $late = $this->invite(null, 1);
        static::mockTime('2026-11-16 11:00:00 Europe/Paris');
        $this->api('POST', '/api/auth/invitation', ['token' => $late]);
        self::assertSame(422, $this->httpStatus(), 'Expirée après 1 jour');

        $open = $this->invite();
        self::assertSame(['email' => null], $this->api('POST', '/api/auth/invitation', ['token' => $open]));
        $this->createUser('deja@exemple.fr');
        $r = $this->api('POST', '/api/auth/signup', ['token' => $open, 'email' => 'Deja@Exemple.fr', 'password' => self::NEW_PASSWORD]);
        self::assertStringStartsWith('Un compte existe déjà', $r['error'], 'Adresse unique, majuscules ignorées');

        $r = $this->api('POST', '/api/auth/signup', ['token' => $open, 'email' => 'libre@exemple.fr', 'password' => self::NEW_PASSWORD]);
        self::assertSame(201, $this->httpStatus());
        self::assertFalse(static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'libre@exemple.fr'])->isEmailVerified());
        $token = $this->tokenFromMail('verifier');
        self::assertSame(['email' => 'libre@exemple.fr'], $this->api('POST', '/api/auth/verify', ['token' => $token]));
        self::assertTrue(static::getContainer()->get(UserRepository::class)->findOneBy(['email' => 'libre@exemple.fr'])->isEmailVerified());
        $this->api('POST', '/api/auth/verify', ['token' => $token]);
        self::assertSame(422, $this->httpStatus(), 'Lien à usage unique');
    }

    public function testForgottenPasswordWithoutRevealingAccounts(): void
    {
        $user = $this->createUser();
        $user->markEmailVerified(new \DateTimeImmutable());
        $this->em()->flush();
        $this->loginAs();
        $oldToken = $this->api('POST', '/api/login', ['email' => 'infirmiere@exemple.fr', 'password' => self::PASSWORD])['token'];

        $known = $this->api('POST', '/api/auth/forgot', ['email' => ' Infirmiere@Exemple.fr']);
        self::assertSame(202, $this->httpStatus());
        self::assertEmailCount(1);
        $token = $this->tokenFromMail('reinitialiser');
        $unknown = $this->api('POST', '/api/auth/forgot', ['email' => 'personne@exemple.fr']);
        self::assertSame($known, $unknown, 'Même réponse : rien ne dit si le compte existe');
        self::assertEmailCount(0, message: 'Aucun e-mail pour une adresse inconnue');

        $this->api('POST', '/api/auth/reset', ['token' => $token, 'password' => '123456789012']);
        self::assertSame(422, $this->httpStatus(), 'Mot de passe trop courant');
        self::assertSame(['message' => 'Mot de passe changé. Connectez-vous avec le nouveau.'], $this->api('POST', '/api/auth/reset', ['token' => $token, 'password' => self::NEW_PASSWORD]));
        self::assertSame(401, $this->statusWith('GET', '/api/planning', $oldToken), 'Toutes les sessions sont fermées');
        $this->api('POST', '/api/login', ['email' => 'infirmiere@exemple.fr', 'password' => self::NEW_PASSWORD]);
        self::assertResponseIsSuccessful();
        $this->api('POST', '/api/auth/reset', ['token' => $token, 'password' => 'encore une autre phrase']);
        self::assertSame(422, $this->httpStatus(), 'Lien à usage unique');
    }

    public function testResetLinkExpiresAfterOneHourAndANewRequestCancelsTheOldOne(): void
    {
        $user = $this->createUser();
        $user->markEmailVerified(new \DateTimeImmutable());
        $this->em()->flush();
        $this->api('POST', '/api/auth/forgot', ['email' => 'infirmiere@exemple.fr']);
        $first = $this->tokenFromMail('reinitialiser');
        $this->api('POST', '/api/auth/forgot', ['email' => 'infirmiere@exemple.fr']);
        $second = $this->tokenFromMail('reinitialiser');
        $this->api('POST', '/api/auth/reset', ['token' => $first, 'password' => self::NEW_PASSWORD]);
        self::assertSame(422, $this->httpStatus(), "L'ancien lien ne marche plus");
        static::mockTime('2026-11-15 11:01:00 Europe/Paris');
        $this->api('POST', '/api/auth/reset', ['token' => $second, 'password' => self::NEW_PASSWORD]);
        self::assertSame(422, $this->httpStatus(), 'Expiré après 1 heure');
    }

    public function testChangePasswordKeepsThisDeviceAndClosesTheOthers(): void
    {
        $this->createUser();
        $other = $this->api('POST', '/api/login', ['email' => 'infirmiere@exemple.fr', 'password' => self::PASSWORD])['token'];
        $this->loginAs();
        $r = $this->api('PUT', '/api/me/password', ['current' => 'mauvais', 'password' => self::NEW_PASSWORD]);
        self::assertSame([422, 'Mot de passe actuel incorrect.'], [$this->httpStatus(), $r['error']]);
        $r = $this->api('PUT', '/api/me/password', ['current' => self::PASSWORD, 'password' => self::NEW_PASSWORD]);
        self::assertResponseIsSuccessful();
        self::assertSame(200, $this->statusWith('GET', '/api/planning', $r['token']), 'Cet appareil reste connecté');
        self::assertSame(401, $this->statusWith('GET', '/api/planning', $other), "L'autre appareil doit se reconnecter");
    }

    public function testChangeEmailOnlyAfterClickingTheLink(): void
    {
        $this->createUser();
        $this->createUser('prise@exemple.fr');
        $this->loginAs();
        $r = $this->api('PUT', '/api/me/email', ['current' => self::PASSWORD, 'email' => 'prise@exemple.fr']);
        self::assertSame('Cette adresse ne peut pas être utilisée.', $r['error']);
        $this->api('PUT', '/api/me/email', ['current' => self::PASSWORD, 'email' => 'Nouvelle@Exemple.fr']);
        self::assertSame(202, $this->httpStatus());
        self::assertEmailAddressContains(self::getMailerMessage(), 'To', 'nouvelle@exemple.fr');
        $link = $this->tokenFromMail('verifier');
        self::assertSame('nouvelle@exemple.fr', $this->api('GET', '/api/me')['pendingEmail']);
        $this->api('POST', '/api/login', ['email' => 'nouvelle@exemple.fr', 'password' => self::PASSWORD]);
        self::assertSame(401, $this->httpStatus(), 'Pas encore active');

        self::assertSame(['email' => 'nouvelle@exemple.fr'], $this->api('POST', '/api/auth/verify', ['token' => $link]));
        $this->api('POST', '/api/login', ['email' => 'nouvelle@exemple.fr', 'password' => self::PASSWORD]);
        self::assertResponseIsSuccessful();
        $this->api('POST', '/api/login', ['email' => 'infirmiere@exemple.fr', 'password' => self::PASSWORD]);
        self::assertSame(401, $this->httpStatus());
    }

    public function testExportContainsAllHerDataAndNoSecret(): void
    {
        $this->createUser();
        $this->loginAs();
        [$cab] = $this->cabinet('Les Tilleuls', ['Hélène A.']);
        $this->api('POST', '/api/notes', ['scope' => 'cabinet', 'cabinetId' => $cab, 'text' => 'Clé chez la pharmacie']);
        $this->client->request('GET', '/api/me/export', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$this->api('POST', '/api/login', ['email' => 'infirmiere@exemple.fr', 'password' => self::PASSWORD])['token']]);
        $res = $this->client->getResponse();
        self::assertStringContainsString('attachment; filename="mon-planning-', (string) $res->headers->get('Content-Disposition'));
        $json = $res->getContent();
        $data = json_decode($json, true);
        self::assertSame('infirmiere@exemple.fr', $data['compte']['email']);
        self::assertSame(['Les Tilleuls'], array_column($data['planning']['cabinets'], 'name'));
        self::assertSame('Clé chez la pharmacie', $data['planning']['notes'][0]['text']);
        self::assertStringNotContainsString('$2y$', $json, 'Pas de mot de passe haché');
        self::assertStringNotContainsStringIgnoringCase('password', $json);
        self::assertStringNotContainsStringIgnoringCase('token', $json);
    }

    public function testDeletingTheAccountReallyDeletesEverythingAndOnlyHers(): void
    {
        $this->createUser();
        $this->createUser('autre@exemple.fr');
        $this->loginAs('autre@exemple.fr');
        $this->cabinet('Cabinet de l\'autre', ['Anne']);
        $this->loginAs();
        [$cab, $n] = $this->cabinet('Les Tilleuls', ['Hélène A.']);
        $this->api('POST', '/api/days', ['dates' => ['2026-11-20'], 'cabinetId' => $cab, 'nurseId' => $n['Hélène A.'], 'slot' => 'full']);
        $this->api('PUT', '/api/rests/2026-11-21', ['slot' => 'full']);
        $this->api('POST', '/api/notes', ['scope' => 'day', 'date' => '2026-11-20', 'text' => 'Clé']);
        $this->api('POST', '/api/events', ['dates' => ['2026-11-22'], 'slot' => 'full', 'label' => '']);
        $this->api('DELETE', '/api/rests/2026-11-21'); // laisse une trace de suppression
        $this->api('POST', '/api/sync', ['ops' => [['opId' => \Symfony\Component\Uid\Uuid::v7()->toRfc4122(), 'at' => '2026-11-15T09:00:00.000+01:00', 'type' => 'settings', 'action' => 'put', 'id' => null, 'data' => ['zone' => 'B']]]]);

        $this->api('DELETE', '/api/me', ['current' => 'mauvais']);
        self::assertSame(422, $this->httpStatus(), 'Mot de passe redemandé');
        $this->api('DELETE', '/api/me', ['current' => self::PASSWORD]);
        self::assertSame(204, $this->httpStatus());

        $conn = $this->em()->getConnection();
        foreach (['note', 'work_day', 'rest', 'personal_event', 'nurse', 'cabinet', 'undo_log', 'tombstone', 'sync_op', 'refresh_token', 'account_token'] as $table) {
            $owner = \in_array($table, ['refresh_token', 'account_token'], true) ? 'user_id' : 'owner_id';
            self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM $table t JOIN app_user u ON u.id = t.$owner WHERE u.email = 'infirmiere@exemple.fr'"), $table);
        }
        self::assertSame(['autre@exemple.fr'], $conn->fetchFirstColumn('SELECT email FROM app_user'));
        self::assertSame(1, (int) $conn->fetchOne('SELECT COUNT(*) FROM cabinet'), "Les données de l'autre compte restent");
        self::assertSame(0, (int) $conn->fetchOne("SELECT COUNT(*) FROM work_day"));
        $this->api('POST', '/api/login', ['email' => 'infirmiere@exemple.fr', 'password' => self::PASSWORD]);
        self::assertSame(401, $this->httpStatus());
    }

    public function testAdminCommands(): void
    {
        $this->createUser();
        $list = $this->command('app:user:list')->getDisplay();
        self::assertStringContainsString('infirmiere@exemple.fr', $list);
        self::assertMatchesRegularExpression('~\d{2}/\d{2}/\d{4}~', $list, 'Date de création');
        self::assertStringNotContainsString('Cabinet', $list, 'Jamais le contenu des plannings');

        // Désactiver puis réactiver.
        $this->command('app:user:disable', ['email' => 'infirmiere@exemple.fr']);
        $this->api('POST', '/api/login', ['email' => 'infirmiere@exemple.fr', 'password' => self::PASSWORD]);
        self::assertSame(401, $this->httpStatus());
        self::assertStringContainsString('désactivé', $this->command('app:user:list')->getDisplay());
        $this->command('app:user:disable', ['email' => 'infirmiere@exemple.fr', '--reactiver' => true]);
        $this->loginAs();
        $this->cabinet('Les Tilleuls');

        // Supprimer : il faut retaper l'adresse.
        self::assertSame(1, $this->command('app:user:delete', ['email' => 'infirmiere@exemple.fr'], ['autre@exemple.fr'])->getStatusCode());
        self::assertSame(0, $this->command('app:user:delete', ['email' => 'infirmiere@exemple.fr'], ['infirmiere@exemple.fr'])->getStatusCode());
        self::assertSame(0, (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM cabinet'));

        // Création en ligne de commande : même règle de mot de passe.
        $t = $this->command('app:user:create', ['email' => 'nouvelle@exemple.fr'], ['motdepasse123', 'motdepasse123']);
        self::assertSame(1, $t->getStatusCode());
        self::assertStringContainsString('trop courant', $t->getDisplay());
    }

    public function testNothingIsSentWhenAccountEmailsAreOff(): void
    {
        // Réglage de la production pour l'instant (ACCOUNT_EMAILS=0).
        $user = $this->createUser();
        $user->markEmailVerified(new \DateTimeImmutable());
        $this->em()->flush();
        $c = static::getContainer();
        $off = new AccountMailer($c->get('mailer.mailer'), 'x@planning.test', 'http://localhost', false);
        $service = new AccountService($this->em(), $c->get(UserRepository::class), $c->get('security.user_password_hasher'), $c->get(\App\Security\PasswordPolicy::class),
            $c->get(\App\Security\TokenService::class), $off, $c->get(\App\Service\PlanningSnapshot::class), $c->get(\Psr\Clock\ClockInterface::class), $c->get('logger'));
        $service->requestReset('infirmiere@exemple.fr');
        self::assertEmailCount(0);
        $this->expectExceptionMessage("Le changement d'adresse n'est pas encore disponible");
        $service->requestEmailChange($user, self::PASSWORD, 'nouvelle@exemple.fr');
    }

    public function testPublicAccountRoutesAreRateLimited(): void
    {
        for ($i = 0; $i < 10; ++$i) {
            $this->api('POST', '/api/auth/forgot', ['email' => "x$i@exemple.fr"]);
        }
        $r = $this->api('POST', '/api/auth/forgot', ['email' => 'y@exemple.fr']);
        self::assertSame(429, $this->httpStatus());
        self::assertSame('Trop de demandes. Réessayez dans quelques minutes.', $r['error']);
        self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
    }

    private function statusWith(string $method, string $uri, string $token): int
    {
        $this->client->request($method, $uri, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        return $this->client->getResponse()->getStatusCode();
    }
}
