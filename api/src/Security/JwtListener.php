<?php

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTCreatedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTDecodedEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Events;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Révocation des jetons d'accès : chaque jeton porte la version des jetons du compte (« tv ») ; un jeton d'une ancienne
 * version, ou d'un compte désactivé ou supprimé, est refusé. Les jetons émis avant le 15/12/2026 n'ont pas ce champ :
 * acceptés jusqu'à leur expiration tant que le compte n'a jamais demandé de déconnexion générale (version 0).
 */
final readonly class JwtListener
{
    public function __construct(private UserRepository $users)
    {
    }

    #[AsEventListener(event: Events::JWT_CREATED)]
    public function onCreated(JWTCreatedEvent $event): void
    {
        $user = $event->getUser();
        if ($user instanceof User) {
            $event->setData([...$event->getData(), 'tv' => $user->getTokenVersion()]);
        }
    }

    #[AsEventListener(event: Events::JWT_DECODED)]
    public function onDecoded(JWTDecodedEvent $event): void
    {
        $p = $event->getPayload();
        $user = \is_string($p['username'] ?? null) ? $this->users->findOneBy(['email' => $p['username']]) : null;
        if (!$user || $user->isDisabled() || (int) ($p['tv'] ?? 0) !== $user->getTokenVersion()) {
            $event->markAsInvalid();
        }
    }
}
