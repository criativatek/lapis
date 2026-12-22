<?php

namespace App\Domain\HigherEducation;

final readonly class StudentResult
{
    /**
     * @param  list<array{ulid: string, label: string, score: string|null, normalized: string|null, status: string, meets_minimum: bool|null}>  $components
     * @param  list<string>  $reasons
     * @param  list<array{ulid: string, season: string, score: string|null, normalized: string|null, status: string, meets: bool, rounded: int|null}>  $examAttempts
     * @param  string  $improvementState  not_offered (o regime não tem acréscimo de melhoria), awaiting_scores (faltam classificações), pending (elegível, sem decisão),
     *                                    zero (decidido: sem acréscimo), assigned (acréscimo atribuído),
     *                                    not_applicable (falta ou mínimo não cumprido: não se aplica).
     * @param  string|null  $improvementApplied  O acréscimo efetivamente somado (pode ser menor do que o atribuído, por causa do teto de 20).
     * @param  string|null  $consideredAttempt  A tentativa que o docente decidiu considerar, quando a decisão é dele.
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
        public string $improvementState = 'pending',
        public ?string $improvementApplied = null,
        public ?string $consideredAttempt = null,
    ) {}
}
