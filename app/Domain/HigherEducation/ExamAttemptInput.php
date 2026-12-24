<?php

namespace App\Domain\HigherEducation;

final readonly class ExamAttemptInput
{
    /**
     * @param  numeric-string|null  $score
     */
    public function __construct(
        public string $ulid,
        public string $season,
        public ?string $score,
        public string $status,
    ) {}
}
