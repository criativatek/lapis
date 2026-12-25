<?php

namespace App\Support\Demo\InMemory;

use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\StudentItemScore;
use App\Models\SubjectParticipation;
use App\Services\Assessment\InstrumentCompleteness;
use Illuminate\Support\Collection;

/**
 * A COMPLETUDE REAL DE UM ELEMENTO, alimentada em memória — para a lista de
 * elementos do recálculo livre da turma de demonstração, e só para ela.
 *
 * Não tem uma única regra própria. Herda o `InstrumentCompleteness` e usa o
 * MESMO `owesDecision()` (o elemento é deste aluno? — ElementEligibility e a
 * inscrição) e o MESMO `unresolvedItems()` (as células por decidir, com a regra
 * do bónus numa ausência integral). O ciclo é o de `forMany()`, sem consultas:
 * a contagem é a do `pendingCount()` (aplicáveis − concluídos). A demonstração
 * não tem o estado «em revisão», que `forMany()` põe à parte.
 *
 * O teste de paridade compara esta contagem, elemento a elemento, com a que o
 * serviço real dá sobre a base de dados do gerador.
 */
final class InMemoryInstrumentCompleteness extends InstrumentCompleteness
{
    /**
     * @param  Collection<int, Enrollment>  $enrollments
     * @param  Collection<string, StudentItemScore>  $scores  chave `enrollment_id:instrument_item_id`
     * @param  Collection<int, Collection<int, SubjectParticipation>>  $windows
     */
    public function pendingInMemory(Instrument $instrument, Collection $enrollments, Collection $scores, Collection $windows): int
    {
        $itemIds = $instrument->items->pluck('id');
        $bonusIds = $instrument->items->where('is_bonus', true)->pluck('id');
        $pending = 0;

        foreach ($enrollments as $enrollment) {
            if (! $this->owesDecision($enrollment, $instrument, $windows)) {
                continue;
            }

            if ($this->unresolvedItems($enrollment, $itemIds, $bonusIds, $scores) > 0) {
                $pending++;
            }
        }

        return $pending;
    }
}
