<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Opération de synchronisation déjà traitée : rejouer la même opération (réseau coupé pendant la réponse)
 * renvoie le même résultat sans rien refaire (idempotence). Les refus ne sont pas gardés : « Réessayer » les réévalue.
 */
#[ORM\Entity]
#[ORM\Index(name: 'idx_sync_op_created', columns: ['created_at'])]
class SyncOp
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $owner;

    #[ORM\Column(length: 12)]
    private string $status;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    public function __construct(Uuid $id, User $owner, string $status, \DateTimeImmutable $now)
    {
        $this->id = $id;
        $this->owner = $owner;
        $this->status = $status;
        $this->createdAt = $now;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getStatus(): string
    {
        return $this->status;
    }
}
