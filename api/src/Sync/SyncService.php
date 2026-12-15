<?php

namespace App\Sync;

use App\Entity\Cabinet;
use App\Entity\Note;
use App\Entity\Nurse;
use App\Entity\PersonalEvent;
use App\Entity\Rest;
use App\Entity\Synced;
use App\Entity\SyncOp;
use App\Entity\Tombstone;
use App\Entity\User;
use App\Entity\WorkDay;
use App\Enum\NoteScope;
use App\Enum\Slot;
use App\Enum\VacationZone;
use App\Exception\BusinessRuleException;
use App\Repository\CabinetRepository;
use App\Repository\NoteRepository;
use App\Repository\NurseRepository;
use App\Repository\PersonalEventRepository;
use App\Repository\RestRepository;
use App\Repository\TombstoneRepository;
use App\Repository\WorkDayRepository;
use App\Service\CabinetService;
use App\Service\PlanningService;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Mode hors connexion : applique les modifications envoyées par un appareil (POST /api/sync) et renvoie ce qui a
 * changé depuis sa dernière synchronisation (GET /api/sync/changes).
 *
 * Chaque opération porte sur UNE ligne : {opId, at, type, action: put|delete, id, data}. Pour chacune :
 *  - déjà traitée (même opId) → « already », rien n'est refait (idempotence) ;
 *  - la ligne a été modifiée ou supprimée ailleurs plus tard (heure `at` de l'appareil) → « superseded » : la dernière
 *    modification gagne, l'appareil reçoit la version du serveur ;
 *  - jour identique déjà présent (deux appareils) → « duplicate » ;
 *  - règle du planning non respectée ou donnée invalide → « rejected » avec un message : l'appareil la garde
 *    « à revoir », jamais jetée en silence ;
 *  - sinon → « applied ».
 * Le serveur reste l'autorité : mêmes règles que les routes classiques (PlanningService, CabinetService).
 */
final class SyncService
{
    public const MAX_OPS = 200;
    public const PAGE = 500;
    /** Les traces de suppression sont gardées 180 jours ; un appareil resté hors ligne plus longtemps recharge tout. */
    public const TOMBSTONE_DAYS = 180;
    /** Les opérations traitées sont gardées 30 jours pour reconnaître un renvoi. */
    public const OP_DAYS = 30;
    /** Heure d'un appareil en avance de plus de 5 minutes : ramenée à l'heure du serveur. */
    private const CLOCK_SKEW = 'PT5M';

    private const TABLES = ['cabinet' => 'cabinet', 'nurse' => 'nurse', 'workday' => 'work_day', 'rest' => 'rest', 'note' => 'note', 'event' => 'personal_event'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CabinetRepository $cabinets,
        private readonly NurseRepository $nurses,
        private readonly WorkDayRepository $days,
        private readonly RestRepository $rests,
        private readonly NoteRepository $notes,
        private readonly PersonalEventRepository $events,
        private readonly TombstoneRepository $tombstones,
        private readonly ClockInterface $clock,
    ) {
    }

    /**
     * @param list<mixed> $ops
     *
     * @return list<array{opId: mixed, status: string, error?: string}>
     */
    public function push(User $user, array $ops): array
    {
        $this->purge($user);

        return array_map(fn ($op) => $this->one($user, $op), $ops);
    }

    /** @return array{opId: mixed, status: string, error?: string} */
    private function one(User $user, mixed $op): array
    {
        $opId = \is_array($op) ? ($op['opId'] ?? null) : null;
        if (!\is_string($opId) || !Uuid::isValid($opId)) {
            return ['opId' => $opId, 'status' => 'rejected', 'error' => 'Modification illisible.'];
        }
        // Lu en SQL (sans le filtre de propriétaire) : un opId déjà pris par un autre compte doit être refusé, pas réinséré.
        $seenBy = $this->em->getConnection()->fetchOne('SELECT owner_id FROM sync_op WHERE id = ?', [Uuid::fromString($opId)], [UuidType::NAME]);
        if (false !== $seenBy) {
            return $seenBy === $user->getId()->toBinary()
                ? ['opId' => $opId, 'status' => 'already']
                : ['opId' => $opId, 'status' => 'rejected', 'error' => 'Modification illisible.'];
        }
        try {
            $status = $this->apply($user, $op, $this->at($op['at'] ?? null));
        } catch (Reject|BusinessRuleException $e) {
            return ['opId' => $opId, 'status' => 'rejected', 'error' => $e->getMessage()];
        }
        $this->em->persist(new SyncOp(Uuid::fromString($opId), $user, $status, $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))));
        $this->em->flush();

        return ['opId' => $opId, 'status' => $status];
    }

    /** Applique une opération. Toutes les vérifications ont lieu avant la première modification. */
    private function apply(User $user, array $op, \DateTimeImmutable $at): string
    {
        $type = $op['type'] ?? null;
        $action = $op['action'] ?? null;
        $d = $op['data'] ?? null;
        if (!\in_array($action, ['put', 'delete'], true)) {
            throw new Reject('Modification illisible.');
        }
        if ('settings' === $type) {
            if ('put' !== $action || !\is_array($d)) {
                throw new Reject('Modification illisible.');
            }

            return $this->putSettings($user, $d, $at);
        }
        if (!\is_string($type) || !isset(self::TABLES[$type])) {
            throw new Reject('Modification illisible.');
        }
        $id = $op['id'] ?? null;
        if (!\is_string($id) || !Uuid::isValid($id)) {
            throw new Reject('Modification illisible.');
        }
        $existing = $this->repo($type)->findOwned($user, $id);
        if (!$existing && $this->idTaken($type, $id)) {
            throw new Reject('Identifiant déjà utilisé.'); // ligne d'un autre compte : jamais touchée, jamais révélée
        }

        if ('delete' === $action) {
            if (!$existing) {
                return 'applied'; // déjà supprimée : rien à faire
            }
            if (self::newer($existing->getUpdatedAt(), $at)) {
                return 'superseded';
            }
            $this->remove($existing, $at);
            $this->em->flush();

            return 'applied';
        }

        if (!\is_array($d)) {
            throw new Reject('Modification illisible.');
        }
        if ($existing && self::newer($existing->getUpdatedAt(), $at)) {
            return 'superseded';
        }
        if (!$existing) {
            $tomb = $this->tombstones->findOneBy(['entityId' => Uuid::fromString($id), 'owner' => $user]);
            if ($tomb instanceof Tombstone && self::newer($tomb->getDeletedAt(), $at)) {
                return 'superseded'; // supprimée ailleurs après cette modification
            }
        }
        $uuid = Uuid::fromString($id);

        return match ($type) {
            'cabinet' => $this->putCabinet($user, $existing, $uuid, $d, $at),
            'nurse' => $this->putNurse($user, $existing, $uuid, $d, $at),
            'workday' => $this->putDay($user, $existing, $uuid, $d, $at),
            'rest' => $this->putRest($user, $existing, $uuid, $d, $at),
            'note' => $this->putNote($user, $existing, $uuid, $d, $at),
            'event' => $this->putEvent($user, $existing, $uuid, $d, $at),
        };
    }

    private function putSettings(User $user, array $d, \DateTimeImmutable $at): string
    {
        $zone = VacationZone::tryFrom((string) ($d['zone'] ?? '')) ?? throw new Reject('Zone de vacances invalide.');
        if (self::newer($user->getSettingsUpdatedAt(), $at)) {
            return 'superseded';
        }
        $user->setVacationZone($zone);
        $user->setSettingsUpdatedAt($at);
        $this->em->flush();

        return 'applied';
    }

    private function putCabinet(User $user, ?Cabinet $c, Uuid $id, array $d, \DateTimeImmutable $at): string
    {
        $name = Input::text($d, 'name', 80, 'Donnez un nom au cabinet.');
        $code = trim((string) ($d['code'] ?? ''));
        if ('' !== $code && !preg_match('/^\p{L}{1,3}$/u', $code)) {
            throw new Reject('Les initiales doivent faire 1 à 3 lettres.');
        }
        $code = $code ?: CabinetService::autoCode($name) ?: mb_substr($name, 0, 2);
        $color = (string) ($d['color'] ?? '');
        if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) {
            throw new Reject('Couleur invalide.');
        }
        if ($c) {
            $c->update($name, $code, $color);
        } else {
            $c = new Cabinet($user, $name, $code, $color, $id);
            $this->em->persist($c);
        }
        $c->setActive(false !== ($d['active'] ?? true));
        $c->touchAt($at);
        $this->em->flush();

        return 'applied';
    }

    private function putNurse(User $user, ?Nurse $n, Uuid $id, array $d, \DateTimeImmutable $at): string
    {
        $cabinet = $this->cabinets->findOwned($user, (string) ($d['cabinetId'] ?? '')) ?? throw new Reject('Cabinet introuvable.');
        $name = Input::text($d, 'name', 80, "Donnez un nom à l'infirmière.");
        $end = Input::optionalDate($d, 'contractEnd');
        if ($n && $n->getCabinet() !== $cabinet) {
            throw new Reject('Cette infirmière appartient à un autre cabinet.');
        }
        if (!$n) {
            $n = new Nurse($cabinet, $name, $id);
            $this->em->persist($n);
        }
        $n->rename($name);
        $n->setContractEnd($end);
        $n->touchAt($at);
        $this->em->flush();

        return 'applied';
    }

    private function putDay(User $user, ?WorkDay $w, Uuid $id, array $d, \DateTimeImmutable $at): string
    {
        $date = Input::date($d, 'date');
        $slot = Input::slot($d);
        $cabinet = $this->cabinets->findOwned($user, (string) ($d['cabinetId'] ?? '')) ?? throw new Reject('Cabinet introuvable.');
        $nurse = null;
        if (null !== ($d['nurseId'] ?? null)) {
            $nurse = $this->nurses->findOwned($user, (string) $d['nurseId']) ?? throw new Reject('Infirmière introuvable.');
        }
        if ($nurse && $nurse->getCabinet() !== $cabinet) {
            throw new Reject("Cette infirmière n'appartient pas à ce cabinet.");
        }
        if (!$nurse && $this->nurses->findByCabinet($cabinet)) {
            throw new Reject("Choisissez l'infirmière remplacée.");
        }
        if ((!$w || $w->getCabinet() !== $cabinet) && !$cabinet->isActive()) {
            throw new Reject('Ce cabinet est en veille : réactivez-le dans sa fiche pour y ajouter des jours.');
        }
        if ($w && $w->getDate()->format('Y-m-d') !== $date->format('Y-m-d')) {
            throw new Reject('Un jour ne peut pas changer de date.');
        }
        if (!$w) {
            foreach ($this->days->findOnDate($user, $date) as $other) {
                if ($other->getCabinet() === $cabinet && $other->getNurse() === $nurse && $other->getSlot() === $slot) {
                    return 'duplicate';
                }
            }
        }
        // Comme dans PlanningService : un cabinet qui chevauche le repos du jour retire ce repos.
        $rest = $this->rests->findOnDate($user, $date);
        if ($rest && $rest->getSlot()->overlaps($slot)) {
            $rest->touchAt($at);
            $this->em->remove($rest);
        }
        if ($w) {
            $w->assign($cabinet, $nurse, $slot);
        } else {
            $w = new WorkDay($date, $cabinet, $nurse, $slot, $id);
            $this->em->persist($w);
        }
        $w->touchAt($at);
        $this->em->flush();

        return 'applied';
    }

    private function putRest(User $user, ?Rest $r, Uuid $id, array $d, \DateTimeImmutable $at): string
    {
        $date = Input::date($d, 'date');
        $slot = Input::slot($d);
        if (PlanningService::restClashes($slot, $this->days->findOnDate($user, $date))) {
            throw new Reject('Ce jour a déjà un cabinet sur cette période.');
        }
        if ($r && $r->getDate()->format('Y-m-d') !== $date->format('Y-m-d')) {
            throw new Reject('Un repos ne peut pas changer de date.');
        }
        $other = $this->rests->findOnDate($user, $date);
        if ($other && !$other->getId()->equals($id)) {
            if (self::newer($other->getUpdatedAt(), $at)) {
                return 'superseded'; // un seul repos par jour : celui du serveur est plus récent
            }
            $other->touchAt($at);
            $this->em->remove($other);
            $this->em->flush(); // avant l'ajout : un seul repos par jour (contrainte d'unicité)
        }
        if ($r) {
            $r->setSlot($slot);
        } else {
            $r = new Rest($user, $date, $slot, $id);
            $this->em->persist($r);
        }
        $r->touchAt($at);
        $this->em->flush();

        return 'applied';
    }

    private function putNote(User $user, ?Note $n, Uuid $id, array $d, \DateTimeImmutable $at): string
    {
        $text = Input::text($d, 'text', 500, "Écrivez d'abord le pense-bête.");
        if (!$n) {
            $n = match (NoteScope::tryFrom((string) ($d['scope'] ?? ''))) {
                NoteScope::Day => Note::forDay($user, Input::date($d, 'date'), $text, $id),
                NoteScope::Cabinet => Note::forCabinet($this->cabinets->findOwned($user, (string) ($d['cabinetId'] ?? '')) ?? throw new Reject('Cabinet introuvable.'), $text, $id),
                NoteScope::Nurse => Note::forNurse($this->nurses->findOwned($user, (string) ($d['nurseId'] ?? '')) ?? throw new Reject('Infirmière introuvable.'), $text, $id),
                null => throw new Reject('Rattachement invalide.'),
            };
            $this->em->persist($n);
        }
        $n->setText($text);
        $n->touchAt($at);
        $this->em->flush();

        return 'applied';
    }

    private function putEvent(User $user, ?PersonalEvent $e, Uuid $id, array $d, \DateTimeImmutable $at): string
    {
        $date = Input::date($d, 'date');
        $slot = Input::slot($d);
        $label = trim((string) ($d['label'] ?? ''));
        if (mb_strlen($label) > 80) {
            throw new Reject('Texte trop long (80 caractères au maximum).');
        }
        if ($e && $e->getDate()->format('Y-m-d') !== $date->format('Y-m-d')) {
            throw new Reject('Un rendez-vous ne peut pas changer de date.');
        }
        if ($e) {
            $e->update($slot, $label);
        } else {
            $e = new PersonalEvent($user, $date, $slot, $label, $id);
            $this->em->persist($e);
        }
        $e->touchAt($at);
        $this->em->flush();

        return 'applied';
    }

    /** Suppression, avec les mêmes conséquences que les routes classiques (cabinet : tout ce qui en dépend). */
    private function remove(Synced $entity, \DateTimeImmutable $at): void
    {
        $gone = [$entity];
        if ($entity instanceof Cabinet) {
            $nurses = $this->nurses->findByCabinet($entity);
            $gone = [...$this->notes->findForCabinet($entity), ...$this->days->findByCabinet($entity)];
            foreach ($nurses as $n) {
                array_push($gone, ...$this->notes->findForNurse($n));
            }
            array_push($gone, ...$nurses, ...[$entity]);
        } elseif ($entity instanceof Nurse) {
            foreach ($this->days->findBy(['nurse' => $entity]) as $day) {
                $day->assign($day->getCabinet(), null, $day->getSlot()); // le jour reste, sans infirmière
                $day->touchAt($at);
            }
            $gone = [...$this->notes->findForNurse($entity), $entity];
        }
        foreach ($gone as $g) {
            $g->touchAt($at);
            $this->em->remove($g);
        }
    }

    /**
     * Ce qui a changé depuis le numéro $since, dans l'ordre, par pages.
     *
     * @return array{reset?: true, rev?: int, more?: bool, changes?: list<array{t: string, id?: string, d: ?array}>}
     */
    public function changes(User $user, int $since, int $limit = self::PAGE): array
    {
        if ($since < $user->getSyncFloor()) {
            return ['reset' => true]; // traces de suppression déjà purgées : l'appareil doit tout recharger
        }
        $current = $this->currentRev($user);
        $items = [];
        foreach (array_keys(self::TABLES) as $type) {
            foreach ($this->after($this->repo($type)->createQueryBuilder('e'), $user, $since, $limit) as $e) {
                $items[] = ['rev' => $e->getRev(), 't' => $type, 'id' => $e->getId()->toRfc4122(), 'd' => $e->toArray()];
            }
        }
        foreach ($this->after($this->tombstones->createQueryBuilder('e'), $user, $since, $limit) as $t) {
            $items[] = ['rev' => $t->getRev(), 't' => $t->getType(), 'id' => $t->getEntityId()->toRfc4122(), 'd' => null];
        }
        if ($user->getSettingsRev() > $since) {
            $items[] = ['rev' => $user->getSettingsRev(), 't' => 'settings', 'd' => ['zone' => $user->getVacationZone()->value]];
        }
        usort($items, static fn ($a, $b) => $a['rev'] <=> $b['rev']);
        $more = \count($items) > $limit;
        $items = \array_slice($items, 0, $limit);
        $rev = $more ? end($items)['rev'] : max($current, $since);

        return ['rev' => $rev, 'more' => $more, 'changes' => array_map(static function ($i) {
            unset($i['rev']);

            return $i;
        }, $items)];
    }

    /** Numéro de synchronisation actuel du compte (lu avant les données : rien ne peut être manqué). */
    public function currentRev(User $user): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT sync_rev FROM app_user WHERE id = ?', [$user->getId()], [UuidType::NAME]);
    }

    private function after($qb, User $user, int $since, int $limit): array
    {
        return $qb->andWhere('e.owner = :u')->andWhere('e.rev > :s')->setParameter('u', $user->getId(), UuidType::NAME)->setParameter('s', $since)
            ->orderBy('e.rev')->setMaxResults($limit + 1)->getQuery()->getResult();
    }

    /** Ménage : opérations traitées de plus de 30 jours, traces de suppression de plus de 180 jours. */
    private function purge(User $user): void
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $this->em->createQuery('DELETE FROM App\Entity\SyncOp o WHERE o.owner = :u AND o.createdAt < :d')
            ->setParameter('u', $user->getId(), UuidType::NAME)->setParameter('d', $now->modify('-'.self::OP_DAYS.' days'), Types::DATETIME_IMMUTABLE)->execute();
        $limit = $now->modify('-'.self::TOMBSTONE_DAYS.' days');
        $floor = (int) $this->em->createQuery('SELECT MAX(t.rev) FROM App\Entity\Tombstone t WHERE t.owner = :u AND t.createdAt < :d')
            ->setParameter('u', $user->getId(), UuidType::NAME)->setParameter('d', $limit, Types::DATETIME_IMMUTABLE)->getSingleScalarResult();
        if ($floor > 0) {
            $this->em->createQuery('DELETE FROM App\Entity\Tombstone t WHERE t.owner = :u AND t.createdAt < :d')
                ->setParameter('u', $user->getId(), UuidType::NAME)->setParameter('d', $limit, Types::DATETIME_IMMUTABLE)->execute();
            $user->setSyncFloor($floor);
            $this->em->flush();
        }
    }

    /** L'identifiant existe-t-il déjà, chez n'importe quel compte ? */
    private function idTaken(string $type, string $id): bool
    {
        return false !== $this->em->getConnection()->fetchOne('SELECT 1 FROM '.self::TABLES[$type].' WHERE id = ?', [Uuid::fromString($id)], [UuidType::NAME]);
    }

    /** Heure de l'appareil, ramenée à celle du serveur si elle est dans le futur. */
    private function at(mixed $at): \DateTimeImmutable
    {
        $now = $this->clock->now();
        $t = \is_string($at) ? \DateTimeImmutable::createFromFormat(\DATE_RFC3339_EXTENDED, $at) ?: \DateTimeImmutable::createFromFormat(\DATE_ATOM, $at) : false;
        if (!$t) {
            throw new Reject('Modification illisible.');
        }

        return ($t > $now->add(new \DateInterval(self::CLOCK_SKEW)) ? $now : $t)->setTimezone(new \DateTimeZone('UTC'));
    }

    /** La version enregistrée est-elle plus récente que la modification reçue ? (à la seconde ; égalité : la reçue gagne) */
    private static function newer(?\DateTimeImmutable $stored, \DateTimeImmutable $at): bool
    {
        return null !== $stored && $stored->getTimestamp() > $at->getTimestamp();
    }

    private function repo(string $type): CabinetRepository|NurseRepository|WorkDayRepository|RestRepository|NoteRepository|PersonalEventRepository
    {
        return match ($type) {
            'cabinet' => $this->cabinets,
            'nurse' => $this->nurses,
            'workday' => $this->days,
            'rest' => $this->rests,
            'note' => $this->notes,
            'event' => $this->events,
        };
    }
}
