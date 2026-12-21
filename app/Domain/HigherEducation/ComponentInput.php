<?php

namespace App\Domain\HigherEducation;

final readonly class ComponentInput
{
    /**
     * @param  numeric-string  $weight
     * @param  numeric-string|null  $minimumValue
     * @param  numeric-string  $minimumBase
     * @param  numeric-string  $maxScore
     */
    public function __construct(
        public string $ulid,
        public string $label,
        public string $weight,
        public ?string $minimumValue,
        public string $minimumBase,
        public string $maxScore,
    ) {}
}
