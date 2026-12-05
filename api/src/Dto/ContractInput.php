<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

/** Date de fin du contrat d'une infirmière (null = retirer la date). */
final readonly class ContractInput
{
    public function __construct(
        #[Assert\Date(message: 'Date invalide.')]
        public ?string $end = null,
    ) {
    }
}
