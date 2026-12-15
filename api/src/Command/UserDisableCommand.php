<?php

namespace App\Command;

use App\Repository\UserRepository;
use App\Security\TokenService;
use App\Service\Utc;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Désactive un compte (plus de connexion, toutes les sessions fermées, données gardées) ou le réactive (--reactiver). */
#[AsCommand(name: 'app:user:disable', description: 'Désactive (ou réactive) un compte, sans supprimer ses données')]
final readonly class UserDisableCommand
{
    public function __construct(private UserRepository $users, private TokenService $tokens, private EntityManagerInterface $em, private ClockInterface $clock, private LoggerInterface $logger)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('Adresse du compte')] string $email, #[Option('Réactiver le compte')] bool $reactiver = false): int
    {
        $user = $this->users->findOneBy(['email' => \App\Entity\User::normalize($email)]);
        if (!$user) {
            $io->error('Aucun compte avec cette adresse.');

            return 1;
        }
        $user->setDisabled(!$reactiver, Utc::now($this->clock));
        if (!$reactiver) {
            $this->tokens->revokeAll($user);
        }
        $this->em->flush();
        $this->logger->notice($reactiver ? 'Compte réactivé' : 'Compte désactivé', ['user' => $user->getId()->toRfc4122()]);
        $io->success($reactiver ? 'Compte réactivé.' : 'Compte désactivé : plus de connexion possible, toutes ses sessions sont fermées.');

        return 0;
    }
}
