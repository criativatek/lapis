<?php

namespace App\Support\Commercial;

/** O preço que se pede a uma organização, e porquê. Ver `CommercialOffer::quoteFor()`. */
class Quote
{
    public const FOUNDER = 'founder';

    public const FOUNDER_RENEWAL = 'founder_renewal';

    public const STANDARD = 'standard';

    public function __construct(
        public readonly int $cents,
        public readonly string $kind,
        public readonly int $regularCents,
        public readonly bool $keepsFounderPrice = false,
    ) {}

    public function isFounder(): bool
    {
        return $this->kind !== self::STANDARD;
    }
}
