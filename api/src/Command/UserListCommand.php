<?php

namespace App\Command;

use App\Repository\UserRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Liste des comptes : adresse, date de création, état. Jamais le contenu des plannings (confidentialité par conception :
 * aucune commande d'administration n'affiche les jours, cabinets, infirmières ou pense-bêtes d'une autre personne).
 */
#[AsCommand(name: 'app:user:list', description: 'Liste les comptes (adresse et date de création seulement)')]
final readonly class UserListCommand
{
    public function __construct(private UserRepository $users)
    {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        $rows = array_map(static fn ($u) => [
            $u->getEmail(),
            $u->getCreatedAt()->format('d/m/Y'),
            $u->isDisabled() ? 'désactivé' : ($u->isEmailVerified() ? 'actif' : 'actif, adresse non vérifiée'),
        ], $this->users->findBy([], ['createdAt' => 'ASC']));
        $io->table(['Adresse', 'Créé le', 'État'], $rows);

        return 0;
    }
}
