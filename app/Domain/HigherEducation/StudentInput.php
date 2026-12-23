<?php

namespace App\Domain\HigherEducation;

final readonly class StudentInput
{
    /**
     * @param  array<string, ScoreInput>  $scores  Indexadas pelo ulid da prova.
     * @param  numeric-string|null  $improvement
     * @param  list<ExamAttemptInput>  $examAttempts
     * @param  string|null  $consideredAttempt  A tentativa de exame que o docente decidiu considerar (ulid),
     *                                          quando a regra da UC não determina qual conta.
     */
    public function __construct(
        public array $scores,
        public ?string $improvement,
        public array $examAttempts,
        public ?string $consideredAttempt = null,
    ) {}
}
