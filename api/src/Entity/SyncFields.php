<?php

namespace App\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** Champs communs des lignes synchronisées (voir Synced). */
trait SyncFields
{
    /** Ordre de modification côté serveur, propre à l'utilisateur : curseur de GET /api/sync/changes. */
    #[ORM\Column(type: Types::BIGINT, options: ['default' => 0])]
    private int $rev = 0;

    /** Heure de la dernière modification (celle de l'appareil pour une modification faite hors connexion). */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $updatedAt = null;

    /** Non enregistré : heure fournie par l'appareil pour la modification en cours. */
    private ?\DateTimeImmutable $pendingAt = null;

    public function getRev(): int
    {
        return (int) $this->rev;
    }

    public function setRev(int $rev): void
    {
        $this->rev = $rev;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function touchAt(\DateTimeImmutable $at): void
    {
        $this->pendingAt = $at;
    }

    public function stamp(\DateTimeImmutable $now): \DateTimeImmutable
    {
        $this->updatedAt = ($this->pendingAt ?? $now)->setTimezone(new \DateTimeZone('UTC'));
        $this->pendingAt = null;

        return $this->updatedAt;
    }
}
