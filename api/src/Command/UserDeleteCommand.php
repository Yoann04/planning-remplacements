<?php

namespace App\Command;

use App\Account\AccountService;
use App\Repository\UserRepository;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

/** Suppression définitive d'un compte et de toutes ses données, après confirmation (on retape l'adresse). */
#[AsCommand(name: 'app:user:delete', description: 'Supprime définitivement un compte et toutes ses données')]
final readonly class UserDeleteCommand
{
    public function __construct(private UserRepository $users, private AccountService $accounts)
    {
    }

    public function __invoke(SymfonyStyle $io, #[Argument('Adresse du compte')] string $email): int
    {
        $user = $this->users->findOneBy(['email' => \App\Entity\User::normalize($email)]);
        if (!$user) {
            $io->error('Aucun compte avec cette adresse.');

            return 1;
        }
        $io->warning("Toutes les données de ce compte seront supprimées définitivement (pensez à une sauvegarde : bin/backup).");
        if ($user->getEmail() !== \App\Entity\User::normalize((string) $io->ask("Retapez l'adresse pour confirmer"))) {
            $io->note('Adresse différente : rien n\'est supprimé.');

            return 1;
        }
        $this->accounts->erase($user, "Compte supprimé par l'administrateur");
        $io->success('Compte et données supprimés.');

        return 0;
    }
}
