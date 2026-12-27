<?php

namespace App\Support\Commercial;

use Carbon\CarbonInterface;

/** Ver `FounderStanding`. */
class FounderStandingResult
{
    public function __construct(
        public readonly bool $isMember,
        public readonly bool $hasPaidFirstPeriod,
        public readonly ?CarbonInterface $coveredUntil,
        public readonly bool $hasRenewalDiscount,
        /** Reembolsado: perdeu a condição, mesmo que o lugar ainda exista. */
        public readonly bool $forfeited = false,
    ) {}
}
