<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\CalculationEngine;
use App\Domain\Assessment\CalculationOutcome;
use App\Domain\Assessment\CalculationRule;
use App\Domain\Assessment\ElementEligibility;
use App\Domain\Assessment\ScaleBand;
use App\Domain\Assessment\ScoreInput;
use App\Models\AcademicPeriod;
use App\Models\AssessmentProfileVersion;
use App\Models\ClassificationScope;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\ResultState;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\SubjectParticipation;
use App\Support\Assessment\AssessmentCutoff;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * The impure adapter around CalculationEngine: it loads a class's scores from the
 * database, resolves which instruments apply to each enrollment (the derived
 * late-entry rule, §11.4), and feeds plain data to the pure engine.
 *
 * The engine holds all the arithmetic and rules; this holds all the Eloquent.
 * That split is what lets the engine be tested without a database (§13.1).
 */
class ClassResultsCalculator
{
    public function __construct(
        protected CalculationEngine $engine,
        protected InstrumentEligibility $eligibility = new InstrumentEligibility,
    ) {}

    /**
     * @return list<array{enrollment: Enrollment, outcome: CalculationOutcome, full_absence: array{overall: string|null, domains: array<int, string>, elements: array<int, array<int, string>>}}>
     */
    public function forPeriod(SchoolClass $class, AcademicPeriod $period, ?AssessmentCutoff $cutoff = null): array
    {
        return $this->forScope($class, $period, ClassificationScope::Period, cutoff: $cutoff);
    }

    /**
     * The year-to-date result at a period boundary (§6.3, Q4). With
     * `accumulated_mode = all_valid_year_elements` the engine reprocesses the raw
     * elements of every contributing period up to and including this one — never
     * an average of period averages, which would over-weight the earliest marks.
     *
     * @return list<array{enrollment: Enrollment, outcome: CalculationOutcome, full_absence: array{overall: string|null, domains: array<int, string>, elements: array<int, array<int, string>>}}>
     */
    public function forAccumulated(SchoolClass $class, AcademicPeriod $period, ?AssessmentCutoff $cutoff = null): array
    {
        return $this->forScope($class, $period, ClassificationScope::Accumulated, cutoff: $cutoff);
    }

    /**
     * @param  AssessmentProfileVersion|null  $versionOverride  compute under this version instead of the class's current one — used to preview a profile migration's impact (A4) without touching the class
     * @return list<array{enrollment: Enrollment, outcome: CalculationOutcome, full_absence: array{overall: string|null, domains: array<int, string>, elements: array<int, array<int, string>>}}>
     */
    public function forScope(
        SchoolClass $class,
        AcademicPeriod $period,
        ClassificationScope $scope,
        ?AssessmentProfileVersion $versionOverride = null,
        ?AssessmentCutoff $cutoff = null,
    ): array {
        $version = $versionOverride ?? $class->profileVersion;
        $cutoff ??= AssessmentCutoff::none();

        if ($version === null) {
            return [];
        }

        [$rule, $domainWeights, $scaleBands] = $this->calculationConfiguration($version);

        $instruments = $this->instrumentsInScope($class, $period, $scope, $version, $cutoff);

        $scoresByEnrollmentItem = StudentItemScore::query()
            ->whereIn('instrument_id', $instruments->pluck('id'))
            ->get()
            ->keyBy(fn (StudentItemScore $score) => $score->enrollment_id.':'.$score->instrument_item_id);

        $results = [];

        // DECISÃO DO PRODUCT OWNER (regra das duas perguntas): um resultado
        // de período/acumulado é a soma de ELEMENTOS, e cada elemento é uma
        // pergunta do tipo (A) — decidida pela SUA data, nunca pelo cohort a
        // uma única data de referência. Excluir a matrícula em bloco (como
        // `attending()` fazia) apagava retroativamente instrumentos de
        // outubro só porque uma janela de não-frequência abriu em janeiro.
        // Todas as matrículas entram (`all()`); é `scoreInputsFor()` que
        // decide, elemento a elemento, a elegibilidade real
        // (`ElementEligibility::appliesTo()`).
        $enrollments = ClassCohort::enrollmentsFor($class)->values();
        $windows = ClassCohort::windowsFor($enrollments->map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey()));

        foreach ($enrollments as $enrollment) {
            $scoreInputs = $this->scoreInputsFor($enrollment, $instruments, $scoresByEnrollmentItem, $windows);

            $results[] = [
                'enrollment' => $enrollment,
                'outcome' => $this->engine->calculate($scoreInputs, $domainWeights, $rule, $scaleBands),
                'full_absence' => FullAbsence::fromInputs($scoreInputs, array_map(intval(...), array_keys($domainWeights))),
            ];
        }

        return $results;
    }

    /**
     * One student's result in each instrument, through the same engine and
     * frozen profile rules used by period and accumulated results.
     *
     * @param  Collection<int, Instrument>  $instruments
     * @return array<int, CalculationOutcome>
     */
    public function forInstruments(SchoolClass $class, Enrollment $enrollment, Collection $instruments): array
    {
        $version = $class->profileVersion;

        if ($version === null || $instruments->isEmpty()) {
            return [];
        }

        [$rule, $domainWeights, $scaleBands] = $this->calculationConfiguration($version);

        foreach ($instruments as $instrument) {
            $instrument->loadMissing('items.domainAllocations');
        }

        $scores = StudentItemScore::query()
            ->where('enrollment_id', $enrollment->getKey())
            ->whereIn('instrument_id', $instruments->pluck('id'))
            ->get()
            ->keyBy(fn (StudentItemScore $score) => $score->enrollment_id.':'.$score->instrument_item_id);

        $windows = ClassCohort::windowsFor(collect([(int) $enrollment->getKey()]));

        $results = [];

        foreach ($instruments as $instrument) {
            $inputs = $this->scoreInputsFor($enrollment, collect([$instrument]), $scores, $windows);
            $results[(int) $instrument->getKey()] = $this->engine->calculate($inputs, $domainWeights, $rule, $scaleBands);
        }

        return $results;
    }

    /**
     * One instrument's result for EVERY given enrollment, in one pass.
     *
     * THE SAME ENGINE, THE SAME RULES, THE SAME INPUTS as `forInstruments()` —
     * `calculationConfiguration()` and `scoreInputsFor()` are the very methods it
     * calls — only the loading changes: the profile's weights and scale bands, the
     * instrument's scores and the non-attendance windows are read ONCE for the
     * class instead of once per student. Asking `forInstruments()` for each of
     * thirty students cost about four queries each; this costs the same four for
     * the whole class, which is what a document that reads a full cohort needs.
     * `ClassResultsCalculatorTest` holds the two to the same outcome, student by
     * student.
     *
     * @param  Collection<int, Enrollment>  $enrollments
     * @return array<int, CalculationOutcome> keyed by enrollment id; empty without a profile
     */
    public function forInstrumentCohort(SchoolClass $class, Instrument $instrument, Collection $enrollments): array
    {
        return $this->forElements($class, collect([$instrument]), $enrollments);
    }

    /**
     * The result of every given enrollment over a CHOSEN set of elements, taken together — the same
     * engine, rules and inputs as above; only the set of instruments is the caller's. It is how a
     * reading that is not a period (the elements before and after a measure started, E17) gets its
     * figures without a second calculation. The caller applies the eligibility rule
     * (`InstrumentEligibility::constrain()`); constant number of queries whatever the class.
     *
     * @param  Collection<int, Instrument>  $instruments
     * @param  Collection<int, Enrollment>  $enrollments
     * @return array<int, CalculationOutcome> keyed by enrollment id; empty without a profile, elements or students
     */
    public function forElements(SchoolClass $class, Collection $instruments, Collection $enrollments): array
    {
        $version = $class->profileVersion;

        if ($version === null || $instruments->isEmpty() || $enrollments->isEmpty()) {
            return [];
        }

        [$rule, $domainWeights, $scaleBands] = $this->calculationConfiguration($version);

        foreach ($instruments as $instrument) {
            $instrument->loadMissing('items.domainAllocations');
        }

        $enrollmentIds = $enrollments->map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey());

        $scores = StudentItemScore::query()
            ->whereIn('instrument_id', $instruments->map(fn (Instrument $instrument): int => (int) $instrument->getKey())->values()->all())
            ->whereIn('enrollment_id', $enrollmentIds)
            ->get()
            ->keyBy(fn (StudentItemScore $score) => $score->enrollment_id.':'.$score->instrument_item_id);

        $windows = ClassCohort::windowsFor($enrollmentIds);

        $results = [];

        foreach ($enrollments as $enrollment) {
            $inputs = $this->scoreInputsFor($enrollment, $instruments, $scores, $windows);
            $results[(int) $enrollment->getKey()] = $this->engine->calculate($inputs, $domainWeights, $rule, $scaleBands);
        }

        return $results;
    }

    /**
     * @return array{0: CalculationRule, 1: array<int, string>, 2: list<ScaleBand>}
     */
    protected function calculationConfiguration(AssessmentProfileVersion $version): array
    {
        $absence = match ($version->absence_mode) {
            'exclude_all', 'zero_all', 'zero_unjustified_only', 'exclude_all_warn' => $version->absence_mode,
            default => 'exclude_all_warn',
        };
        $rounding = match ($version->rounding_mode) {
            'half_up', 'half_down', 'half_even', 'ceil', 'floor', 'none' => $version->rounding_mode,
            default => 'half_up',
        };
        $stage = match ($version->rounding_stage) {
            'final_only', 'each_domain', 'each_stage' => $version->rounding_stage,
            default => 'final_only',
        };

        $rule = new CalculationRule(
            absenceMode: $absence,
            roundingMode: $rounding,
            roundingScale: $version->rounding_scale,
            roundingStage: $stage,
        );

        /** @var array<int, string> $domainWeights */
        $domainWeights = $version->domains()->pluck('weight_percent', 'domain_id')->all();

        /** @var list<ScaleBand> $scaleBands */
        $scaleBands = $version->scale->levels()
            ->whereNotNull('band_min_normalized')
            ->whereNotNull('band_max_normalized')
            ->get()
            ->map(fn ($level): ScaleBand => new ScaleBand(
                id: $level->id,
                bandMin: (string) $level->band_min_normalized,
                bandMax: (string) $level->band_max_normalized,
            ))
            ->all();

        return [$rule, $domainWeights, $scaleBands];
    }

    /**
     * The instruments a scope actually reads — the ONE definition of «what
     * counts», reachable by name.
     *
     * IT WAS ALREADY THIS QUERY, inline in `forScope`. It has a name now because
     * a second reader appeared: the breakdown that explains an accumulated
     * figure to the teacher has to walk exactly the evidence the engine walked,
     * and a copy of the eligibility rule — the periods in scope plus
     * InstrumentEligibility::constrain() — would be a second answer to «what
     * counted» that could one day disagree with the first. Nothing about the
     * selection changed; it is now expressed through the one shared policy.
     *
     * Instruments that may count: InstrumentEligibility::constrain() —
     * configured to count, not diagnostic, and in a state the engine reads.
     * A period result sees only its period; an accumulated
     * result sees every contributing period up to it (the union of raw
     * elements, Q4).
     *
     * THE ONE PLACE A CUTOFF IS APPLIED. It narrows the evidence before the
     * engine ever sees it, on `applied_on` — the day the element was given,
     * which is the only date that says anything about the class. The engine is
     * untouched and still knows nothing about dates.
     *
     * @return EloquentCollection<int, Instrument>
     */
    public function instrumentsInScope(
        SchoolClass $class,
        AcademicPeriod $period,
        ClassificationScope $scope,
        ?AssessmentProfileVersion $versionOverride = null,
        ?AssessmentCutoff $cutoff = null,
    ): EloquentCollection {
        $version = $versionOverride ?? $class->profileVersion;

        if ($version === null) {
            /** @var EloquentCollection<int, Instrument> */
            return new EloquentCollection;
        }

        $instrumentQuery = $this->eligibility->constrain(
            Instrument::query()
                ->where('class_id', $class->getKey())
                ->whereIn('academic_period_id', $this->periodIdsFor($class, $period, $scope, $version)),
        )->with(['items.domainAllocations']);

        ($cutoff ?? AssessmentCutoff::none())->applyTo($instrumentQuery, 'applied_on');

        return $instrumentQuery->get()->values();
    }

    /**
     * The public counterpart of instrumentsInScope(), without the cutoff or
     * eager loading — the set of instrument ids that contribute to averages
     * for this scope, for callers (publication's under-review guard,
     * readiness) that only need the ids and must agree with the engine on
     * exactly which instruments those are.
     *
     * @return Collection<int, int>
     */
    public function contributingInstrumentIds(SchoolClass $class, AcademicPeriod $period, ClassificationScope $scope): Collection
    {
        $periodIds = $this->periodIdsInScope($class, $period, $scope);

        return $this->eligibility->constrain(
            Instrument::query()
                ->where('class_id', $class->getKey())
                ->whereIn('academic_period_id', $periodIds),
        )->pluck('id');
    }

    /**
     * The ids of the eligible instruments of EVERY period of the class's academic year up to `$period`,
     * inclusive — the same eligibility rule the engine applies (`InstrumentEligibility::constrain`), without
     * the profile's per-period choice of what feeds the accumulated figure.
     *
     * It differs from `contributingInstrumentIds(..., Accumulated)` only when the profile version leaves an
     * earlier period out of the accumulated (`contributes_to_accumulated` false): those instruments are here
     * and not there. For callers that must show the whole year so far (the «Pacote de reunião»), and say
     * which of them the accumulated does not count.
     *
     * @return Collection<int, int>
     */
    public function eligibleInstrumentIdsUpTo(SchoolClass $class, AcademicPeriod $period): Collection
    {
        $periodIds = AcademicPeriod::query()
            ->where('academic_year_id', $class->academic_year_id)
            ->where('sequence', '<=', $period->sequence)
            ->pluck('id');

        return $this->eligibility->constrain(
            Instrument::query()
                ->where('class_id', $class->getKey())
                ->whereIn('academic_period_id', $periodIds),
        )->pluck('id');
    }

    /**
     * The periods a scope draws from — the public counterpart of the internal
     * selection, so other services (publication's under-review guard) resolve the
     * same set without re-deriving the rule.
     *
     * @return list<int>
     */
    public function periodIdsInScope(SchoolClass $class, AcademicPeriod $period, ClassificationScope $scope): array
    {
        $version = $class->profileVersion;

        if ($version === null) {
            return [$period->id];
        }

        return $this->periodIdsFor($class, $period, $scope, $version);
    }

    /**
     * Which periods feed the calculation. `period` scope → just this one.
     * `accumulated` scope → every period of the year up to and including this one
     * that the profile version marks as contributing (default true when the
     * version has no per-period config). Only `all_valid_year_elements` is
     * implemented; other accumulated modes reuse the same union for now.
     *
     * @param  AssessmentProfileVersion  $version
     * @return list<int>
     */
    protected function periodIdsFor(SchoolClass $class, AcademicPeriod $period, ClassificationScope $scope, $version): array
    {
        if ($scope === ClassificationScope::Period) {
            return [$period->id];
        }

        /** @var Collection<int, bool> $contributesByPeriod */
        $contributesByPeriod = $version->periods()->pluck('contributes_to_accumulated', 'academic_period_id');

        $periodIds = [];
        foreach (
            AcademicPeriod::query()
                ->where('academic_year_id', $class->academic_year_id)
                ->where('sequence', '<=', $period->sequence)
                ->orderBy('sequence')
                ->get() as $candidate
        ) {
            if ($contributesByPeriod->get($candidate->id, true)) {
                $periodIds[] = (int) $candidate->id;
            }
        }

        return $periodIds;
    }

    /**
     * @param  Collection<int, Instrument>  $instruments
     * @param  Collection<string, StudentItemScore>  $scores
     * @param  Collection<int, Collection<int, SubjectParticipation>>  $windows  o resultado de `ClassCohort::windowsFor()`
     * @return list<ScoreInput>
     */
    protected function scoreInputsFor(Enrollment $enrollment, $instruments, $scores, Collection $windows): array
    {
        $inputs = [];
        $nonAttendanceWindows = self::plainNonAttendanceWindows($windows, (int) $enrollment->getKey());

        foreach ($instruments as $instrument) {
            // Derived late-entry rule (§11.4): an instrument applied before the
            // student enrolled, or after they left, does not apply to them. The
            // engine never sees dates — this is where the derivation happens.
            //
            // PLUS ONE MORE CLAUSE (product owner decision, the two-question
            // rule): an element is question (A), decided by ITS OWN date. An
            // instrument applied while the student was still attending THIS
            // SUBJECT remains theirs even if a non-attendance window opened
            // later; one applied after that window opened is not theirs, even
            // while the enrolment itself stays open.
            //
            // The rule itself lives in `ElementEligibility::appliesTo()`, a pure
            // function; this adapter only hands it the dates.
            $applicable = ElementEligibility::appliesTo(
                $enrollment->enrolled_on,
                $enrollment->left_on,
                $nonAttendanceWindows,
                $instrument->applied_on,
            );

            foreach ($instrument->items as $item) {
                $score = $scores->get($enrollment->id.':'.$item->id);

                $allocations = [];
                foreach ($item->domainAllocations as $allocation) {
                    $allocations[] = [
                        'domain_id' => (int) $allocation->domain_id,
                        'allocation_percent' => (string) $allocation->allocation_percent,
                    ];
                }

                $inputs[] = new ScoreInput(
                    instrumentId: $instrument->id,
                    itemCode: $item->code,
                    // Questão sem cotação e sem pontos: pesa 0 em 0 (como em InstrumentPointsSummary).
                    // Com pontos já lançados não se inventa um denominador: fica vazio e o motor recusa.
                    pointsPossible: (string) ($item->points_possible ?? ((float) $score?->points_earned === 0.0 ? '0' : '')),
                    // No row means the cell was never marked — that is `pending`
                    // (§4.4), which the engine excludes without penalty.
                    state: $score !== null ? $score->result_state : ResultState::Pending,
                    pointsEarned: $score !== null ? $score->points_earned : null,
                    isBonus: $item->is_bonus,
                    eligible: $applicable,
                    allocations: $allocations,
                );
            }
        }

        return $inputs;
    }

    /**
     * The non-attendance windows of ONE enrollment, taken from the result of
     * `ClassCohort::windowsFor()` and turned into the plain dates
     * `ElementEligibility` reads. Same order; no window = an empty list.
     *
     * @param  Collection<int, Collection<int, SubjectParticipation>>  $windows
     * @return list<array{from: string, until: ?string}>
     */
    public static function plainNonAttendanceWindows(Collection $windows, int $enrollmentId): array
    {
        $plain = [];

        foreach ($windows->get($enrollmentId) ?? [] as $window) {
            $plain[] = [
                'from' => $window->effective_from->toDateString(),
                'until' => $window->effective_until?->toDateString(),
            ];
        }

        return $plain;
    }
}
