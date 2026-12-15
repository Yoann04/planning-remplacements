<?php

namespace App\Security;

use App\Entity\RefreshToken;
use App\Entity\User;
use App\Service\Utc;
use Doctrine\ORM\EntityManagerInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * Jetons de connexion (décision du 15/12/2026, voir DECISIONS.md) :
 *  - jeton d'accès JWT court (15 minutes, JWT_TOKEN_TTL), gardé en mémoire par l'application, jamais sur le disque ;
 *  - jeton de renouvellement : cookie HttpOnly + Secure + SameSite=Strict, limité aux routes /api/auth, illisible par le
 *    JavaScript ; seule son empreinte est en base ; renouvelé à chaque usage (rotation), 60 jours avec « Rester connectée ».
 * Hors connexion, rien n'expire côté appareil : au retour du réseau, le cookie redonne un jeton d'accès.
 */
final readonly class TokenService
{
    public const COOKIE = 'planning_refresh';
    public const REMEMBER_DAYS = 60;
    public const SESSION_HOURS = 24;

    public function __construct(
        private JWTTokenManagerInterface $jwt,
        private EntityManagerInterface $em,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    /** Jeton d'accès (la version des jetons du compte y est ajoutée par JwtListener). */
    public function access(User $user): string
    {
        return $this->jwt->create($user);
    }

    /** Nouvelle session sur un appareil : cookie de renouvellement. */
    public function start(User $user, bool $remember, Request $request, ?Uuid $family = null): Cookie
    {
        // Ménage au passage : jetons du compte expirés depuis plus d'un jour (aucune tâche planifiée nécessaire).
        $this->em->createQuery('DELETE FROM App\Entity\RefreshToken r WHERE r.user = :u AND r.expiresAt < :limit')
            ->setParameter('u', $user->getId(), UuidType::NAME)->setParameter('limit', Utc::now($this->clock)->modify('-1 day'), 'datetime_immutable')->execute();
        [, $cookie] = $this->issue($user, $remember, $request, $family ?? Uuid::v7());
        $this->em->flush();

        return $cookie;
    }

    /**
     * Échange le cookie contre un jeton d'accès et un nouveau cookie (rotation).
     *
     * @return array{0: User, 1: string, 2: Cookie}
     *
     * @throws SessionEnded
     */
    public function refresh(Request $request): array
    {
        $now = Utc::now($this->clock);
        $t = $this->find($request);
        if (!$t || $t->isRevoked() || $t->getExpiresAt() <= $now || $t->getUser()->isDisabled()) {
            throw new SessionEnded();
        }
        if ($t->isUsed()) {
            $next = $t->getReplacedBy() ? $this->em->find(RefreshToken::class, $t->getReplacedBy()) : null;
            if ($next instanceof RefreshToken && !$next->isUsed() && !$next->isRevoked()) {
                $next->revoke($now); // réponse perdue (réseau coupé) : le remplaçant n'a jamais servi, on recommence
            } else {
                $this->revokeFamily($t->getFamily(), $now);
                $this->em->flush();
                $this->logger->warning('Jeton de renouvellement réutilisé : toutes les sessions de cet appareil sont fermées.', ['user' => $t->getUser()->getId()->toRfc4122()]);
                throw new SessionEnded();
            }
        }
        [$new, $cookie] = $this->issue($t->getUser(), $t->isRemember(), $request, $t->getFamily());
        $t->markUsed($new->getId(), $now);
        $this->em->flush();

        return [$t->getUser(), $this->access($t->getUser()), $cookie];
    }

    /** Déconnexion de cet appareil : la famille du cookie est révoquée. */
    public function end(Request $request): Cookie
    {
        $t = $this->find($request);
        if ($t) {
            $this->revokeFamily($t->getFamily(), Utc::now($this->clock));
            $this->em->flush();
        }

        return $this->clear($request);
    }

    /** Toutes les sessions du compte (« Se déconnecter de tous les appareils », mot de passe changé, compte désactivé). */
    public function revokeAll(User $user): void
    {
        $user->revokeTokens();
        $this->em->createQuery('UPDATE App\Entity\RefreshToken r SET r.revokedAt = :now WHERE r.user = :u AND r.revokedAt IS NULL')
            ->setParameter('now', Utc::now($this->clock), 'datetime_immutable')->setParameter('u', $user->getId(), UuidType::NAME)->execute();
        $this->em->flush();
    }

    public function clear(Request $request): Cookie
    {
        return $this->cookie('', 1, $request);
    }

    /** @return array{0: RefreshToken, 1: Cookie} */
    private function issue(User $user, bool $remember, Request $request, Uuid $family): array
    {
        $now = Utc::now($this->clock);
        $raw = bin2hex(random_bytes(32));
        $expires = $remember ? $now->modify('+'.self::REMEMBER_DAYS.' days') : $now->modify('+'.self::SESSION_HOURS.' hours');
        $t = new RefreshToken($user, hash('sha256', $raw), $family, $remember, $expires, $now);
        $this->em->persist($t);

        return [$t, $this->cookie($raw, $remember ? $expires->getTimestamp() : 0, $request)];
    }

    private function find(Request $request): ?RefreshToken
    {
        $raw = $request->cookies->get(self::COOKIE);
        if (!\is_string($raw) || !preg_match('/^[0-9a-f]{64}$/', $raw)) {
            return null;
        }

        return $this->em->getRepository(RefreshToken::class)->findOneBy(['tokenHash' => hash('sha256', $raw)]);
    }

    private function revokeFamily(Uuid $family, \DateTimeImmutable $now): void
    {
        foreach ($this->em->getRepository(RefreshToken::class)->findBy(['family' => $family]) as $t) {
            $t->revoke($now);
        }
    }

    /** Cookie limité aux routes /api/auth de cette instance (l'application et la démo ont des chemins différents). */
    private function cookie(string $value, int $expire, Request $request): Cookie
    {
        return Cookie::create(self::COOKIE, $value, $expire, $request->getBasePath().'/api/auth', null, $request->isSecure(), true, false, Cookie::SAMESITE_STRICT);
    }
}
