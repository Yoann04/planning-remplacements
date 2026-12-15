<?php

namespace App\Sync;

use App\Entity\Synced;
use App\Entity\Tombstone;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Psr\Clock\ClockInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;

/**
 * À chaque enregistrement, quelle que soit la route (synchronisation, anciennes routes, annulation, commandes) :
 *  - les lignes créées ou modifiées reçoivent updated_at et un numéro d'ordre `rev` ;
 *  - les lignes supprimées laissent une trace (Tombstone) avec son propre `rev` ;
 *  - une ligne qui revient (annulation d'une suppression) efface sa trace.
 * Les numéros sont attribués par compte, en SQL (UPDATE app_user SET sync_rev = sync_rev + n) : la ligne du compte
 * reste verrouillée jusqu'à la fin de la transaction, donc les numéros d'un même compte arrivent dans l'ordre.
 */
#[AsDoctrineListener(event: Events::onFlush)]
final readonly class SyncListener
{
    public function __construct(private ClockInterface $clock)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $uow = $em->getUnitOfWork();
        $conn = $em->getConnection();
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        /** @var array<string, array{user: User, rows: list<object>}> $byOwner */
        $byOwner = [];
        $add = static function (User $u, object $row) use (&$byOwner): void {
            $byOwner[$u->getId()->toRfc4122()] ??= ['user' => $u, 'rows' => []];
            $byOwner[$u->getId()->toRfc4122()]['rows'][] = $row;
        };

        foreach ($uow->getScheduledEntityInsertions() as $e) {
            if ($e instanceof Synced) {
                $e->stamp($now);
                $add($e->getOwner(), $e);
                $conn->executeStatement('DELETE FROM tombstone WHERE entity_id = ?', [$e->getId()], [UuidType::NAME]);
            }
        }
        foreach ($uow->getScheduledEntityUpdates() as $e) {
            if ($e instanceof Synced) {
                $e->stamp($now);
                $add($e->getOwner(), $e);
            } elseif ($e instanceof User && isset($uow->getEntityChangeSet($e)['vacationZone'])) {
                if (!isset($uow->getEntityChangeSet($e)['settingsUpdatedAt'])) {
                    $e->setSettingsUpdatedAt($now); // modifiée par une route classique : heure du serveur
                }
                $add($e, $e);
            }
        }
        foreach ($uow->getScheduledEntityDeletions() as $e) {
            if ($e instanceof Synced && !$uow->isScheduledForDelete($e->getOwner())) {
                $conn->executeStatement('DELETE FROM tombstone WHERE entity_id = ?', [$e->getId()], [UuidType::NAME]);
                $t = new Tombstone($e->getOwner(), $e::syncType(), $e->getId(), $e->stamp($now), $now);
                $em->persist($t);
                $add($e->getOwner(), $t);
            }
        }

        foreach ($byOwner as ['user' => $user, 'rows' => $rows]) {
            $n = \count($rows);
            $conn->executeStatement('UPDATE app_user SET sync_rev = sync_rev + ? WHERE id = ?', [$n, $user->getId()], ['integer', UuidType::NAME]);
            $rev = (int) $conn->fetchOne('SELECT sync_rev FROM app_user WHERE id = ?', [$user->getId()], [UuidType::NAME]) - $n;
            foreach ($rows as $row) {
                $row instanceof User ? $row->setSettingsRev(++$rev) : $row->setRev(++$rev);
                $meta = $em->getClassMetadata($row::class);
                $row instanceof Tombstone && !$uow->getEntityChangeSet($row)
                    ? $uow->computeChangeSet($meta, $row)
                    : $uow->recomputeSingleEntityChangeSet($meta, $row);
            }
        }
    }
}
