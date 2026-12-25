<?php

namespace App\Support\Assessment;

use RuntimeException;

/**
 * A alteração muda resultados já lançados e o professor ainda não confirmou
 * ESTE impacto (R7). Nada foi escrito: a transação em que o impacto se calculou
 * desfez-se. Leva o impacto para o ecrã o mostrar antes de guardar.
 */
class InstrumentImpactConfirmationRequired extends RuntimeException
{
    /**
     * @param  array{rows: list<array<string, mixed>>, affected_enrollment_count: int, changed_result_count: int, moments: list<string>, fingerprint: string}  $impact
     */
    public function __construct(public readonly array $impact, public readonly bool $changedSinceShown = false)
    {
        parent::__construct($changedSinceShown
            ? 'Os resultados mudaram desde que o impacto foi mostrado. Reveja o novo impacto antes de guardar.'
            : 'Esta alteração muda resultados já lançados. Reveja o impacto antes de guardar.');
    }
}
