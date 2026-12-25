<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\Bc;
use App\Domain\Assessment\CalculationOutcome;
use App\Models\AcademicPeriod;
use App\Models\AssessmentMoment;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ItemDomainAllocation;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use Illuminate\Support\Collection;

/**
 * O que muda, aluno a aluno, quando se corrige a cotação ou a configuração de
 * um elemento que já tem resultados (R7, DEC-RESP-20261225-L 13.2).
 *
 * Só LÊ. Quem mostra um estado hipotético (InstrumentBuilder::update) escreve-o
 * numa transação, lê aqui o «antes» e o «depois» com o motor de sempre e
 * desfaz a transação se o professor ainda não confirmou EXATAMENTE este impacto
 * (`fingerprint`) — o padrão de ReassociateClassDomains::preview, com a mesma
 * escrita que depois se aplica.
 *
 * Três leituras por aluno: o resultado neste elemento, o de cada período e o
 * desempenho acumulado em cada período — o acumulado reúne elementos de
 * períodos anteriores, por isso todos os períodos do ano se leem.
 *
 * NUNCA RECALCULA uma decisão confirmada ou publicada nem um momento
 * consolidado: a célula diz que a decisão se mantém (`decision_kept`) e os
 * momentos que leram o elemento são nomeados para dizer que não mudam. O que
 * muda é a leitura viva da Pauta e as propostas por confirmar.
 */
class InstrumentChangeImpact
{
    public const READING_ELEMENT = 'element';

    public function __construct(
        protected ClassResultsCalculator $calculator,
        protected ProposalImpactPreview $texts,
        protected InstrumentStructureLock $structureLock,
    ) {}

    /** Se já há resultados que uma mudança de estrutura possa alterar. */
    public function hasResults(Instrument $instrument): bool
    {
        return StudentItemScore::query()->where('instrument_id', $instrument->getKey())->exists();
    }

    /**
     * Tudo o que entra no cálculo, tal como está guardado — o «antes» e o
     * «depois» da auditoria e parte da impressão digital.
     *
     * @return array<string, mixed>
     */
    public function structure(Instrument $instrument): array
    {
        $items = InstrumentItem::query()
            ->where('instrument_id', $instrument->getKey())
            ->with('domainAllocations')
            ->orderBy('sequence')
            ->get();

        return [
            'total_points' => self::decimal($instrument->total_points),
            'allow_bonus' => (bool) $instrument->allow_bonus,
            'counts_toward_classification' => (bool) $instrument->counts_toward_classification,
            'purpose' => $instrument->purpose,
            'academic_period_id' => (int) $instrument->academic_period_id,
            'applied_on' => $instrument->applied_on->toDateString(),
            'items' => $items->map(fn (InstrumentItem $item): array => [
                'ulid' => $item->ulid,
                'code' => $item->code,
                'points_possible' => self::decimal($item->points_possible),
                'is_bonus' => (bool) $item->is_bonus,
                'domains' => $item->domainAllocations
                    ->sortBy('domain_id')
                    ->map(fn (ItemDomainAllocation $allocation): array => [(int) $allocation->domain_id, self::decimal($allocation->allocation_percent)])
                    ->values()->all(),
            ])->all(),
        ];
    }

    /**
     * As leituras de todos os alunos da turma, como o motor as dá AGORA
     * (dentro da transação de quem chama, com o que lá estiver escrito).
     *
     * @return array<string, array<int, array{value: string|null, text: string, percent: string}>>
     */
    public function readings(Instrument $instrument): array
    {
        $fresh = Instrument::query()->with(['items.domainAllocations', 'schoolClass'])->whereKey($instrument->getKey())->firstOrFail();
        $class = $fresh->schoolClass;
        $version = $class->profileVersion;

        if ($version === null) {
            return [];
        }

        $scale = $version->scale()->with('levels')->first();
        $readings = [];

        foreach ($this->calculator->forInstrumentCohort($class, $fresh, ClassCohort::enrollmentsFor($class)) as $enrollmentId => $outcome) {
            $percent = self::percentText($outcome);
            $readings[self::READING_ELEMENT][(int) $enrollmentId] = ['value' => $outcome->normalizedValue, 'text' => $percent, 'percent' => $percent];
        }

        foreach ($this->periods($class) as $period) {
            foreach ([ClassificationScope::Period, ClassificationScope::Accumulated] as $scope) {
                foreach ($this->calculator->forScope($class, $period, $scope) as $row) {
                    $readings[$scope->value.':'.$period->id][(int) $row['enrollment']->getKey()] = [
                        'value' => $row['outcome']->normalizedValue,
                        'text' => $this->texts->readingText($row['outcome'], $version, $scale),
                        'percent' => self::percentText($row['outcome']),
                    ];
                }
            }
        }

        return $readings;
    }

    /**
     * O antes e o depois, só onde algo muda, e a impressão digital que o
     * professor tem de devolver para confirmar este impacto e nenhum outro.
     *
     * @param  array<string, array<int, array{value: string|null, text: string, percent: string}>>  $before
     * @param  array<string, array<int, array{value: string|null, text: string, percent: string}>>  $after
     * @param  array<string, mixed>  $structureAfter
     * @param  Collection<int, AssessmentMoment>  $moments
     * @return array{rows: list<array<string, mixed>>, affected_enrollment_count: int, changed_result_count: int, moments: list<string>, fingerprint: string}
     */
    public function compare(Instrument $instrument, array $before, array $after, array $structureAfter, Collection $moments): array
    {
        $class = $instrument->schoolClass()->firstOrFail();
        $periods = $this->periods($class)->keyBy('id');
        $frozen = $this->frozenDecisions($class);
        $enrollments = ClassCohort::enrollmentsFor($class);

        $keys = array_values(array_unique([...array_keys($before), ...array_keys($after)]));
        usort($keys, fn (string $a, string $b): int => $this->readingOrder($a, $periods) <=> $this->readingOrder($b, $periods));

        $rows = [];
        $changedResults = 0;
        $signature = [];

        foreach ($enrollments as $enrollmentId => $enrollment) {
            $cells = [];

            foreach ($keys as $key) {
                $was = $before[$key][$enrollmentId] ?? ['value' => null, 'text' => '—', 'percent' => '—'];
                $now = $after[$key][$enrollmentId] ?? ['value' => null, 'text' => '—', 'percent' => '—'];
                [$beforeText, $afterText] = [$was['text'], $now['text']];

                // A proposta lê-se igual (o mesmo nível) mas a percentagem por
                // baixo mudou: diz-se a percentagem, para nunca mostrar «4 → 4».
                if ($beforeText === $afterText && $was['percent'] !== $now['percent']) {
                    [$beforeText, $afterText] = ["{$beforeText} ({$was['percent']})", "{$afterText} ({$now['percent']})"];
                }

                // Uma diferença abaixo do que se mostra (a 2.ª casa decimal de uma
                // percentagem) não é um resultado que o professor leia em lado
                // nenhum: não se pede confirmação por ela. Entra, ainda assim, na
                // impressão digital.
                if (! self::sameValue($was['value'], $now['value'])) {
                    $signature[] = [$enrollmentId, $key, $was['value'], $now['value']];
                }

                if ($beforeText === $afterText) {
                    continue;
                }

                [$scope, $periodId] = $key === self::READING_ELEMENT ? [null, null] : explode(':', $key, 2);
                $period = $periodId === null ? null : $periods->get((int) $periodId);

                $cells[] = [
                    'reading' => $this->readingLabel($key, $period),
                    'before' => $beforeText,
                    'after' => $afterText,
                    // A decisão confirmada ou publicada deste período fica como
                    // está: muda a leitura, não a decisão.
                    'decision_kept' => $period !== null && isset($frozen[$enrollmentId.':'.$period->id.':'.$scope]),
                ];
                $changedResults++;
            }

            if ($cells === []) {
                continue;
            }

            $rows[] = [
                'name' => self::displayName($enrollment),
                'class_number' => $enrollment->class_number,
                'cells' => $cells,
            ];
        }

        return [
            'rows' => $rows,
            'affected_enrollment_count' => count($rows),
            'changed_result_count' => $changedResults,
            'moments' => array_values($moments->map(fn (AssessmentMoment $moment): string => (string) $moment->label)->unique()->all()),
            // Sem os ulids das questões: uma questão acrescentada ganha um ulid
            // novo a cada passagem, e a confirmação nunca coincidiria.
            'fingerprint' => hash('sha256', (string) json_encode([
                'instrument' => (int) $instrument->getKey(),
                'structure' => [
                    ...$structureAfter,
                    'items' => array_map(
                        fn (array $item): array => array_diff_key($item, ['ulid' => true]),
                        is_array($structureAfter['items'] ?? null) ? $structureAfter['items'] : [],
                    ),
                ],
                'changes' => $signature,
            ])),
        ];
    }

    /** @return Collection<int, AcademicPeriod> */
    protected function periods(SchoolClass $class): Collection
    {
        return AcademicPeriod::query()
            ->where('academic_year_id', $class->academic_year_id)
            ->orderBy('sequence')
            ->get();
    }

    /**
     * As decisões confirmadas ou publicadas em vigor, enrollment:period:scope.
     *
     * @return array<string, true>
     */
    protected function frozenDecisions(SchoolClass $class): array
    {
        $keys = [];

        foreach (Classification::query()
            ->whereIn('enrollment_id', $class->enrollments()->select('id'))
            ->whereNotIn('status', [ClassificationStatus::Proposed->value, ClassificationStatus::Superseded->value])
            ->get(['enrollment_id', 'academic_period_id', 'scope']) as $classification) {
            $keys[$classification->enrollment_id.':'.$classification->academic_period_id.':'.$classification->scope->value] = true;
        }

        return $keys;
    }

    /** @param  Collection<int, AcademicPeriod>  $periods */
    protected function readingOrder(string $key, Collection $periods): int
    {
        if ($key === self::READING_ELEMENT) {
            return 0;
        }

        [$scope, $periodId] = explode(':', $key, 2);

        return ((int) ($periods->get((int) $periodId)->sequence ?? 99)) * 10 + ($scope === ClassificationScope::Period->value ? 1 : 2);
    }

    protected function readingLabel(string $key, ?AcademicPeriod $period): string
    {
        if ($key === self::READING_ELEMENT) {
            return 'Neste elemento';
        }

        $label = (string) ($period->label ?? 'Período');

        return str_starts_with($key, ClassificationScope::Accumulated->value.':')
            ? "{$label} — desempenho acumulado"
            : "{$label} — período";
    }

    protected static function percentText(CalculationOutcome $outcome): string
    {
        if ($outcome->normalizedValue === null) {
            return '—';
        }

        return str_replace('.', ',', ProfileVersionComparison::trimZeros(Bc::round(Bc::of($outcome->normalizedValue), 1, 'half_up'))).'%';
    }

    protected static function displayName(Enrollment $enrollment): string
    {
        return optional($enrollment->student->identity)->display_name ?? '(sem identidade)';
    }

    protected static function sameValue(?string $before, ?string $after): bool
    {
        if ($before === null || $after === null) {
            return $before === $after;
        }

        return Bc::compare(Bc::of($before), Bc::of($after)) === 0;
    }

    protected static function decimal(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : number_format((float) $value, 4, '.', '');
    }
}
