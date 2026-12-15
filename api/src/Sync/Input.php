<?php

namespace App\Sync;

use App\Enum\Slot;

/** Lecture et contrôle des champs envoyés par un appareil (messages en français). */
final class Input
{
    /** Plage de dates acceptée partout : rien avant 2000 ni après 2100. */
    public const MIN_YEAR = 2000;
    public const MAX_YEAR = 2100;

    public static function text(array $d, string $key, int $max, string $empty): string
    {
        $v = trim((string) ($d[$key] ?? ''));
        if ('' === $v) {
            throw new Reject($empty);
        }
        if (mb_strlen($v) > $max) {
            throw new Reject("Texte trop long ($max caractères au maximum).");
        }

        return $v;
    }

    public static function date(array $d, string $key): \DateTimeImmutable
    {
        return self::parseDate($d[$key] ?? null) ?? throw new Reject('Date invalide.');
    }

    public static function optionalDate(array $d, string $key): ?\DateTimeImmutable
    {
        $v = $d[$key] ?? null;
        if (null === $v || '' === $v) {
            return null;
        }

        return self::parseDate($v) ?? throw new Reject('Date invalide.');
    }

    public static function slot(array $d): Slot
    {
        return Slot::tryFrom((string) ($d['slot'] ?? '')) ?? throw new Reject('Durée invalide.');
    }

    public static function parseDate(mixed $v): ?\DateTimeImmutable
    {
        if (!\is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        if ((int) $m[1] < self::MIN_YEAR || (int) $m[1] > self::MAX_YEAR) {
            return null;
        }

        return new \DateTimeImmutable($v);
    }
}
