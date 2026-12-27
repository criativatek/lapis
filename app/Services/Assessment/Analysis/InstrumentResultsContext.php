<?php

namespace App\Services\Assessment\Analysis;

use App\Domain\Assessment\Analysis\AnalysisBand;
use App\Domain\Assessment\Analysis\Observation;
use App\Domain\Assessment\Analysis\ObservationStatus;
use App\Domain\Assessment\Analysis\ScaleThreshold;
use App\Domain\Assessment\CalculationOutcome;
use App\Models\AssessmentProfileVersion;
use App\Models\Domain;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\StudentItemScore;
use App\Services\Assessment\AssessmentSummaryQuery;
use App\Services\Assessment\BonusSummary;
use App\Services\Assessment\ClassCohort;
use App\Services\Assessment\ClassResultsCalculator;
use App\Services\Assessment\FullAbsence;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Assessment\InstrumentEligibility;
use App\Services\Assessment\InstrumentPointsSummary;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * Context A (design spec §2/§4): one instrument's results.
 *
 * THE «GLOBAL» DIMENSION IS THE CLASSIFICATION OF THE ELEMENT (DEC-RESP-20261227-S,
 * docs/adr/0022): the points obtained over the applicable cotação, × 100, read from
 * `InstrumentPointsSummary` — the same figure the grid's «Pontuação obtida» and
 * «Avaliações» show. Every reader of this context (Resultados, its print, the grid
 * PDF and Excel, «Desde o início desta medida», the descriptive report and its
 * statistics) therefore reads the element's own classification.
 *
 * The DOMAINS and the WEIGHTED AVERAGE of the domains come from
 * `ClassResultsCalculator::forInstrumentCohort()` — the same engine and frozen profile
 * rules as the period. The weighted average depends on the profile's weights: it is a
 * complementary indicator (`weightedObservations()`, the grid's secondary «Média
 * ponderada dos domínios»), never the element's classification, and never an analysis
 * dimension of its own. Statuses are derived from the engine's explanation (§3.2).
 */
class InstrumentResultsContext implements ResultsContext
{
    private const PRECEDENCE = [
        'pending', 'under_review', 'absent', 'absent_justified', 'exempt', 'not_applicable', 'annulled',
    ];

    private const ABSENCE_MODE_LABELS = [
        'exclude_all' => 'ausências excluídas do cálculo',
        'zero_all' => 'ausências contam como zero',
        'zero_unjustified_only' => 'ausências injustificadas contam como zero; justificadas são excluídas',
        'exclude_all_warn' => 'ausências excluídas do cálculo, com aviso de cobertura',
    ];

    /** @var list<array{key: string, label: string, observations: list<Observation>}>|null */
    private ?array $dimensionsCache = null;

    /** @var array<int, CalculationOutcome>|null enrollment id => outcome, filled by outcomes() */
    private ?array $outcomesCache = null;

    /** @var array<string, Observation> enrollment key => the weighted average of the domains, filled by dimensions() */
    private array $weightedCache = [];

    /** @var array<int, array<string, mixed>>|null enrollment id => InstrumentPointsSummary figure */
    private ?array $pointsCache = null;

    /** @var EloquentCollection<int, StudentItemScore>|null */
    private ?EloquentCollection $scoresCache = null;

    /** @var list<int>|null */
    private ?array $profileDomainIds = null;

    private ?int $itemsWithoutDomain = null;

    /** @var list<array{id: int, name: string, weight_percent: string|null}>|null */
    private ?array $touchedDomains = null;

    /** @var array<int, string>|null enrollment id => FullAbsence, para quem faltou a tudo */
    private ?array $fullAbsences = null;

    /** @var array<int, true>|null enrollment id => nenhuma questão normal por classificar nem classificada */
    private ?array $blankBonusOnly = null;

    public function __construct(private readonly Instrument $instrument)
    {
        $this->instrument->loadMissing(['items.domainAllocations.domain', 'schoolClass.profileVersion.scale.levels', 'academicPeriod', 'type']);
    }

    public function instrument(): Instrument
    {
        return $this->instrument;
    }

    /**
     * @return array<string, mixed>
     */
    public function identification(): array
    {
        return [
            'ulid' => $this->instrument->ulid,
            'title' => $this->instrument->title,
            'applied_on' => $this->instrument->applied_on->toDateString(),
            'status' => $this->instrument->status->value,
            'status_label' => $this->instrument->status->label(),
            'type' => $this->instrument->type?->name,
            'purpose' => $this->instrument->purpose,
            'purpose_label' => AssessmentSummaryQuery::purposeLabel($this->instrument->purpose),
        ];
    }

    public function isDiagnostic(): bool
    {
        return $this->instrument->purpose === 'diagnostic';
    }

    public function classificatory(): bool
    {
        return ! $this->isDiagnostic();
    }

    /**
     * A configuração EFETIVA — um diagnóstico nunca conta, seja qual for o
     * valor gravado (InstrumentEligibility, a mesma regra do motor).
     */
    public function countsTowardClassification(): bool
    {
        return app(InstrumentEligibility::class)->isConfiguredToCount($this->instrument);
    }

    public function absenceMode(): string
    {
        $version = $this->profileVersion();

        return $version === null ? 'exclude_all_warn' : $version->absence_mode;
    }

    public function absenceModeLabel(): string
    {
        return self::ABSENCE_MODE_LABELS[$this->absenceMode()] ?? $this->absenceMode();
    }

    public function itemsWithoutDomain(): int
    {
        if ($this->itemsWithoutDomain === null) {
            $this->itemsWithoutDomain = $this->instrument->items->filter(
                fn ($item) => $item->domainAllocations->isEmpty(),
            )->count();
        }

        return $this->itemsWithoutDomain;
    }

    /**
     * The domains this instrument's items touch, in the class's profile
     * version order.
     *
     * @return list<array{id: int, name: string, weight_percent: string|null}>
     */
    public function touchedDomains(): array
    {
        if ($this->touchedDomains !== null) {
            return $this->touchedDomains;
        }

        $touchedIds = $this->instrument->items
            ->flatMap(fn ($item) => $item->domainAllocations->pluck('domain_id'))
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->all();

        $version = $this->profileVersion();

        if ($version === null || $touchedIds === []) {
            return $this->touchedDomains = [];
        }

        $weights = $version->domains()->pluck('weight_percent', 'domain_id');

        $ordered = $version->domains()
            ->whereIn('domain_id', $touchedIds)
            ->with('domain')
            ->get();

        $result = [];
        foreach ($ordered as $pvd) {
            $weight = $weights->get($pvd->domain_id);

            $result[] = [
                'id' => (int) $pvd->domain_id,
                'name' => (string) $pvd->domain->name,
                'weight_percent' => $weight !== null ? (string) $weight : null,
            ];
        }

        return $this->touchedDomains = $result;
    }

    public function scale(): ?Scale
    {
        return $this->profileVersion()?->scale;
    }

    /**
     * @return list<AnalysisBand>
     */
    public function bands(): array
    {
        $scale = $this->scale();

        if ($scale === null) {
            return [];
        }

        return array_values($scale->levels
            ->filter(fn ($level) => $level->band_min_normalized !== null && $level->band_max_normalized !== null)
            ->sortBy('sequence')
            ->map(fn ($level) => new AnalysisBand(
                id: $level->id,
                code: $level->code,
                label: $level->label,
                sequence: $level->sequence,
                isNegative: (bool) $level->is_negative,
                min: (string) $level->band_min_normalized,
                max: (string) $level->band_max_normalized,
            ))
            ->all());
    }

    /**
     * The scale's own negative/non-negative boundary (design addendum, Q3) —
     * never a universal constant. See `ScaleThreshold` for the derivation
     * rule; null when the scale does not define one unambiguously.
     */
    public function threshold(): ?string
    {
        return ScaleThreshold::from($this->bands());
    }

    /**
     * O bónus de um aluno neste elemento, tal como o motor o explicou (BonusSummary), ou null.
     * Usa o mesmo cálculo da coorte que `dimensions()` já fez: nenhuma consulta a mais.
     *
     * @return array<string, mixed>|null
     */
    public function bonusSummaryFor(int $enrollmentId): ?array
    {
        $outcome = $this->outcomes()[$enrollmentId] ?? null;

        return $outcome === null ? null : BonusSummary::fromExplanation($outcome->explanation);
    }

    /**
     * The engine's reading of this element for every student of the cohort — the domains and
     * the weighted average of the domains — in one pass.
     *
     * @return array<int, CalculationOutcome> enrollment id => outcome; empty without a profile
     */
    private function outcomes(): array
    {
        if ($this->outcomesCache !== null) {
            return $this->outcomesCache;
        }

        if ($this->profileVersion() === null) {
            return $this->outcomesCache = [];
        }

        // The engine's reading and the cells this context reads itself (the element's classification, the
        // states) come from ONE read: inside one transaction, so that on MySQL (REPEATABLE READ) a mark saved
        // in between cannot make the classification and the domains describe two different grids.
        // The whole cohort in one pass: the per-student loader paid about four queries for each of them.
        [$this->outcomesCache, $this->scoresCache] = DB::transaction(fn (): array => [
            app(ClassResultsCalculator::class)->forInstrumentCohort(
                $this->instrument->schoolClass,
                $this->instrument,
                ClassCohort::enrollmentsFor($this->instrument->schoolClass)->values(),
            ),
            $this->scoresCache ?? StudentItemScore::query()->where('instrument_id', $this->instrument->getKey())->get(),
        ]);

        return $this->outcomesCache;
    }

    /**
     * The classification of the element for every student of the cohort (InstrumentPointsSummary):
     * the points obtained over the applicable cotação, with the profile's absence rule and the
     * engine's bonus rule.
     *
     * @return array<int, array<string, mixed>> enrollment id => figure
     */
    public function points(): array
    {
        if ($this->pointsCache !== null) {
            return $this->pointsCache;
        }

        // The bonus adjustment is read from outcomes() (bonusSummaryFor): computed first.
        $this->outcomes();

        return $this->pointsCache = app(InstrumentPointsSummary::class)->forInstrument(
            $this->instrument,
            ClassCohort::enrollmentsFor($this->instrument->schoolClass)->values(),
            $this->scores(),
            $this,
            $this->profileDomainIds(),
        );
    }

    /**
     * The weighted average of the domains, per student — the engine's global, with the profile's
     * weights. A complementary indicator only (the grid's «Média ponderada dos domínios»).
     *
     * @return array<string, Observation> enrollment key => observation
     */
    public function weightedObservations(): array
    {
        $this->dimensions();

        return $this->weightedCache;
    }

    /**
     * @return list<array{key: string, label: string, observations: list<Observation>}>
     */
    public function dimensions(): array
    {
        if ($this->dimensionsCache !== null) {
            return $this->dimensionsCache;
        }

        $class = $this->instrument->schoolClass;

        if ($this->profileVersion() === null) {
            return $this->dimensionsCache = [
                ['key' => 'global', 'label' => 'Classificação do elemento', 'observations' => []],
            ];
        }

        $enrollments = ClassCohort::enrollmentsFor($class)->values();
        $touchedDomains = $this->touchedDomains();

        $outcomes = $this->outcomes();
        $points = $this->points();

        $globalObservations = [];
        $domainObservations = [];
        foreach ($touchedDomains as $domain) {
            $domainObservations[$domain['id']] = [];
        }

        foreach ($enrollments as $enrollment) {
            $outcome = $outcomes[(int) $enrollment->getKey()] ?? null;

            if ($outcome === null) {
                continue;
            }

            $key = (string) $enrollment->getKey();

            $weighted = $this->weightedObservation($key, $outcome);
            $this->weightedCache[$key] = $weighted;
            $globalObservations[] = $this->elementObservation($key, $weighted, $points[(int) $enrollment->getKey()] ?? null);

            foreach ($touchedDomains as $domain) {
                $domainObservations[$domain['id']][] = $this->domainObservation($key, $outcome, (int) $domain['id']);
            }
        }

        $dimensions = [
            ['key' => 'global', 'label' => 'Classificação do elemento', 'observations' => $globalObservations],
        ];

        foreach ($touchedDomains as $domain) {
            $dimensions[] = [
                'key' => 'd'.$domain['id'],
                'label' => $domain['name'],
                'observations' => $domainObservations[$domain['id']],
            ];
        }

        return $this->dimensionsCache = $dimensions;
    }

    /**
     * @return list<string>
     */
    public function notes(): array
    {
        $notes = [];

        if ($this->profileVersion() === null) {
            $notes[] = 'Esta turma não tem um perfil de avaliação ativo — não é possível calcular resultados para este instrumento.';

            return $notes;
        }

        $notes[] = 'A classificação do elemento é a pontuação obtida sobre a cotação aplicável a cada aluno. '
            .'O desempenho por domínio é calculado pelo motor de avaliação, domínio a domínio.';

        $notes[] = 'Regra de ausências desta turma: '.$this->absenceModeLabel().'.';

        $threshold = $this->threshold();
        $notes[] = $threshold === null
            ? 'A escala configurada não define uma fronteira quantitativa inequívoca entre apreciações negativas e não '
                .'negativas; não é apresentado um limiar.'
            : 'O limiar de '.str_replace('.', ',', $threshold).' % é aplicado ao valor exato do resultado, antes do '
                .'arredondamento usado para apresentação.';

        if ($this->itemsWithoutDomain() > 0) {
            $count = $this->itemsWithoutDomain();
            $notes[] = $count === 1
                ? '1 questão deste elemento não tem domínio atribuído: conta para a classificação do elemento, mas não para o desempenho por domínio.'
                : "{$count} questões deste elemento não têm domínio atribuído: contam para a classificação do elemento, mas não para o desempenho por domínio.";
        }

        if ($this->isDiagnostic()) {
            $notes[] = 'Finalidade diagnóstica: os resultados servem para identificar potencialidades, dificuldades e '
                .'necessidades de acompanhamento. Os instrumentos de avaliação diagnóstica não contribuem para as médias '
                .'classificativas.';
        }

        return $notes;
    }

    private function profileVersion(): ?AssessmentProfileVersion
    {
        return $this->instrument->schoolClass->profileVersion;
    }

    /**
     * The classification of the element: the points figure when there is one; otherwise the state the
     * engine's explanation gives (absent, exempt, pending…), as before. A student the element does not
     * apply to is out of scope whatever the engine read.
     *
     * @param  array<string, mixed>|null  $figure  InstrumentPointsSummary
     */
    private function elementObservation(string $key, Observation $weighted, ?array $figure): Observation
    {
        if ($figure !== null && ($figure['applies'] ?? true) === false) {
            return new Observation($key, ObservationStatus::OutOfScope, null, false);
        }

        $percent = $figure['percent_exact'] ?? null;

        if ($figure !== null && is_string($percent)) {
            return new Observation(
                $key,
                ObservationStatus::Classified,
                $percent,
                (bool) ($figure['partial'] ?? false),
                is_string($figure['counted_exact'] ?? null) ? $figure['counted_exact'] : null,
                is_string($figure['possible_exact'] ?? null) ? $figure['possible_exact'] : null,
            );
        }

        // No classification: the state is read from the cells of EVERY question that counts for the element
        // (with or without a domain), as «Avaliações» reads it — never from the engine's explanation, which
        // only sees the questions of the profile's domains (an element without domains lost «Faltou» and
        // «Dispensado» there).
        return new Observation($key, $this->elementStatus((int) $key), null, false);
    }

    /**
     * The state of a student with no classification in this element, from the cells of the questions that
     * count for it (InstrumentPointsSummary::elementItems), normal questions only (a blank bonus decides
     * nothing): the highest of pending > under_review > absent > absent_justified > exempt > not_applicable >
     * annulled; a question without a cell is pending.
     */
    private function elementStatus(int $enrollmentId): ObservationStatus
    {
        $cells = $this->scores()->where('enrollment_id', $enrollmentId)->keyBy('instrument_item_id');
        $reasons = [];

        foreach (InstrumentPointsSummary::elementItems($this->instrument->items, $this->profileDomainIds()) as $item) {
            if ($item->is_bonus) {
                continue;
            }

            $state = $cells->get($item->getKey())->result_state ?? ResultState::Pending;

            if ($state !== ResultState::Assessed) {
                $reasons[] = ['item' => (string) $item->code, 'reason' => $state->value];
            }
        }

        [$status] = $this->deriveStatus($reasons);

        return $status;
    }

    /** @return list<int>|null */
    private function profileDomainIds(): ?array
    {
        return $this->profileDomainIds ??= InstrumentPointsSummary::profileDomainIdsOf($this->instrument);
    }

    private function weightedObservation(string $key, CalculationOutcome $outcome): Observation
    {
        $allExcluded = $this->mergedExcluded($outcome->explanation['domains'] ?? []);
        $excluded = $this->withoutBlankBonus($key, $allExcluded);

        if ($outcome->normalizedValue !== null) {
            return new Observation($key, ObservationStatus::Classified, $outcome->normalizedValue, $this->isPartial($excluded));
        }

        return new Observation($key, $this->statusFor($key, $allExcluded, $excluded), null, false);
    }

    private function domainObservation(string $key, CalculationOutcome $outcome, int $domainId): Observation
    {
        $domainOutcome = null;
        $domainExplanation = null;
        foreach ($outcome->domains as $index => $domain) {
            if ($domain->domainId === $domainId) {
                $domainOutcome = $domain;
                $domainExplanation = ($outcome->explanation['domains'] ?? [])[$index] ?? null;

                break;
            }
        }

        if ($domainOutcome === null) {
            return new Observation($key, ObservationStatus::OutOfScope, null, false);
        }

        $allExcluded = $domainExplanation['excluded'] ?? [];
        $excluded = $this->withoutBlankBonus($key, $allExcluded);

        if ($domainOutcome->normalizedValue !== null) {
            return new Observation(
                $key,
                ObservationStatus::Classified,
                $domainOutcome->normalizedValue,
                $this->isPartial($excluded),
                $domainOutcome->pointsEarned,
                $domainOutcome->pointsPossible,
            );
        }

        return new Observation($key, $this->statusFor($key, $allExcluded, $excluded), null, false);
    }

    /**
     * Quando nenhuma questão normal está classificada, por avaliar ou em revisão (falta integral,
     * dispensa, anulação, «não aplicável»), uma célula de bónus em branco não está por avaliar — sai
     * das exclusões ANTES de se derivar o estado e a marca de parcial. Cada domínio continua a dizer o
     * que as suas outras questões dizem. Nesse caso um «pending» só pode ser de um bónus.
     *
     * @param  list<array{item: string, reason: string}>  $excluded
     * @return list<array{item: string, reason: string}>
     */
    private function withoutBlankBonus(string $enrollmentId, array $excluded): array
    {
        $blank = fn (array $item): bool => $item['reason'] === ResultState::Pending->value;

        if (array_filter($excluded, $blank) === []) {
            return $excluded;
        }

        $this->loadParticipation();

        if (! isset($this->blankBonusOnly[(int) $enrollmentId])) {
            return $excluded;
        }

        return array_values(array_filter($excluded, fn (array $item): bool => ! $blank($item)));
    }

    /**
     * @param  list<array{item: string, reason: string}>  $allExcluded
     * @param  list<array{item: string, reason: string}>  $excluded  o resultado de `withoutBlankBonus()`
     */
    private function statusFor(string $enrollmentId, array $allExcluded, array $excluded): ObservationStatus
    {
        // Um domínio que só tinha o bónus em branco: não há outra questão a dizer nada, diz-se o que
        // o elemento inteiro diz (a falta; sem falta integral, «não aplicável»).
        if ($excluded === [] && $allExcluded !== []) {
            // NUNCA fullAbsenceFor(): chama dimensions(), e é dentro dele que estamos (recursão sem fim
            // num domínio só de bónus).
            $this->loadParticipation();
            $absence = $this->fullAbsences[(int) $enrollmentId] ?? null;

            return $absence === null ? ObservationStatus::NotApplicable : ObservationStatus::from($absence);
        }

        [$status] = $this->deriveStatus($excluded);

        return $status;
    }

    /** O estado de participação deste aluno neste elemento (FullAbsence), ou null. */
    public function fullAbsenceFor(int $enrollmentId): ?string
    {
        $this->outcomes();
        $this->loadParticipation();

        return $this->fullAbsences[$enrollmentId] ?? null;
    }

    /**
     * A ausência integral de UM aluno, sobre as células deste elemento (a regra é
     * InstrumentCompleteness::isFullAbsence, sobre as questões sem bónus). Também a lê o documento
     * da grelha, para não marcar como parcial uma linha em que só falta um bónus que não se aplica.
     *
     * @param  iterable<int, InstrumentItem>  $items
     * @param  array<int, StudentItemScore>  $scoresByItemId
     */
    public static function isFullAbsence(iterable $items, array $scoresByItemId): bool
    {
        $normalStates = [];

        foreach ($items as $item) {
            if (! $item->is_bonus) {
                $normalStates[] = ($scoresByItemId[(int) $item->getKey()] ?? null)->result_state ?? ResultState::Pending;
            }
        }

        return InstrumentCompleteness::isFullAbsence($normalStates);
    }

    /**
     * A participação lê-se das células de TODAS as questões normais do elemento (já lidas para a
     * classificação; nenhuma consulta a mais) — nunca da explicação do motor, que não vê as questões sem
     * domínio: um elemento sem domínios perdia «Faltou».
     */
    private function loadParticipation(): void
    {
        if ($this->fullAbsences !== null) {
            return;
        }

        // A mesma leitura das células que o motor usou (outcomes()).
        $this->outcomes();
        $this->fullAbsences = [];
        $this->blankBonusOnly = [];

        $byEnrollment = $this->scores()->groupBy('enrollment_id');

        foreach ($byEnrollment as $enrollmentId => $scores) {
            $byItem = $scores->keyBy('instrument_item_id')->all();
            $normalStates = [];

            foreach ($this->instrument->items as $item) {
                if (! $item->is_bonus) {
                    $normalStates[] = ($byItem[(int) $item->getKey()] ?? null)->result_state ?? ResultState::Pending;
                }
            }

            $absence = FullAbsence::of($normalStates);

            if ($absence !== null) {
                $this->fullAbsences[(int) $enrollmentId] = $absence;
            }

            $open = [ResultState::Assessed, ResultState::Pending, ResultState::UnderReview];

            if ($normalStates !== [] && array_filter($normalStates, fn (ResultState $state): bool => in_array($state, $open, true)) === []) {
                $this->blankBonusOnly[(int) $enrollmentId] = true;
            }
        }
    }

    /**
     * Every cell of this element, read once.
     *
     * @return EloquentCollection<int, StudentItemScore>
     */
    private function scores(): EloquentCollection
    {
        // Lidas com as do motor, na mesma transação (outcomes()); sem perfil, sozinhas.
        $this->outcomes();

        return $this->scoresCache ??= StudentItemScore::query()
            ->where('instrument_id', $this->instrument->getKey())
            ->get();
    }

    /**
     * Every exclusion across the domain explanations, NOT deduplicated. Only the
     * set of reasons matters downstream (status precedence, partial, out of
     * scope), and an item code is unique only within its GROUP — two «Q1» in
     * different groups are different items, so keying by code would let one
     * state silently overwrite another.
     *
     * @param  list<array<string, mixed>>  $domainExplanations
     * @return list<array{item: string, reason: string}>
     */
    private function mergedExcluded(array $domainExplanations): array
    {
        $all = [];
        foreach ($domainExplanations as $domainExplanation) {
            foreach ($domainExplanation['excluded'] ?? [] as $excluded) {
                $all[] = $excluded;
            }
        }

        return $all;
    }

    /**
     * @param  list<array{item: string, reason: string}>  $excluded
     */
    private function isPartial(array $excluded): bool
    {
        foreach ($excluded as $item) {
            if (in_array($item['reason'], ['pending', 'under_review'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * §3.2: every item excluded as `not_applicable_to_enrollment` → out of
     * scope. Otherwise, the highest-precedence real state among the excluded
     * items — pending > under_review > absent > absent_justified > exempt >
     * not_applicable > annulled.
     *
     * @param  list<array{item: string, reason: string}>  $excluded
     * @return array{0: ObservationStatus}
     */
    private function deriveStatus(array $excluded): array
    {
        if ($excluded === []) {
            // No item touched this dimension at all for this student — treat
            // as pending rather than inventing a status.
            return [ObservationStatus::Pending];
        }

        $reasons = array_map(fn (array $item) => $item['reason'], $excluded);
        $realReasons = array_values(array_filter($reasons, fn (string $reason) => $reason !== 'not_applicable_to_enrollment'));

        if ($realReasons === []) {
            return [ObservationStatus::OutOfScope];
        }

        foreach (self::PRECEDENCE as $candidate) {
            if (in_array($candidate, $realReasons, true)) {
                return [ObservationStatus::from($candidate)];
            }
        }

        return [ObservationStatus::NotApplicable];
    }
}
