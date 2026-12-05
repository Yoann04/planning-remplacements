<?php

namespace App\Command;

use App\Entity\Nurse;
use App\Repository\NurseRepository;
use App\Service\Today;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Rappel de fin de contrat par e-mail, lancé une fois par jour (tâche planifiée AlwaysData).
 * Un e-mail par compte, listant les contrats qui se terminent dans les REMIND_DAYS jours ; un seul e-mail
 * par date de fin (une nouvelle date redéclenche un rappel). Aucune donnée de santé : prénom, cabinet, date.
 */
#[AsCommand(name: 'app:contracts:remind', description: 'Envoie les rappels de fin de contrat (5 jours avant) par e-mail')]
final readonly class ContractRemindCommand
{
    public const REMIND_DAYS = 5;
    private const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    public function __construct(
        private NurseRepository $nurses,
        private EntityManagerInterface $em,
        private MailerInterface $mailer,
        private Today $today,
        #[Autowire('%env(default::MAILER_FROM)%')] private ?string $from,
        #[Autowire('%env(default::DEFAULT_URI)%')] private ?string $appUrl,
    ) {
    }

    public function __invoke(SymfonyStyle $io, #[Option('Affiche les rappels sans envoyer ni marquer')] bool $dryRun = false): int
    {
        $today = $this->today->date();
        $byOwner = [];
        foreach ($this->nurses->findContractsToRemind($today, self::REMIND_DAYS) as $n) {
            $byOwner[$n->getOwner()->getEmail()][] = $n;
        }
        if (!$byOwner) {
            $io->writeln('Aucun rappel à envoyer.');

            return 0;
        }
        if (!$dryRun && !filter_var((string) $this->from, \FILTER_VALIDATE_EMAIL)) {
            $io->error('MAILER_FROM manquant ou invalide (adresse d\'envoi des rappels, dans .env.local).');

            return 1;
        }
        foreach ($byOwner as $to => $list) {
            $lines = array_map(fn (Nurse $n) => '- '.$n->getName().' ('.$n->getCabinet()->getName().') : '.$this->when($n->getContractEnd(), $today), $list);
            $subject = 1 === \count($list)
                ? 'Fin de contrat '.$this->in($list[0]->getContractEnd(), $today).' : '.$list[0]->getName()
                : \count($list).' contrats se terminent bientôt';
            $body = "Bonjour,\n\nPensez au renouvellement :\n\n".implode("\n", $lines)
                ."\n\nPour mettre à jour la date : Mon activité, le cabinet, puis la section « Contrats ».\n"
                .($this->appUrl ? $this->appUrl."\n" : '')
                ."\nMessage automatique de votre planning.";
            if ($dryRun) {
                $io->writeln("[essai] $to : $subject");
                continue;
            }
            $this->mailer->send((new Email())->from((string) $this->from)->to($to)->subject($subject)->text($body));
            foreach ($list as $n) {
                $n->markReminded();
            }
            $this->em->flush();
            $io->writeln("Rappel envoyé à $to : $subject");
        }

        return 0;
    }

    private function in(\DateTimeImmutable $end, \DateTimeImmutable $today): string
    {
        $d = (int) $today->diff($end)->format('%r%a');

        return 0 === $d ? "aujourd'hui" : (1 === $d ? 'demain' : "dans $d jours");
    }

    private function when(\DateTimeImmutable $end, \DateTimeImmutable $today): string
    {
        $day = (int) $end->format('j');

        return $this->in($end, $today).', le '.(1 === $day ? '1er' : $day).' '.self::MONTHS[(int) $end->format('n') - 1].' '.$end->format('Y');
    }
}
