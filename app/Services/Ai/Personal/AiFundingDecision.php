<?php

namespace App\Services\Ai\Personal;

use App\Models\AiPersonalConnection;

/**
 * Um pedido pago pela ligação pessoal: qual, e com que modelo aprovado. A via da
 * plataforma não tem objeto — é a ausência deste.
 */
readonly class AiFundingDecision
{
    /**
     * @param  array{id: string, label: string, providers: list<string>, max_price: array{prompt: int|float, completion: int|float}}  $model
     */
    public function __construct(
        public AiPersonalConnection $connection,
        public array $model,
    ) {}
}
