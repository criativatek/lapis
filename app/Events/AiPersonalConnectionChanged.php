<?php

namespace App\Events;

use App\Models\AiPersonalConnection;
use App\Models\User;

/** A ligação pessoal de IA mudou (ADR-0024). Nunca leva a chave nem o código. */
readonly class AiPersonalConnectionChanged
{
    public function __construct(
        public string $event,
        public AiPersonalConnection $connection,
        public User $user,
        public string $summary,
    ) {}
}
