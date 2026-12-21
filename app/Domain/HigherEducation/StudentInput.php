<?php

namespace App\Domain\HigherEducation;

final readonly class StudentInput
{
    /**
     * @param  array<string, ScoreInput>  $scores  Indexadas pelo ulid da prova.
     * @param  numeric-string|null  $improvement
     * @param  list<ExamAttemptInput>  $examAttempts
     */
    public function __construct(
        public array $scores,
        public ?string $improvement,
        public array $examAttempts,
    ) {}
}
