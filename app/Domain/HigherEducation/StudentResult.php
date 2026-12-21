<?php

namespace App\Domain\HigherEducation;

final readonly class StudentResult
{
    /**
     * @param  list<array{ulid: string, label: string, score: string|null, normalized: string|null, status: string, meets_minimum: bool|null}>  $components
     * @param  list<string>  $reasons
     * @param  list<array{ulid: string, season: string, score: string|null, normalized: string|null, status: string, meets: bool, rounded: int|null}>  $examAttempts
     */
    public function __construct(
        public array $components,
        public ?string $average,
        public ?string $adjusted,
        public string $periodicState,
        public array $reasons,
        public ?int $periodicFinal,
        public array $examAttempts,
        public string $examState,
        public ?int $simulatedFinal,
    ) {}
}
