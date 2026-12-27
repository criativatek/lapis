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
    ) {}
}
