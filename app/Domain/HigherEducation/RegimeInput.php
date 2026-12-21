<?php

namespace App\Domain\HigherEducation;

final readonly class RegimeInput
{
    /** @param list<ComponentInput> $components */
    public function __construct(public string $globalMinimum, public string $examMinimum, public string $examMaxScore, public array $components) {}
}
