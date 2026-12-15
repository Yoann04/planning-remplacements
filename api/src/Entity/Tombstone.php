<?php

namespace App\Entity;

use App\Repository\TombstoneRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Trace d'une suppression (« tombstone ») : les autres appareils apprennent ainsi qu'une ligne a disparu.
 * La ligne elle-même est vraiment supprimée ; la trace ne garde que son type et son identifiant (aucun contenu).
 * Effacée si la ligne revient (annulation), et purgée après SyncService::TOMBSTONE_DAYS jours.
 */
#[ORM\Entity(repositoryClass: TombstoneRepository::class)]
#[ORM\UniqueConstraint(name: 'uniq_tombstone_entity', columns: ['entity_id'])]
#[ORM\Index(name: 'idx_tombstone_owner_rev', columns: ['owner_id', 'rev'])]
class Tombstone
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $owner;

    #[ORM\Column(length: 16)]
    private string $type;

    #[ORM\Column(type: UuidType::NAME)]
    private Uuid $entityId;

    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $rev = 0;

    /** Heure de la suppression (celle de l'appareil si elle a été faite hors connexion). */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $deletedAt;

    /** Heure d'enregistrement sur le serveur (sert à la purge). */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(User $owner, string $type, Uuid $entityId, \DateTimeImmutable $deletedAt, \DateTimeImmutable $now)
    {
        $this->owner = $owner;
        $this->type = $type;
        $this->entityId = $entityId;
        $this->deletedAt = $deletedAt;
        $this->createdAt = $now;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getEntityId(): Uuid
    {
        return $this->entityId;
    }

    public function getRev(): int
    {
        return (int) $this->rev;
    }

    public function setRev(int $rev): void
    {
        $this->rev = $rev;
    }

    public function getDeletedAt(): \DateTimeImmutable
    {
        return $this->deletedAt;
    }
}
