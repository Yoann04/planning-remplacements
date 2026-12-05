<?php

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:demo:seed', description: 'Instance de démo : crée le compte de démo et ses données fictives (refuse si elles existent déjà)')]
final class DemoSeedCommand extends DemoCommand
{
    public function __invoke(SymfonyStyle $io): int
    {
        $user = $this->demoUser($io);
        if (!$user) {
            return 1;
        }
        if ($this->seeder->hasData($user)) {
            $io->warning('Le compte de démo a déjà des données. Utilisez app:demo:reset pour les recréer.');

            return 1;
        }

        return $this->report($io, $user, $this->seeder->seed($user, $this->today->date()), 'Données créées');
    }
}
