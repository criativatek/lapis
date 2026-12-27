<?php

namespace App\Domain\HigherEducation;

final readonly class ScoreInput
{
    /**
     * @param  numeric-string|null  $score
     * @param  numeric-string|null  $rawPoints  Os pontos exatos de uma grelha (sobre `$rawMax`), quando existem.
     * @param  numeric-string|null  $rawMax
     */
    public function __construct(public ?string $score, public string $status, public ?string $rawPoints = null, public ?string $rawMax = null) {}
}
