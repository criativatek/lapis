<?php

namespace App\Domain\HigherEducation;

final readonly class ScoreInput
{
    /**
     * @param  numeric-string|null  $score
     */
    public function __construct(public ?string $score, public string $status) {}
}
