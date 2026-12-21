<?php

namespace App\Domain\HigherEducation;

final readonly class ScoreInput
{
    public function __construct(public ?string $score, public string $status) {}
}
