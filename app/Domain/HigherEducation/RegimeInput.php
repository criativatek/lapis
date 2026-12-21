<?php

namespace App\Domain\HigherEducation;

final readonly class RegimeInput
{
    /**
     * @param  numeric-string  $globalMinimum
     * @param  numeric-string  $examMinimum
     * @param  numeric-string  $examMaxScore
     * @param  list<ComponentInput>  $components
     */
    public function __construct(
        public string $globalMinimum,
        public string $examMinimum,
        public string $examMaxScore,
        public array $components,
    ) {}
}
