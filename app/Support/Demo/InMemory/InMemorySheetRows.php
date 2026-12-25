<?php

namespace App\Support\Demo\InMemory;

use App\Domain\Assessment\CalculationOutcome;
use App\Models\Enrollment;
use App\Models\ProfileVersionDomain;
use App\Models\Scale;
use App\Services\Assessment\BuildEvaluationSheet;
use App\Services\Assessment\CoverageExplanation;
use App\Services\Assessment\FullAbsence;
use Illuminate\Support\Collection;

/**
 * A linha de um aluno na pauta, escrita pela PAUTA REAL (`BuildEvaluationSheet`).
 *
 * `overall()` (que chama o `ScaleProposalResolver`), `domains()` (que chama o
 * `bandFor()` do mesmo resolvedor) e `classification()` são os métodos da pauta
 * viva, herdados sem alteração. Esta classe só junta as peças como o ciclo de
 * `for()` as junta, sem as consultas que a demonstração não tem: não há
 * classificações guardadas, nem autoavaliações, nem decisões por domínio — e é
 * por isso que esses campos saem `null`, exatamente como na pauta do gerador.
 *
 * O teste de paridade compara estas linhas, campo a campo, com as que a pauta
 * real escreve sobre a base de dados.
 */
final class InMemorySheetRows extends BuildEvaluationSheet
{
    /**
     * @param  Collection<int, ProfileVersionDomain>  $profileDomains  pela ordem do perfil, com `domain` carregado
     * @param  array{overall?: array<string, mixed>, domains?: array<int, array<string, mixed>>}  $coverage
     * @param  array<int, list<array<string, mixed>>>  $elements  domínio => elementos
     * @param  array{overall: string|null, domains: array<int, string>, elements: array<int, array<int, string>>}|null  $fullAbsence  o «Faltou» a tudo (B2), como o adaptador o dá
     * @return array<string, mixed>
     */
    public function row(
        Enrollment $enrollment,
        string $name,
        CalculationOutcome $outcome,
        Collection $profileDomains,
        Scale $scale,
        string $roundingMode,
        int $roundingScale,
        array $coverage,
        array $elements,
        ?array $fullAbsence = null,
    ): array {
        return [
            'enrollment_id' => (int) $enrollment->getKey(),
            'class_number' => $enrollment->class_number,
            'name' => $name,
            'overall' => $this->overall($outcome, $scale, $roundingMode, $roundingScale)
                + FullAbsence::key($fullAbsence['overall'] ?? null),
            'domains' => $this->domains($outcome, $profileDomains, $scale, $coverage['domains'] ?? [], null, [], $elements, $fullAbsence),
            'classification' => $this->classification(null, null, $scale),
            'coverage' => $coverage['overall'] ?? CoverageExplanation::none(),
            'self_assessment' => $this->selfAssessments->global(null),
        ];
    }
}
