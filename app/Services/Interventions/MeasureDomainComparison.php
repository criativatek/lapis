<?php

namespace App\Services\Interventions;

use App\Domain\Assessment\CalculationOutcome;
use App\Models\Enrollment;
use App\Models\EvaluationSheetExport;
use App\Models\Instrument;
use App\Models\Intervention;
use App\Models\InterventionReadingAnchor;
use App\Models\InterventionTargetType;
use App\Models\ReadingAnchorSource;
use App\Models\SchoolClass;
use App\Services\Assessment\Advanced\BuildAssessmentTimeline;
use App\Services\Assessment\Advanced\TimelineComparability;
use App\Services\Assessment\Advanced\TimelineCriteria;
use App\Services\Assessment\BuildResultsProgression;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\InstrumentEligibility;
use App\Support\Assessment\ScaleSummary;
use App\Support\Entitlements\Entitlements;
use App\Support\Interventions\MeasuresReachingEnrollment;
use Illuminate\Support\Collection;

/**
 * «ANTES E DEPOIS» de uma medida que nasceu de uma leitura de resultados (E17, P3;
 * docs/domain-model.md §10.1): no domínio da âncora, os elementos de avaliação anteriores ao início
 * da medida e os de depois, para os alunos da medida.
 *
 * NÃO HÁ SEGUNDO MOTOR. Cada valor é o do motor de sempre (`ClassResultsCalculator::forElements`,
 * com as regras do perfil em vigor) sobre os elementos de um dos lados; que elementos contam é a
 * regra única (`InstrumentEligibility`); a variação é `BuildResultsProgression::movement()`; o que
 * se compara com o quê decide `TimelineComparability`.
 *
 * DESCREVE NOTAS, NÃO CAUSAS. Não calcula eficácia, não conclui e não escreve nada. Quem não tem
 * valor é «sem dados», nunca zero; quem não se compara (domínios diferentes dos dois lados,
 * critérios ou escala alterados desde a leitura) aparece com os dois números e sem variação.
 *
 * QUEM: os mesmos de «ver» e de «ler valores» da âncora (quem chama autoriza `view` na turma;
 * `canRead('instruments')`) e, por ser análise, a capacidade da Análise (`advanced_analytics`).
 */
final class MeasureDomainComparison
{
    public const NOTE = 'Isto descreve as notas, não a causa.';

    public function __construct(
        private readonly ClassResultsCalculator $calculator,
        private readonly InstrumentEligibility $eligibility,
        private readonly Entitlements $entitlements,
    ) {}

    /** O plano e os módulos deixam ler a comparação? (a turma autoriza-se à parte). */
    public function isAvailable(): bool
    {
        return $this->entitlements->canRead('instruments')
            && $this->entitlements->allows(BuildAssessmentTimeline::ANALYTICS_MODULE);
    }

    /**
     * Nulo quando a medida não tem leitura guardada ou quem lê não a pode comparar.
     *
     * @return array<string, mixed>|null
     */
    public function for(Intervention $intervention, SchoolClass $class): ?array
    {
        $intervention->loadMissing(['readingAnchor.domain', 'readingAnchor.assessmentMoment', 'participants']);
        $anchor = $intervention->readingAnchor;

        if ($anchor === null || $intervention->isStudentAnchored() || ! $this->isAvailable()) {
            return null;
        }

        $version = $class->profileVersion;

        if ($version === null) {
            return $this->unavailable(__('Esta turma não tem perfil de avaliação associado: não há o que comparar.'));
        }

        $weights = array_values($version->domains()->get(['domain_id', 'weight_percent'])
            ->map(fn ($domain): array => ['domain_id' => (int) $domain->domain_id, 'weight_percent' => (string) $domain->weight_percent])
            ->all());
        $profileDomains = array_column($weights, 'domain_id');
        $domainId = $anchor->domain_id === null ? null : (int) $anchor->domain_id;

        if ($domainId !== null && ! in_array($domainId, $profileDomains, true)) {
            return $this->unavailable(__('O domínio da leitura guardada já não faz parte do perfil de avaliação da turma: não há o que comparar.'));
        }

        $today = $class->organization->today()->toDateString();
        $startedOn = $intervention->started_on->toDateString();
        $elements = $this->elements($class, $domainId === null ? $profileDomains : [$domainId], $today);

        $before = $elements->filter(fn (Instrument $element): bool => $element->applied_on->toDateString() < $startedOn)->values();
        $after = $elements->filter(fn (Instrument $element): bool => $element->applied_on->toDateString() >= $startedOn)->values();

        $enrollments = $this->studentsOf($intervention, $class);
        $beforeOutcomes = $this->calculator->forElements($class, $before, $enrollments);
        $afterOutcomes = $this->calculator->forElements($class, $after, $enrollments);

        $changed = $this->changesSinceReading($anchor, $version->scale()->with('levels')->first(), $weights);
        $comparable = $changed === [];

        $students = [];
        $counts = ['with_both' => 0, 'only_before' => 0, 'only_after' => 0, 'without' => 0];
        $movements = ['up' => 0, 'flat' => 0, 'down' => 0];
        $otherDomains = 0;
        $partial = false;

        foreach ($enrollments as $enrollment) {
            $id = (int) $enrollment->getKey();
            $first = $this->figure($beforeOutcomes[$id] ?? null, $domainId);
            $second = $this->figure($afterOutcomes[$id] ?? null, $domainId);
            $movement = null;
            $note = null;

            $counts[match (true) {
                $first['value'] !== null && $second['value'] !== null => 'with_both',
                $first['value'] !== null => 'only_before',
                $second['value'] !== null => 'only_after',
                default => 'without',
            }]++;

            $partial = $partial || $first['partial'] || $second['partial'];

            if ($first['value'] !== null && $second['value'] !== null) {
                // O resultado global feito de domínios diferentes não é a mesma quantidade.
                if ($domainId === null && $first['domains'] !== $second['domains']) {
                    $otherDomains++;
                    $note = (string) __('Domínios diferentes antes e depois: sem comparação.');
                } elseif ($comparable) {
                    $movement = BuildResultsProgression::movement($first['value'], $second['value']);

                    if ($movement !== null) {
                        $movements[$movement['direction']]++;
                    }
                }
            }

            $students[] = [
                'enrollment_id' => $id,
                'name' => (string) ($enrollment->student->identity->display_name ?? __('(sem identidade)')),
                'before' => ['value' => $first['value'], 'partial' => $first['partial']],
                'after' => ['value' => $second['value'], 'partial' => $second['partial']],
                'movement' => $movement === null ? null : ['direction' => $movement['direction'], 'points' => $movement['points']],
                'note' => $note,
            ];
        }

        $notices = $changed;
        $composition = $this->compositionNotice($anchor, $enrollments);

        if ($composition !== null) {
            $notices[] = $composition;
        }

        if ($otherDomains > 0) {
            $notices[] = ['code' => 'domains_differ', 'text' => __('Há alunos cujo resultado global, antes e depois, não assenta nos mesmos domínios: para esses não se indica subida nem descida.')];
        }

        if ($partial) {
            $notices[] = ['code' => 'partial_coverage', 'text' => __('Há valores com cobertura parcial (elementos em falta), assinalados com «parcial».')];
        }

        $concludedOn = $intervention->concluded_on?->toDateString();

        if ($concludedOn !== null && $after->contains(fn (Instrument $element): bool => $element->applied_on->toDateString() > $concludedOn)) {
            $notices[] = ['code' => 'after_conclusion', 'text' => __('A medida foi concluída a :date: «depois do início» inclui também elementos posteriores a essa data.', ['date' => $intervention->concluded_on->format('d/m/Y')])];
        }

        return [
            'state' => 'ready',
            'reason' => null,
            'domain' => $anchor->domain?->name,
            'started_on' => $startedOn,
            'before' => ['elements' => $this->present($before)],
            'after' => ['elements' => $this->present($after)],
            'students' => $students,
            'total_students' => count($students),
            ...$counts,
            'movements' => array_sum($movements) === 0 ? null : $movements,
            'notices' => $notices,
            'note' => __(self::NOTE),
        ];
    }

    /**
     * Os elementos que contam para os resultados (a regra do motor), até hoje, com pelo menos um
     * item num dos domínios pedidos.
     *
     * @param  list<int>  $domainIds
     * @return Collection<int, Instrument>
     */
    private function elements(SchoolClass $class, array $domainIds, string $today): Collection
    {
        $query = Instrument::query()->where('class_id', $class->getKey())->whereDate('applied_on', '<=', $today);

        return $this->eligibility->constrain($query)
            ->with('items.domainAllocations')
            ->orderBy('applied_on')
            ->orderBy('id')
            ->get()
            ->toBase()
            ->filter(fn (Instrument $element): bool => $element->items->contains(
                fn ($item): bool => $item->domainAllocations->contains(
                    fn ($allocation): bool => in_array((int) $allocation->domain_id, $domainIds, true),
                ),
            ))
            ->values();
    }

    /**
     * Os alunos da medida: a turma ativa numa medida da turma; senão, os que ela nomeia.
     *
     * @return Collection<int, Enrollment>
     */
    private function studentsOf(Intervention $intervention, SchoolClass $class): Collection
    {
        $query = $intervention->target_type === InterventionTargetType::SchoolClass
            ? $class->activeEnrollments()
            : $class->enrollments()->whereIn('id', MeasuresReachingEnrollment::participantIds($intervention));

        return $query->with('student.identity')->inClassOrder()->get()->toBase();
    }

    /**
     * @return array{value: string|null, partial: bool, domains: list<int>}
     */
    private function figure(?CalculationOutcome $outcome, ?int $domainId): array
    {
        if ($outcome === null) {
            return ['value' => null, 'partial' => false, 'domains' => []];
        }

        $domains = [];
        $value = $domainId === null ? $outcome->normalizedValue : null;
        $partial = $domainId === null && $outcome->coverageWarning;

        foreach ($outcome->domains as $domain) {
            if ($domain->hasValue()) {
                $domains[] = $domain->domainId;
            }

            if ($domain->domainId === $domainId) {
                $value = $domain->normalizedValue;
                $partial = $domain->coverageWarning;
            }
        }

        sort($domains);

        return ['value' => $value, 'partial' => $value !== null && $partial, 'domains' => $domains];
    }

    /**
     * A escala e os pesos de hoje são os da leitura que fundamentou a medida? Sem o demonstrar, não
     * se indica subida nem descida (a regra da Análise: os números ficam lado a lado, sem variação).
     *
     * @param  list<array{domain_id: int, weight_percent: string}>  $weights
     * @return list<array{code: string, text: string}>
     */
    private function changesSinceReading(InterventionReadingAnchor $anchor, mixed $scale, array $weights): array
    {
        $then = $this->signaturesOfReading($anchor);
        $verdict = TimelineComparability::between($then, [
            'percentage_signature' => TimelineCriteria::percentages($weights),
            'level_signature' => TimelineCriteria::levels($scale === null ? null : ScaleSummary::of($scale)),
        ]);

        $notices = [];

        if (! $verdict['percentages']) {
            $notices[] = ['code' => 'criteria_changed', 'text' => __('Os domínios ou os pesos de avaliação não são, de forma demonstrável, os da leitura guardada com a medida: não se indica subida nem descida, e estes valores não se comparam com os dessa leitura.')];
        }

        if (! $verdict['levels']) {
            $notices[] = ['code' => 'scale_changed', 'text' => __('A escala de avaliação não é, de forma demonstrável, a da leitura guardada com a medida: não se indica subida nem descida, e estes valores não se comparam com os dessa leitura.')];
        }

        return $notices;
    }

    /**
     * @return array{percentage_signature: string|null, level_signature: string|null}
     */
    private function signaturesOfReading(InterventionReadingAnchor $anchor): array
    {
        if ($anchor->source_kind === ReadingAnchorSource::Live) {
            return [
                'percentage_signature' => $anchor->basis['percentage_signature'] ?? null,
                'level_signature' => $anchor->basis['level_signature'] ?? null,
            ];
        }

        $sheetId = $anchor->assessmentMoment?->period_sheet_id;
        $export = $sheetId === null ? null : EvaluationSheetExport::query()->find($sheetId);
        $payload = $export !== null && $export->isIntact() ? $export->payload : null;

        return [
            'percentage_signature' => TimelineCriteria::percentages($payload['domains'] ?? []),
            'level_signature' => TimelineCriteria::levels(is_array($payload['scale'] ?? null) ? $payload['scale'] : null),
        ];
    }

    /**
     * Só numa leitura ao vivo se sabe quem eram os alunos quando se decidiu.
     *
     * @param  Collection<int, Enrollment>  $enrollments
     * @return array{code: string, text: string}|null
     */
    private function compositionNotice(InterventionReadingAnchor $anchor, Collection $enrollments): ?array
    {
        if ($anchor->source_kind !== ReadingAnchorSource::Live) {
            return null;
        }

        $then = array_column($anchor->student_values ?? [], 'enrollment_ulid');
        $now = $enrollments->pluck('ulid')->all();

        if (array_diff($then, $now) === [] && array_diff($now, $then) === []) {
            return null;
        }

        return ['code' => 'group_changed', 'text' => __('Os alunos da medida não são os mesmos de quando a leitura foi guardada.')];
    }

    /**
     * @param  Collection<int, Instrument>  $elements
     * @return list<array{title: string, applied_on: string, href: string, provisional: bool}>
     */
    private function present(Collection $elements): array
    {
        return array_values($elements->map(fn (Instrument $element): array => [
            'title' => $element->title,
            'applied_on' => $element->applied_on->toDateString(),
            'href' => route('instruments.show', $element->ulid),
            'provisional' => ! $element->status->isConcluded(),
        ])->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function unavailable(string $reason): array
    {
        return ['state' => 'unavailable', 'reason' => $reason, 'note' => __(self::NOTE)];
    }
}
