<?php

namespace App\Enum;

/** Période d'une journée : journée entière ou demi-journée. Chacune compte 1 jour (règle du 07/12/2026). */
enum Slot: string
{
    case Full = 'full';
    case Morning = 'am';
    case Afternoon = 'pm';

    /** Valeur dans les compteurs : 1, que ce soit une journée entière ou une demi-journée. */
    public function value(): int
    {
        return 1;
    }

    /** Deux périodes se chevauchent si l'une est la journée entière ou si elles sont identiques. */
    public function overlaps(self $other): bool
    {
        return self::Full === $this || self::Full === $other || $this === $other;
    }
}
