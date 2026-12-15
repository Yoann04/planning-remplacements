<?php

namespace App\Entity;

use Symfony\Component\Uid\Uuid;

/**
 * Ligne synchronisée avec les appareils (mode hors connexion) : chaque création, modification ou suppression
 * reçoit un numéro d'ordre (`rev`, propre à l'utilisateur) et une heure de modification (`updated_at`).
 * Voir SyncListener (attribution) et SyncService (« la dernière modification gagne »).
 */
interface Synced
{
    /** Nom du type dans la synchronisation et l'annulation : cabinet, nurse, workday, rest, note, event. */
    public const TYPES = ['cabinet', 'nurse', 'workday', 'rest', 'note', 'event'];

    public function getId(): Uuid;

    public function getOwner(): User;

    public static function syncType(): string;

    public function getRev(): int;

    public function setRev(int $rev): void;

    public function getUpdatedAt(): ?\DateTimeImmutable;

    /** Heure de la modification en cours, si elle vient d'un appareil (sinon l'heure du serveur). */
    public function touchAt(\DateTimeImmutable $at): void;

    /** Appelé à l'enregistrement : fixe updated_at (heure de l'appareil si touchAt(), sinon $now). */
    public function stamp(\DateTimeImmutable $now): \DateTimeImmutable;

    public function toArray(): array;
}
