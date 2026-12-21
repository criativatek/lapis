<?php

namespace App\Domain\HigherEducation;

final readonly class ExamAttemptInput
{
    public function __construct(public string $ulid, public string $season, public ?string $score, public string $status) {}
}
