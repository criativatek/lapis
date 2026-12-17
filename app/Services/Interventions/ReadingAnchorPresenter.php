<?php

namespace App\Services\Interventions;

use App\Models\Enrollment;
use App\Models\EvaluationSheetExport;
use App\Models\Intervention;
use App\Models\InterventionReadingAnchor;
use App\Models\InterventionTargetType;
use App\Models\ReadingAnchorSource;
use App\Models\SchoolClass;
use App\Support\Entitlements\Entitlements;
use App\Support\Interventions\MeasuresReachingEnrollment;
use Illuminate\Support\Collection;

/**
 * A âncora de leitura de cada medida da lista, como a página «Estratégias e Medidas» a lê (E17, P2).
 *
 * TODOS VEEM DE ONDE VEIO; SÓ QUEM LÊ OS RESULTADOS VÊ OS VALORES. A origem, a data, o domínio e o
 * critério são da medida e acompanham-na. Os valores — do momento congelado ou guardados na âncora —
 * só os recebe quem lê os resultados (`canRead('instruments')`, a regra de «Desde o início desta
 * medida») e apenas os dos alunos que a medida alcança hoje (`MeasuresReachingEnrollment`): nunca os
 * da turma toda numa medida de grupo.
 *
 * SÓ LEITURA, NADA CALCULADO. Um momento consolidado lê-se do conteúdo congelado, que falha fechado
 * se já não corresponde ao seu selo; uma leitura ao vivo é o que ficou guardado. Nada se relê do
 * presente: se um resultado mudar depois, esta página continua a dizer o que se viu.
 *
 * CUSTO CONSTANTE. A lista traz as âncoras e os momentos pré-carregados (`with()`); os conteúdos
 * congelados vêm numa só consulta para todas as medidas, e só quando há valores a mostrar.
 *
 * O texto de aviso é estático e é parte do contrato: não é uma medida de eficácia.
 */
class ReadingAnchorPresenter
{
    public const WARNING = 'Registo do que se viu quando a estratégia foi decidida. Não é uma medida de eficácia.';

    public function __construct(protected Entitlements $entitlements) {}

    /**
     * @param  Collection<int, Intervention>  $interventions  com `participants`, `readingAnchor.assessmentMoment` e `readingAnchor.domain` carregados
     * @return array<string, array<string, mixed>> por ulid da medida; só as que têm âncora
     */
    public function forMeasures(Collection $interventions, SchoolClass $class): array
    {
        $anchored = $interventions->filter(fn (Intervention $intervention): bool => $intervention->readingAnchor !== null);

        if ($anchored->isEmpty()) {
            return [];
        }

        $readsValues = $this->entitlements->canRead('instruments');
        $frozen = $readsValues ? $this->frozenPayloads($anchored) : [];
        $classEnrollments = $readsValues && $anchored->contains(fn (Intervention $intervention): bool => $intervention->target_type === InterventionTargetType::SchoolClass)
            ? $class->enrollments()->get(['id', 'ulid'])
            : collect();

        $presented = [];

        foreach ($anchored as $intervention) {
            /** @var InterventionReadingAnchor $anchor */
            $anchor = $intervention->readingAnchor;

            $presented[$intervention->ulid] = [
                'source_kind' => $anchor->source_kind->value,
                'source_label' => $anchor->source_kind === ReadingAnchorSource::Moment
                    ? __('Momento consolidado «:label»', ['label' => (string) $anchor->assessmentMoment?->label])
                    : __('Período lido com os dados de hoje'),
                'point_label' => $anchor->source_kind === ReadingAnchorSource::Moment
                    ? $anchor->assessmentMoment?->label
                    : ($anchor->basis['point_label'] ?? null),
                'moment_reference_date' => $anchor->assessmentMoment?->reference_date->toDateString(),
                'read_on' => $anchor->read_on->toDateString(),
                'domain' => $anchor->domain?->name,
                'criterion' => $anchor->criterion->value,
                'criterion_label' => $anchor->criterion->label(),
                'reads_values' => $readsValues,
                'values' => $readsValues ? $this->valuesOf($intervention, $anchor, $frozen, $classEnrollments) : null,
                'warning' => __(self::WARNING),
            ];
        }

        return $presented;
    }

    /**
     * Os valores dos alunos que a medida alcança, do momento congelado ou da própria âncora.
     * `null` quando não se podem ler (conteúdo que já não corresponde ao seu selo); lista vazia
     * quando ninguém tem valor guardado.
     *
     * @param  array<int, array<string, mixed>|null>  $frozen  payloads por id do momento
     * @param  Collection<int, Enrollment>  $classEnrollments
     * @return list<array{enrollment_id: int, has_value: bool, value: string|null, band_label: string|null}>|null
     */
    private function valuesOf(Intervention $intervention, InterventionReadingAnchor $anchor, array $frozen, Collection $classEnrollments): ?array
    {
        $ulidToId = $intervention->target_type === InterventionTargetType::SchoolClass
            ? $classEnrollments->pluck('id', 'ulid')->map(fn ($id): int => (int) $id)->all()
            : $intervention->participants->pluck('id', 'ulid')->map(fn ($id): int => (int) $id)->all();

        $values = [];

        if ($anchor->source_kind === ReadingAnchorSource::Live) {
            foreach ($anchor->student_values ?? [] as $entry) {
                $id = $ulidToId[$entry['enrollment_ulid']] ?? null;

                if ($id !== null && MeasuresReachingEnrollment::reaches($intervention, $id)) {
                    $values[] = [
                        'enrollment_id' => $id,
                        'has_value' => $entry['value'] !== null,
                        'value' => $entry['value'],
                        'band_label' => $entry['band_label'],
                    ];
                }
            }

            return $values;
        }

        $payload = $anchor->assessment_moment_id === null ? null : ($frozen[$anchor->assessment_moment_id] ?? null);

        if ($payload === null) {
            return null;
        }

        $idToKnown = array_flip($ulidToId);

        foreach ($payload['students'] ?? [] as $row) {
            $id = (int) ($row['enrollment_id'] ?? 0);

            if (! isset($idToKnown[$id]) || ! MeasuresReachingEnrollment::reaches($intervention, $id)) {
                continue;
            }

            $figure = $anchor->domain_id === null
                ? ($row['overall'] ?? [])
                : $this->domainFigure($row, (int) $anchor->domain_id);

            $value = isset($figure['normalized_value']) && is_numeric($figure['normalized_value']) ? (string) $figure['normalized_value'] : null;

            $values[] = [
                'enrollment_id' => $id,
                'has_value' => $value !== null,
                'value' => $value,
                'band_label' => $value === null ? null : ($figure['scale_level_label'] ?? null),
            ];
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function domainFigure(array $row, int $domainId): array
    {
        foreach ($row['domains'] ?? [] as $figure) {
            if ((int) ($figure['domain_id'] ?? 0) === $domainId) {
                return $figure;
            }
        }

        return [];
    }

    /**
     * Os conteúdos congelados dos momentos ancorados, numa só consulta. Só os que ainda correspondem
     * ao seu selo.
     *
     * @param  Collection<int, Intervention>  $anchored
     * @return array<int, array<string, mixed>|null> por id do momento
     */
    private function frozenPayloads(Collection $anchored): array
    {
        $sheetByMoment = [];

        foreach ($anchored as $intervention) {
            $anchor = $intervention->readingAnchor;

            if ($anchor?->source_kind === ReadingAnchorSource::Moment && $anchor->assessmentMoment?->period_sheet_id !== null) {
                $sheetByMoment[(int) $anchor->assessment_moment_id] = (int) $anchor->assessmentMoment->period_sheet_id;
            }
        }

        if ($sheetByMoment === []) {
            return [];
        }

        $exports = EvaluationSheetExport::query()->whereIn('id', array_unique(array_values($sheetByMoment)))->get()->keyBy('id');

        $payloads = [];
        foreach ($sheetByMoment as $momentId => $sheetId) {
            $export = $exports->get($sheetId);
            $payloads[$momentId] = $export !== null && $export->isIntact() ? $export->payload : null;
        }

        return $payloads;
    }
}
