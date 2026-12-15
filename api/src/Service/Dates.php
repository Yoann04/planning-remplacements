<?php

namespace App\Service;

use App\Exception\BusinessRuleException;

/** Conversion stricte des dates « AAAA-MM-JJ » échangées avec le front. */
final class Dates
{
    public static function parse(string $value): \DateTimeImmutable
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (false === $d || $d->format('Y-m-d') !== $value) {
            throw new BusinessRuleException(sprintf('Date invalide : %s.', $value));
        }

        return $d;
    }

    /** Date à enregistrer : en plus du format, entre 2000 et 2100 (rien d'absurde en base). */
    public static function parseStored(string $value): \DateTimeImmutable
    {
        $d = self::parse($value);
        $y = (int) $d->format('Y');
        if ($y < \App\Sync\Input::MIN_YEAR || $y > \App\Sync\Input::MAX_YEAR) {
            throw new BusinessRuleException('Date hors de la plage acceptée (2000 à 2100).');
        }

        return $d;
    }

    /**
     * Dates à enregistrer, uniques, triées (même contrôle que parseStored).
     *
     * @param list<string> $values
     *
     * @return list<\DateTimeImmutable>
     */
    public static function parseList(array $values): array
    {
        $unique = array_values(array_unique($values));
        sort($unique);

        return array_map(self::parseStored(...), $unique);
    }
}
