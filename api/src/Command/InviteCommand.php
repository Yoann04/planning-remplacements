<?php

namespace App\Command;

use App\Account\AccountMailer;
use App\Account\AccountService;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Inscription par invitation uniquement : crée un lien à usage unique (7 jours par défaut) à transmettre à la personne.
 * Avec une adresse, le compte ne pourra être créé qu'avec celle-ci. Le lien n'est affiché qu'une fois.
 */
#[AsCommand(name: 'app:invite', description: "Crée un lien d'invitation à usage unique")]
final readonly class InviteCommand
{
    public function __construct(private AccountService $accounts, private AccountMailer $mailer)
    {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Adresse de la personne invitée (facultatif)')] ?string $email = null,
        #[Option('Durée de validité en jours')] int $jours = AccountService::INVITATION_DAYS,
    ): int {
        if ($jours < 1 || $jours > 30) {
            $io->error('Durée entre 1 et 30 jours.');

            return 1;
        }
        $token = $this->accounts->invite($email, $jours);
        $io->success(sprintf('Invitation valable %d jours%s. Lien à transmettre (affiché une seule fois) :', $jours, $email ? ' pour '.$email : ''));
        $io->writeln($this->mailer->link('invitation', $token));

        return 0;
    }
}
