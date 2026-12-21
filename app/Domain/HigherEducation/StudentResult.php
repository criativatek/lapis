<?php

namespace App\Domain\HigherEducation;

final readonly class StudentResult
{
    /** @param list<array<string, mixed>> $components @param list<string> $reasons @param list<array<string, mixed>> $examAttempts */
    public function __construct(public array $components, public ?string $average, public ?string $adjusted, public string $periodicState, public array $reasons, public ?int $periodicFinal, public array $examAttempts, public string $examState, public ?int $simulatedFinal) {}
}
