<?php

namespace App\Service;

use App\Entity\Cabinet;
use App\Entity\Note;
use App\Entity\Nurse;
use App\Entity\PersonalEvent;
use App\Entity\Rest;
use App\Entity\SyncOp;
use App\Entity\Tombstone;
use App\Entity\UndoLog;
use App\Entity\User;
use App\Entity\WorkDay;
use App\Enum\Slot;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Données fictives réalistes pour l'instance de démonstration (et les fixtures de développement).
 * Tout est calculé à partir d'« aujourd'hui » : 3 mois passés, le mois en cours et 3 mois à venir,
 * pour que la démo ait toujours des jours faits et des jours prévus. Aucun nom ni lieu réel, aucune donnée de santé.
 * Ne touche qu'aux lignes de l'utilisateur donné.
 */
final class DemoSeeder
{
    /** Semaines types (lundi → dimanche). R = repos ; X/Y = matin cabinet X, après-midi cabinet Y ; r/X = repos le matin, X l'après-midi. */
    private const WEEKS = [
        ['TI', 'TI', 'TI', 'TI', 'TI', 'R', 'R'],
        ['PO', 'PO', 'PO', 'SR', 'SR', 'SR', 'R'],
        ['TI', 'TI', 'PO', 'TI/PO', 'PO', 'R', 'R'],
        ['SR', 'SR', 'SR', 'SR', 'r/SR', 'R', 'R'],
        [null, null, 'PO', 'PO', 'PO', 'R', 'R'],
    ];

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    /**
     * Supprime toutes les données de l'utilisateur (le compte lui-même est gardé). Suppression en bloc, donc sans traces
     * de suppression : les appareils déjà ouverts sur ce compte sont obligés de tout recharger (sync_floor, voir SyncService).
     */
    public function wipe(User $user): void
    {
        foreach ([UndoLog::class, PersonalEvent::class, Note::class, Rest::class, WorkDay::class, Nurse::class, Cabinet::class, Tombstone::class, SyncOp::class] as $class) {
            $this->em->createQuery("DELETE FROM $class x WHERE x.owner = :u")->setParameter('u', $user->getId(), 'uuid')->execute();
        }
        $this->em->getConnection()->executeStatement('UPDATE app_user SET sync_floor = sync_rev + 1 WHERE id = ?', [$user->getId()], ['uuid']);
        $this->em->refresh($user);
    }

    public function hasData(User $user): bool
    {
        return (bool) $this->em->createQuery('SELECT COUNT(c) FROM '.Cabinet::class.' c WHERE c.owner = :u')->setParameter('u', $user->getId(), 'uuid')->getSingleScalarResult();
    }

    /** @return array{cabinets: int, nurses: int, days: int, rests: int, notes: int, events: int, from: string, to: string} */
    public function seed(User $user, \DateTimeImmutable $today): array
    {
        $today = $today->setTime(0, 0);
        $from = $today->modify('first day of -3 month');
        $to = $today->modify('last day of +3 month');
        // Les Acacias : remplacement terminé deux mois avant aujourd'hui → cabinet en veille, historique gardé.
        $acEnd = $today->modify('first day of -1 month')->modify('-1 day');

        $cabs = [];
        foreach ([['TI', 'Les Tilleuls', '#3B82F6'], ['PO', 'Cabinet du Pont', '#F76B15'], ['SR', 'Saint-Roch', '#12A594'], ['AC', 'Les Acacias', '#8E4EC6']] as [$code, $name, $color]) {
            $this->em->persist($cabs[$code] = new Cabinet($user, $name, $code, $color));
        }
        $cabs['AC']->setActive(false);
        $n = [];
        foreach ([['TI1', 'Hélène A.', 'TI'], ['TI2', 'Isabelle R.', 'TI'], ['PO1', 'Camille P.', 'PO'], ['PO2', 'Laure V.', 'PO'], ['SR1', 'Anne G.', 'SR'], ['AC1', 'Sophie C.', 'AC']] as [$k, $name, $cab]) {
            $this->em->persist($n[$k] = new Nurse($cabs[$cab], $name));
        }

        // Fins de contrat fictives : une à renouveler (rappel), une terminée, deux plus lointaines.
        $n['TI1']->setContractEnd($today->modify('+4 days'));
        $n['TI2']->setContractEnd($today->modify('+96 days'));
        $n['PO2']->setContractEnd($today->modify('-3 days'));
        $n['SR1']->setContractEnd($today->modify('+41 days'));

        $days = 0;
        $rests = 0;
        $monday = $from->modify('monday this week');
        for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
            $wk = intdiv((int) $monday->diff($d)->days, 7);
            $v = self::WEEKS[($wk * 2 + intdiv($wk, 4)) % \count(self::WEEKS)][(int) $d->format('N') - 1];
            $nurse = static fn (string $cab): Nurse => $n[$cab.($wk % 2 && isset($n[$cab.'2']) ? '2' : '1')];
            // Avant la fin du remplacement, Saint-Roch était tenu par les Acacias.
            $cab = static fn (string $c): string => ('SR' === $c && $d <= $acEnd) ? 'AC' : $c;
            if (null === $v) {
                continue;
            }
            if ('R' === $v) {
                $this->em->persist(new Rest($user, $d, Slot::Full));
                ++$rests;
            } elseif (str_starts_with($v, 'r/')) {
                $this->em->persist(new Rest($user, $d, Slot::Morning));
                $c = $cab(substr($v, 2));
                $this->em->persist(new WorkDay($d, $cabs[$c], $nurse($c), Slot::Afternoon));
                ++$rests;
                ++$days;
            } elseif (str_contains($v, '/')) {
                [$am, $pm] = array_map($cab, explode('/', $v));
                $this->em->persist(new WorkDay($d, $cabs[$am], $nurse($am), Slot::Morning));
                $this->em->persist(new WorkDay($d, $cabs[$pm], $nurse($pm), Slot::Afternoon));
                $days += 2;
            } else {
                $c = $cab($v);
                $this->em->persist(new WorkDay($d, $cabs[$c], $nurse($c), Slot::Full));
                ++$days;
            }
        }

        $notes = [
            Note::forCabinet($cabs['PO'], 'Prévoir 20 minutes pour récupérer la clé.'),
            Note::forCabinet($cabs['TI'], 'Se garer derrière la pharmacie.'),
            Note::forCabinet($cabs['AC'], 'Remplacement terminé. Peut-être à nouveau cet été.'),
            Note::forNurse($n['PO1'], 'Préfère être prévenue par SMS.'),
            Note::forNurse($n['TI2'], 'Transmissions le soir par téléphone.'),
            Note::forDay($user, $today->modify('+3 day'), 'Récupérer la clé du local avant 13 h.'),
            Note::forDay($user, $today->modify('-6 day'), 'Rendre le badge du parking.'),
        ];
        foreach ($notes as $note) {
            $this->em->persist($note);
        }
        $events = [
            new PersonalEvent($user, $today->modify('+5 day'), Slot::Morning, 'Réunion école'),
            new PersonalEvent($user, $today->modify('+16 day'), Slot::Full, 'Mariage'),
            new PersonalEvent($user, $today->modify('-9 day'), Slot::Afternoon, 'Garage'),
        ];
        foreach ($events as $event) {
            $this->em->persist($event);
        }
        $this->em->flush();

        return ['cabinets' => \count($cabs), 'nurses' => \count($n), 'days' => $days, 'rests' => $rests, 'notes' => \count($notes),
            'events' => \count($events), 'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')];
    }
}
