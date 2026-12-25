<?php

namespace App\Support\Demo\InMemory;

use App\Domain\Assessment\CalculationOutcome;
use App\Domain\Assessment\CalculationRule;
use App\Domain\Assessment\ScaleBand;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\StudentItemScore;
use App\Models\SubjectParticipation;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\FullAbsence;
use Illuminate\Support\Collection;

/**
 * O ADAPTADOR REAL DO MOTOR, alimentado em memória — para a turma de
 * demonstração e só para ela.
 *
 * Não tem uma única regra própria. Herda o `ClassResultsCalculator` e chama o
 * MESMO `scoreInputsFor()` (que pergunta à `ElementEligibility` se cada
 * elemento é do aluno, pela data do elemento) e o MESMO `CalculationEngine`.
 * A diferença é só de onde vêm os modelos: aqui são instâncias construídas a
 * partir do cenário fictício e do snapshot, nunca lidas da base de dados.
 *
 * O ciclo abaixo é o de `forScope()`, sem as consultas. Os métodos herdados que
 * consultam a base de dados (`forScope()`, `instrumentsInScope()`…) não são
 * chamados por quem usa esta classe: a demonstração não tem turma na base de
 * dados para eles lerem.
 */
final class InMemoryClassResults extends ClassResultsCalculator
{
    /**
     * @param  Collection<int, Enrollment>  $enrollments  pela ordem da turma
     * @param  Collection<int, Instrument>  $instruments  os elementos que contam, com `items.domainAllocations` carregados
     * @param  Collection<string, StudentItemScore>  $scores  chave `enrollment_id:instrument_item_id`, como no adaptador
     * @param  Collection<int, Collection<int, SubjectParticipation>>  $windows  como `ClassCohort::windowsFor()`
     * @param  array<int, string>  $domainWeights
     * @param  list<ScaleBand>  $scaleBands
     * @return list<array{enrollment: Enrollment, outcome: CalculationOutcome, full_absence: array{overall: string|null, domains: array<int, string>, elements: array<int, array<int, string>>}}>
     */
    public function calculateInMemory(
        Collection $enrollments,
        Collection $instruments,
        Collection $scores,
        Collection $windows,
        array $domainWeights,
        CalculationRule $rule,
        array $scaleBands,
    ): array {
        $results = [];

        foreach ($enrollments as $enrollment) {
            $scoreInputs = $this->scoreInputsFor($enrollment, $instruments, $scores, $windows);

            $results[] = [
                'enrollment' => $enrollment,
                'outcome' => $this->engine->calculate($scoreInputs, $domainWeights, $rule, $scaleBands),
                // «Faltou» a tudo (B2): a MESMA leitura que o `forScope()` junta a cada linha.
                'full_absence' => FullAbsence::fromInputs($scoreInputs, array_map(intval(...), array_keys($domainWeights))),
            ];
        }

        return $results;
    }
}
