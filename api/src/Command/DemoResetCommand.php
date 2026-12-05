<?php

namespace App\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:demo:reset', description: 'Instance de démo : efface les données du compte de démo et les recrée (dates recalculées à partir d\'aujourd\'hui)')]
final class DemoResetCommand extends DemoCommand
{
    public function __invoke(SymfonyStyle $io): int
    {
        $user = $this->demoUser($io);
        if (!$user) {
            return 1;
        }
        $this->seeder->wipe($user);

        return $this->report($io, $user, $this->seeder->seed($user, $this->today->date()), 'Données recréées');
    }
}
