<?php

namespace App\Services\Ai\Personal;

use App\Models\SchoolClass;
use App\Services\Ai\Gateway\AiExclusions;
use App\Services\Ai\Gateway\AiUseCase;

/**
 * O que pode sair por uma via PESSOAL (ADR-0024).
 *
 * Reutiliza as exclusões da plataforma, que valem seja quem for o pagador:
 * Ensino Superior, turmas de acompanhamento especializado, casos de uso fechados
 * (síntese de acompanhamento, texto de ocorrências) e pedidos de turma sem turma.
 * Os diagnósticos da plataforma nunca se pagam com a conta de uma pessoa.
 * As medidas reservadas ficam fora do conteúdo antes disto (`MeasureDisclosure`).
 */
class AiDataPolicy
{
    public function __construct(protected AiExclusions $exclusions) {}

    public function allows(AiUseCase $useCase, ?SchoolClass $class = null): bool
    {
        return $useCase->capability() !== null && $this->exclusions->reasonFor($useCase, $class) === null;
    }
}
