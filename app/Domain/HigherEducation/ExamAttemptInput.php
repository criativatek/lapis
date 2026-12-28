<?php

namespace App\Domain\HigherEducation;

final readonly class ExamAttemptInput
{
    /**
     * @param  numeric-string|null  $score
     * @param  numeric-string|null  $rawPoints
     * @param  numeric-string|null  $rawMax
     */
    public function __construct(
        public string $ulid,
        public string $season,
        public ?string $score,
        public string $status,
        public ?string $rawPoints = null,
        public ?string $rawMax = null,
    ) {}
}
