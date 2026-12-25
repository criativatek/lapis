<?php

namespace App\Support\Demo;

use App\Domain\Assessment\Analysis\AnalysisBand;
use App\Domain\Assessment\Analysis\Observation;
use App\Domain\Assessment\Analysis\ObservationStatus;
use App\Domain\Assessment\Analysis\ResultsAnalyzer;
use App\Domain\Assessment\Analysis\ScaleThreshold;
use App\Domain\Assessment\CalculationRule;
use App\Domain\Assessment\ScaleBand;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\ProfileVersionDomain;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\StudentItemScore;
use App\Models\SubjectParticipation;
use App\Support\Demo\InMemory\InMemoryClassResults;
use App\Support\Demo\InMemory\InMemoryCoverageExplanation;
use App\Support\Demo\InMemory\InMemoryInstrumentCompleteness;
use App\Support\Demo\InMemory\InMemoryModels;
use App\Support\Demo\InMemory\InMemorySheetElements;
use App\Support\Demo\InMemory\InMemorySheetRows;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * O RECÁLCULO LIVRE da turma de demonstração (D-C3): cenário fictício +
 * alterações do professor → a pauta, TUDO EM MEMÓRIA.
 *
 * Nenhuma fórmula é desta classe. O caminho é o da pauta real, peça a peça:
 *  1. o cenário com as alterações aplicadas (`DemoScenario::withVariation()`,
 *     o mesmo que o gerador usa para as variações pré-calculadas);
 *  2. os `ScoreInput` pelo `scoreInputsFor()` do `ClassResultsCalculator`, que
 *     decide a elegibilidade de cada elemento pela `ElementEligibility`;
 *  3. o `CalculationEngine`, inalterado;
 *  4. a linha de cada aluno pelos métodos da `BuildEvaluationSheet` (proposta
 *     pelo `ScaleProposalResolver`), a explicação do ⚠ pelo `CoverageExplanation`
 *     e os elementos pelo `EvaluationSheetElements`;
 *  5. o resumo da turma por domínio pelo `ResultsAnalyzer`.
 *
 * O que a base de dados teria dito (regra do perfil, bandas, identificadores,
 * que elementos contam, por que ordem) vem da moldura congelada no snapshot
 * (`DemoCalculationFrame`), escrita pelo gerador com os métodos reais.
 *
 * ZERO CONSULTAS, ZERO HTTP E NENHUMA ORGANIZAÇÃO: os modelos que aqui se
 * constroem nunca são lidos nem gravados, e nada é guardado. O teste de
 * paridade compara o resultado, aluno a aluno, com a pauta real sobre a base de
 * dados do gerador.
 */
final class DemoCalculator
{
    private static ?DemoScenario $scenario = null;

    public function __construct(
        private readonly ResultsAnalyzer $analyzer,
    ) {}

    /**
     * O cenário fictício, lido e validado uma vez por processo.
     */
    public static function scenario(): DemoScenario
    {
        return self::$scenario ??= DemoScenario::load();
    }

    public static function forget(): void
    {
        self::$scenario = null;
    }

    /**
     * @param  array<string, mixed>  $variation  `cells` (elemento => aluno => item => pontos | 'absent' | 'not_applicable' | null) e `domain_weights` (domínio => ponderação)
     * @return array{sheet: array<string, mixed>, instruments: list<array<string, mixed>>, domains: list<array<string, mixed>>, analysis: array<string, mixed>}
     */
    public function calculate(array $variation): array
    {
        $snapshot = DemoSnapshot::load();
        $scenario = self::scenario();

        if (($snapshot['scenario']['fingerprint'] ?? null) !== $scenario->fingerprint()) {
            throw new RuntimeException('O snapshot da demonstração não corresponde ao cenário. Gere-o com `php artisan lapis:demo:build`.');
        }

        /** @var array<string, mixed> $frame */
        $frame = $snapshot['calculation'];
        $data = $scenario->withVariation($variation);

        $weightByKey = [];
        foreach ($data['domains'] as $domain) {
            $weightByKey[(string) $domain['key']] = (string) $domain['weight'];
        }

        $profileDomains = $this->profileDomains($frame['profile_domains'], $weightByKey);
        $domainIdByKey = [];
        foreach ($frame['profile_domains'] as $profileDomain) {
            $domainIdByKey[(string) $profileDomain['key']] = (int) $profileDomain['domain_id'];
        }

        // Os pesos na ORDEM em que o perfil os entrega ao motor e com a MESMA
        // forma decimal que a coluna devolve (o cast do modelo, não uma conta).
        $weightsById = $profileDomains->keyBy('domain_id');
        $domainWeights = [];
        foreach ($frame['weight_order'] as $domainKey) {
            $domainId = $domainIdByKey[(string) $domainKey];
            $domainWeights[$domainId] = (string) $weightsById[$domainId]->weight_percent;
        }

        $rule = new CalculationRule(
            absenceMode: $frame['rule']['absence_mode'],
            roundingMode: $frame['rule']['rounding_mode'],
            roundingScale: (int) $frame['rule']['rounding_scale'],
            roundingStage: $frame['rule']['rounding_stage'],
        );
        $scaleBands = array_values(array_map(fn (array $band): ScaleBand => new ScaleBand(
            id: (int) $band['id'],
            bandMin: (string) $band['band_min'],
            bandMax: (string) $band['band_max'],
        ), $frame['scale_bands']));

        $scale = $this->scale($frame['scale']);
        $instruments = $this->instruments($frame['instruments']);
        $enrollments = $this->enrollments($frame['enrollments']);
        $windows = $this->windows($frame['enrollments']);
        $scores = $this->scores($data['cells'], $frame);

        $results = app(InMemoryClassResults::class)->calculateInMemory($enrollments, $instruments, $scores, $windows, $domainWeights, $rule, $scaleBands);

        $instrumentsById = $instruments->keyBy(fn (Instrument $instrument): int => (int) $instrument->getKey());
        $coverage = app(InMemoryCoverageExplanation::class)->usingInstruments($instrumentsById)->forResults($results);
        $elements = app(InMemorySheetElements::class)->usingInstruments($instrumentsById)->forResults($results);
        $rows = app(InMemorySheetRows::class);
        $names = [];
        foreach ($frame['enrollments'] as $enrollment) {
            $names[(int) $enrollment['id']] = (string) $enrollment['name'];
        }

        $students = [];
        foreach ($results as $result) {
            $enrollmentId = (int) $result['enrollment']->getKey();
            $students[] = $rows->row(
                $result['enrollment'],
                $names[$enrollmentId],
                $result['outcome'],
                $profileDomains,
                $scale,
                (string) $frame['sheet_rounding']['mode'],
                (int) $frame['sheet_rounding']['scale'],
                $coverage[$enrollmentId] ?? [],
                $elements[$enrollmentId] ?? [],
                $result['full_absence'],
            );
        }

        // As cores dos domínios ficam as do snapshot (escritas pelo gerador com a
        // paleta real); só a ponderação pode mudar.
        $colors = [];
        foreach ((array) $snapshot['sheet']['domains'] as $domain) {
            $colors[(int) $domain['domain_id']] = $domain['color'] ?? null;
        }

        $sheetDomains = array_values($profileDomains->map(fn (ProfileVersionDomain $profileDomain): array => [
            'domain_id' => (int) $profileDomain->domain_id,
            'name' => (string) $profileDomain->domain?->name,
            'sequence' => (int) $profileDomain->sequence,
            'weight_percent' => (string) $profileDomain->weight_percent,
            'color' => $colors[(int) $profileDomain->domain_id] ?? null,
        ])->all());

        $sheet = [
            'domains' => $sheetDomains,
            'students' => $students,
            'scale' => $snapshot['sheet']['scale'],
        ];

        return [
            'sheet' => $sheet,
            'instruments' => $this->instrumentSummaries($snapshot, $instruments, $enrollments, $scores, $windows),
            'domains' => array_values(array_map(fn (array $profileDomain): array => [
                'key' => (string) $profileDomain['key'],
                'domain_id' => (int) $profileDomain['domain_id'],
                'name' => (string) $profileDomain['name'],
                'weight_percent' => (string) $weightsById[(int) $profileDomain['domain_id']]->weight_percent,
            ], $frame['profile_domains'])),
            'analysis' => $this->analyse($sheet),
        ];
    }

    /**
     * Os elementos de avaliação com o recálculo: os do exemplo ORIGINAL (o
     * recálculo parte sempre dele), com o estado que lá têm — concluir a correção
     * é um ato do professor, que o recálculo não faz —, e com as classificações
     * por registar contadas sobre as células alteradas, pela completude real
     * (`InMemoryInstrumentCompleteness`). A mensagem do gerador ao tentar concluir
     * a correção sai: falava das células do exemplo, não destas.
     *
     * @param  array<string, mixed>  $snapshot
     * @param  Collection<int, Instrument>  $instruments
     * @param  Collection<int, Enrollment>  $enrollments
     * @param  Collection<string, StudentItemScore>  $scores
     * @param  Collection<int, Collection<int, SubjectParticipation>>  $windows
     * @return list<array<string, mixed>>
     */
    private function instrumentSummaries(array $snapshot, Collection $instruments, Collection $enrollments, Collection $scores, Collection $windows): array
    {
        $completeness = app(InMemoryInstrumentCompleteness::class);
        $byKey = [];
        foreach ($snapshot['calculation']['instruments'] as $frameInstrument) {
            $byKey[(string) $frameInstrument['key']] = (int) $frameInstrument['id'];
        }
        $byId = $instruments->keyBy(fn (Instrument $instrument): int => (int) $instrument->getKey());

        return array_values(array_map(function (array $summary) use ($byKey, $byId, $completeness, $enrollments, $scores, $windows): array {
            $instrument = isset($byKey[(string) $summary['key']]) ? $byId->get($byKey[(string) $summary['key']]) : null;

            if ($instrument === null) {
                return $summary;
            }

            return [
                ...$summary,
                'pending' => $completeness->pendingInMemory($instrument, $enrollments, $scores, $windows),
                'completion_refused' => null,
                'recalculated' => true,
            ];
        }, (array) $snapshot['instruments']));
    }

    /**
     * O resumo da turma (global e por domínio) de uma pauta já calculada, pelo
     * `ResultsAnalyzer`: média, mediana e distribuição pelos níveis, sobre os
     * valores exatos que o motor deu. Não recalcula nada; serve tanto a pauta do
     * snapshot como a do recálculo.
     *
     * @param  array<string, mixed>  $sheet
     * @return array{global: array<string, mixed>, domains: array<int, array<string, mixed>>}
     */
    public function analyse(array $sheet): array
    {
        $frame = DemoSnapshot::load()['calculation'];
        $bands = [];

        foreach ($frame['scale']['levels'] as $level) {
            if ($level['band_min_normalized'] === null || $level['band_max_normalized'] === null) {
                continue;
            }

            $bands[] = new AnalysisBand(
                id: (int) $level['id'],
                code: (string) $level['code'],
                label: (string) $level['label'],
                sequence: (int) $level['sequence'],
                isNegative: (bool) $level['is_negative'],
                min: (string) $level['band_min_normalized'],
                max: (string) $level['band_max_normalized'],
            );
        }

        usort($bands, fn (AnalysisBand $left, AnalysisBand $right): int => $left->sequence <=> $right->sequence);
        $threshold = ScaleThreshold::from($bands);

        $global = [];
        $byDomain = [];

        foreach ($sheet['students'] as $student) {
            $key = (string) $student['enrollment_id'];
            $global[] = $this->observation($key, $student['overall']['normalized_value'] ?? null);

            foreach ($student['domains'] as $domain) {
                $byDomain[(int) $domain['domain_id']][] = $this->observation($key, $domain['normalized_value'] ?? null);
            }
        }

        $domains = [];
        foreach ($byDomain as $domainId => $observations) {
            $domains[$domainId] = $this->analyzer->analyse($observations, $bands, $threshold);
        }

        return [
            'global' => $this->analyzer->analyse($global, $bands, $threshold),
            'domains' => $domains,
        ];
    }

    private function observation(string $key, ?string $exact): Observation
    {
        return $exact === null
            ? new Observation($key, ObservationStatus::Pending, null)
            : new Observation($key, ObservationStatus::Classified, $exact);
    }

    /**
     * @param  list<array<string, mixed>>  $frameDomains
     * @param  array<string, string>  $weightByKey
     * @return Collection<int, ProfileVersionDomain>
     */
    private function profileDomains(array $frameDomains, array $weightByKey): Collection
    {
        $profileDomains = [];

        foreach ($frameDomains as $frameDomain) {
            $domain = InMemoryModels::domain(['id' => (int) $frameDomain['domain_id'], 'name' => (string) $frameDomain['name']]);

            $profileDomain = InMemoryModels::profileVersionDomain([
                'domain_id' => (int) $frameDomain['domain_id'],
                'sequence' => (int) $frameDomain['sequence'],
                'weight_percent' => $weightByKey[(string) $frameDomain['key']],
            ]);
            $profileDomain->setRelation('domain', $domain);
            $profileDomains[] = $profileDomain;
        }

        return collect($profileDomains);
    }

    /**
     * @param  array<string, mixed>  $frameScale
     */
    private function scale(array $frameScale): Scale
    {
        $scale = InMemoryModels::scale([
            'id' => (int) $frameScale['id'],
            'name' => (string) $frameScale['name'],
            'kind' => (string) $frameScale['kind'],
            'min_value' => $frameScale['min_value'],
            'max_value' => $frameScale['max_value'],
        ]);

        $levels = [];
        foreach ($frameScale['levels'] as $frameLevel) {
            $level = InMemoryModels::scaleLevel([
                'id' => (int) $frameLevel['id'],
                'scale_id' => (int) $frameScale['id'],
                'code' => $frameLevel['code'],
                'label' => $frameLevel['label'],
                'sequence' => (int) $frameLevel['sequence'],
                'numeric_value' => $frameLevel['numeric_value'],
                'band_min_normalized' => $frameLevel['band_min_normalized'],
                'band_max_normalized' => $frameLevel['band_max_normalized'],
                'is_negative' => (bool) $frameLevel['is_negative'],
            ]);
            $levels[] = $level;
        }

        $scale->setRelation('levels', new EloquentCollection($levels));

        return $scale;
    }

    /**
     * Os elementos que contam, com os itens e as alocações, como o adaptador os
     * carrega (`items.domainAllocations`).
     *
     * @param  list<array<string, mixed>>  $frameInstruments
     * @return Collection<int, Instrument>
     */
    private function instruments(array $frameInstruments): Collection
    {
        $instruments = [];

        foreach ($frameInstruments as $frameInstrument) {
            $instrument = InMemoryModels::instrument([
                'id' => (int) $frameInstrument['id'],
                'title' => (string) $frameInstrument['title'],
                'applied_on' => (string) $frameInstrument['applied_on'],
                'counts_toward_classification' => true,
            ]);

            $items = [];
            foreach ($frameInstrument['items'] as $frameItem) {
                $item = InMemoryModels::instrumentItem([
                    'id' => (int) $frameItem['id'],
                    'instrument_id' => (int) $frameInstrument['id'],
                    'code' => (string) $frameItem['code'],
                    'points_possible' => (string) $frameItem['points_possible'],
                    'is_bonus' => (bool) $frameItem['is_bonus'],
                ]);

                $allocations = [];
                foreach ($frameItem['allocations'] as $frameAllocation) {
                    $allocation = InMemoryModels::itemDomainAllocation([
                        'domain_id' => (int) $frameAllocation['domain_id'],
                        'allocation_percent' => (string) $frameAllocation['allocation_percent'],
                    ]);
                    $allocations[] = $allocation;
                }

                $item->setRelation('domainAllocations', new EloquentCollection($allocations));
                $items[] = $item;
            }

            $instrument->setRelation('items', new EloquentCollection($items));
            $instruments[] = $instrument;
        }

        return collect($instruments);
    }

    /**
     * @param  list<array<string, mixed>>  $frameEnrollments
     * @return Collection<int, Enrollment>
     */
    private function enrollments(array $frameEnrollments): Collection
    {
        $enrollments = [];

        foreach ($frameEnrollments as $frameEnrollment) {
            $enrollment = InMemoryModels::enrollment([
                'id' => (int) $frameEnrollment['id'],
                'class_number' => $frameEnrollment['class_number'],
                'enrolled_on' => (string) $frameEnrollment['enrolled_on'],
                'left_on' => $frameEnrollment['left_on'],
                'status' => (string) $frameEnrollment['status'],
                'late_assessment_authorized_at' => $frameEnrollment['late_assessment_authorized_at'],
            ]);
            $enrollments[] = $enrollment;
        }

        return collect($enrollments);
    }

    /**
     * As janelas de não frequência na forma de `ClassCohort::windowsFor()`.
     *
     * @param  list<array<string, mixed>>  $frameEnrollments
     * @return Collection<int, Collection<int, SubjectParticipation>>
     */
    private function windows(array $frameEnrollments): Collection
    {
        $windows = [];

        foreach ($frameEnrollments as $frameEnrollment) {
            $participations = [];

            foreach ($frameEnrollment['windows'] as $frameWindow) {
                $participation = InMemoryModels::subjectParticipation([
                    'enrollment_id' => (int) $frameEnrollment['id'],
                    'effective_from' => (string) $frameWindow['from'],
                    'effective_until' => $frameWindow['until'],
                ]);
                $participations[] = $participation;
            }

            if ($participations !== []) {
                $windows[(int) $frameEnrollment['id']] = collect($participations);
            }
        }

        return collect($windows);
    }

    /**
     * As células do cenário (já com as alterações) como as linhas que o adaptador
     * lê: uma por célula marcada, nenhuma para «por registar». Os pontos passam
     * pelo cast do próprio modelo, como quando vêm da base de dados.
     *
     * @param  array<string, mixed>  $cells
     * @param  array<string, mixed>  $frame
     * @return Collection<string, StudentItemScore>
     */
    private function scores(array $cells, array $frame): Collection
    {
        $enrollmentIdByKey = [];
        foreach ($frame['enrollments'] as $enrollment) {
            $enrollmentIdByKey[(string) $enrollment['key']] = (int) $enrollment['id'];
        }

        $scores = [];

        foreach ($frame['instruments'] as $frameInstrument) {
            $rows = (array) ($cells[$frameInstrument['key']] ?? []);
            $itemIdByCode = [];
            foreach ($frameInstrument['items'] as $frameItem) {
                $itemIdByCode[(string) $frameItem['code']] = (int) $frameItem['id'];
            }

            foreach ($rows as $studentKey => $row) {
                $enrollmentId = $enrollmentIdByKey[(string) $studentKey] ?? null;

                if ($enrollmentId === null) {
                    continue;
                }

                foreach ((array) $row as $itemCode => $value) {
                    $itemId = $itemIdByCode[(string) $itemCode] ?? null;

                    if ($itemId === null || $value === null) {
                        continue;
                    }

                    $state = match ($value) {
                        'absent' => ResultState::Absent,
                        'not_applicable' => ResultState::NotApplicable,
                        default => ResultState::Assessed,
                    };

                    $score = InMemoryModels::studentItemScore([
                        'enrollment_id' => $enrollmentId,
                        'instrument_item_id' => $itemId,
                        'result_state' => $state->value,
                        'points_earned' => $state === ResultState::Assessed ? (string) $value : null,
                    ]);
                    $scores[$enrollmentId.':'.$itemId] = $score;
                }
            }
        }

        return collect($scores);
    }

    /**
     * As chaves dos elementos que contam para o resultado (os que o recálculo
     * livre deixa alterar), pela ordem do cenário. A pergunta «este instrumento
     * conta?» foi respondida no gerador por `InstrumentEligibility::constrain()`;
     * esta é a lista que saiu de lá.
     *
     * @return list<string>
     */
    public static function editableInstrumentKeys(): array
    {
        return array_values(array_map(
            fn (array $instrument): string => (string) $instrument['key'],
            (array) (DemoSnapshot::load()['calculation']['instruments'] ?? []),
        ));
    }
}
