<?php

namespace App\Services\Assessment\Advanced;

use App\Models\ReadingAnchorCriterion;
use App\Support\Entitlements\Entitlements;

/**
 * Os alunos de uma turma num ponto da linha temporal e num domínio (ou no resultado global), um a um,
 * com o valor, a banda e se está abaixo do nível positivo — e os critérios com que o professor os
 * pode selecionar para uma estratégia ou medida (E17, P1).
 *
 * SÓ LEITURA, SÓ DOS MESMOS DADOS. Nada se calcula aqui: cada valor e cada banda são os da linha
 * temporal; a linha entre positivo e negativo é a de `BuildClassStrengths` (a do momento lido, nunca
 * a de hoje); a persistência é a de `TrajectoryReading` sobre a série até ao ponto lido
 * (`TimelineSeries`). Esta classe seleciona, alinha e diz porquê um critério não se aplica.
 *
 * O DENOMINADOR É SEMPRE DITO. «5 de 24 alunos» — e um aluno sem valor aparece na lista como «sem
 * dados», nunca como zero e nunca como «abaixo» nem «acima».
 *
 * OS CRITÉRIOS RESPEITAM A ESCALA, NÃO SÓ O NEGATIVO. «Abaixo do nível positivo», «abaixo em momentos
 * seguidos», «no nível positivo ou acima» (consolidação, aprofundamento) e «escolha livre». Os três
 * primeiros dependem de a escala do momento lido desenhar a linha entre positivo e negativo: sem ela
 * só a escolha livre se aplica, e diz-se porquê. Um critério é a descrição de COMO a lista foi
 * pedida; não rotula os alunos nem diz porque estão onde estão.
 *
 * IDENTIFICAÇÃO por `enrollment_ulid`, como o resto da Análise. PRO: recusa uma organização sem
 * `advanced_analytics`, como a linha temporal que lê.
 */
class ClassDomainStudentReading
{
    public function __construct(
        protected BuildClassStrengths $strengths,
        protected Entitlements $entitlements,
    ) {}

    /**
     * @param  array<string, mixed>  $timeline  as `BuildAssessmentTimeline::for()` wrote it
     * @param  string  $pointKey  a point key (`period:…` / `moment:…`)
     * @param  string|null  $domainUlid  null reads the overall result
     * @return array<string, mixed>
     *
     * @throws AdvancedAnalyticsUnavailable
     */
    public function for(array $timeline, string $pointKey, ?string $domainUlid = null): array
    {
        if (! $this->entitlements->allows(BuildAssessmentTimeline::ANALYTICS_MODULE)) {
            throw new AdvancedAnalyticsUnavailable;
        }

        $point = null;
        foreach ($timeline['points'] as $candidate) {
            if ($candidate['key'] === $pointKey) {
                $point = $candidate;
            }
        }

        if ($point === null || ! $point['has_results']) {
            return $this->unavailable($pointKey, $domainUlid, __('Este momento já não existe ou não tem resultados: não há alunos para ler.'));
        }

        $domain = null;
        foreach ($timeline['domains'] as $candidate) {
            if ($candidate['ulid'] === $domainUlid) {
                $domain = ['ulid' => $candidate['ulid'], 'name' => $candidate['name']];
            }
        }

        if ($domainUlid !== null && $domain === null) {
            return $this->unavailable($pointKey, $domainUlid, __('Este domínio já não faz parte da leitura da turma.'));
        }

        // A linha entre positivo e negativo do MOMENTO: a mesma leitura que a Análise mostra.
        $line = $this->strengths->for($timeline, $pointKey)['negative_line'];

        // A série até ao ponto lido: o ponto é a referência, só entram os momentos comparáveis com ele.
        $upTo = array_values(array_filter($timeline['points'], fn (array $candidate): bool => $candidate['ordinal'] <= $point['ordinal']));
        $series = TimelineSeries::of([...$timeline, 'points' => $upTo]);
        $persistence = $series === null ? null : TimelineSeries::availability($series['comparable_points']);

        $figureOf = fn (array $cells): ?array => $domain === null ? ($cells['result'] ?? null) : ($cells['domains'][$domain['ulid']] ?? null);

        $students = [];
        foreach ($timeline['students'] as $student) {
            $figure = $figureOf($student['cells'][$pointKey] ?? []);
            $value = ($figure['value'] ?? null) === null ? null : (string) $figure['value'];
            $band = $value === null ? null : ($figure['band'] ?? null);
            $negative = $value === null ? null : ($band['is_negative'] ?? null);

            $persistent = null;
            if ($line['known'] && $series !== null && $persistence !== null && $persistence['persistence']) {
                $reading = TrajectoryReading::persistent(TimelineSeries::entries(
                    $series['points'],
                    fn (string $key): ?array => $figureOf($student['cells'][$key] ?? []),
                ));
                $persistent = $reading['state'] === 'yes';
            }

            $students[] = [
                'enrollment_ulid' => $student['enrollment_ulid'],
                'name' => $student['name'],
                'class_number' => $student['class_number'],
                'has_value' => $value !== null,
                'value' => $value,
                'band_code' => $band['code'] ?? null,
                'band_label' => $band['label'] ?? null,
                'is_negative' => $negative === null ? null : (bool) $negative,
                'persistent_below_positive' => $persistent,
            ];
        }

        usort($students, fn (array $first, array $second): int => [$first['class_number'] ?? PHP_INT_MAX, $first['name']] <=> [$second['class_number'] ?? PHP_INT_MAX, $second['name']]);

        $withValue = count(array_filter($students, fn (array $student): bool => $student['has_value']));

        return [
            'state' => 'ready',
            'reason' => null,
            'point' => [
                'key' => $point['key'],
                'kind' => $point['kind'],
                'label' => $point['label'],
                'basis' => $point['basis'],
            ],
            'domain' => $domain,
            'negative_line' => $line,
            'denominator' => count($students),
            'with_value' => $withValue,
            'students' => $students,
            'criteria' => $this->criteria($students, $withValue, $line, $persistence),
        ];
    }

    /**
     * What each criterion would pick, and why one does not apply.
     *
     * @param  list<array<string, mixed>>  $students
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>|null  $persistence  `TimelineSeries::availability()`
     * @return array<string, array{code: string, label: string, eligible: bool, reason: string|null, count: int|null, of: int}>
     */
    private function criteria(array $students, int $withValue, array $line, ?array $persistence): array
    {
        $noLine = (string) ($line['text'] ?? __('A escala deste momento não permite dizer onde passa a linha entre positivo e negativo.'));

        $criteria = [];

        foreach (ReadingAnchorCriterion::cases() as $criterion) {
            [$eligible, $reason, $count] = match ($criterion) {
                ReadingAnchorCriterion::BelowPositive => $line['known']
                    ? [true, null, count(array_filter($students, fn (array $student): bool => $student['is_negative'] === true))]
                    : [false, $noLine, null],
                ReadingAnchorCriterion::AtOrAbovePositive => $line['known']
                    ? [true, null, count(array_filter($students, fn (array $student): bool => $student['is_negative'] === false))]
                    : [false, $noLine, null],
                ReadingAnchorCriterion::PersistentBelowPositive => match (true) {
                    ! $line['known'] => [false, $noLine, null],
                    $persistence === null || ! $persistence['persistence'] => [false, (string) ($persistence['reason'] ?? __('Não há momentos comparáveis suficientes para ler resultados abaixo do nível positivo em momentos seguidos.')), null],
                    default => [true, null, count(array_filter($students, fn (array $student): bool => $student['persistent_below_positive'] === true))],
                },
                ReadingAnchorCriterion::FreeSelection => [true, null, null],
            };

            $criteria[$criterion->value] = [
                'code' => $criterion->value,
                'label' => $criterion->label(),
                'eligible' => $eligible,
                'reason' => $reason,
                'count' => $count,
                'of' => $withValue,
            ];
        }

        return $criteria;
    }

    /**
     * @return array<string, mixed>
     */
    private function unavailable(string $pointKey, ?string $domainUlid, string $reason): array
    {
        $criteria = [];
        foreach (ReadingAnchorCriterion::cases() as $criterion) {
            $criteria[$criterion->value] = [
                'code' => $criterion->value,
                'label' => $criterion->label(),
                'eligible' => $criterion === ReadingAnchorCriterion::FreeSelection,
                'reason' => $criterion === ReadingAnchorCriterion::FreeSelection ? null : $reason,
                'count' => null,
                'of' => 0,
            ];
        }

        return [
            'state' => 'unavailable',
            'reason' => $reason,
            'point' => ['key' => $pointKey, 'kind' => null, 'label' => null, 'basis' => null],
            'domain' => $domainUlid === null ? null : ['ulid' => $domainUlid, 'name' => null],
            'negative_line' => ['known' => false, 'reason' => null, 'text' => null, 'negative_levels' => []],
            'denominator' => 0,
            'with_value' => 0,
            'students' => [],
            'criteria' => $criteria,
        ];
    }
}
