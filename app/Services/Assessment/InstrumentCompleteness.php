<?php

namespace App\Services\Assessment;

use App\Domain\Assessment\ElementEligibility;
use App\Domain\Assessment\NotApplicableReason;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\ResultState;
use App\Models\StudentItemScore;
use App\Models\SubjectParticipation;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Answers one question, in one place: "is there any applicable cell still
 * unresolved on this instrument?"
 *
 * The Avaliações page and the "Concluir correção" action must never be able to
 * disagree about that — a teacher shown 6/6 has to be allowed to close the
 * correction, and a teacher shown 4/5 has to be refused. So the rule lives here
 * and both call it, rather than each carrying its own copy that could drift.
 *
 * Two things this rule already gets right, and which are the reason not to
 * write a second one:
 *
 *  - APPLICABLE, not "every student in the class". A student who joined after
 *    applied_on, who left before it, or who was not attending the subject on
 *    that date, was never meant to have a result here and must not block the
 *    correction (§11.4, A3). See covers().
 *  - RESOLVED, not "has a mark". An absence, a dispensation, a not-applicable
 *    or an annulled cell are decisions the teacher already took — they resolve
 *    the cell without carrying a value. Only `pending` (nobody decided) and
 *    `under_review` (contested) leave it open. An empty cell is never a zero.
 */
class InstrumentCompleteness
{
    /**
     * The cell states that count as "the teacher has dealt with this".
     *
     * @var list<ResultState>
     */
    public const RESOLVED_STATES = [
        ResultState::Assessed,
        ResultState::Absent,
        ResultState::AbsentJustified,
        ResultState::Exempt,
        ResultState::NotApplicable,
        ResultState::Annulled,
    ];

    /**
     * @return array{applicable: int<0, max>, completed: int<0, max>, under_review: int<0, max>, complete: bool}
     */
    public function for(Instrument $instrument): array
    {
        return $this->forMany(new EloquentCollection([$instrument]))
            ->get($instrument->id, ['applicable' => 0, 'completed' => 0, 'under_review' => 0, 'complete' => false]);
    }

    /**
     * How many applicable students are still missing a decision — what the
     * refusal message counts.
     */
    public function pendingCount(Instrument $instrument): int
    {
        $progress = $this->for($instrument);

        return max(0, $progress['applicable'] - $progress['completed']);
    }

    /**
     * WHICH applicable students are still missing a decision.
     *
     * The count alone told a teacher that one of thirty rows was unresolved and
     * left them to find it. Naming them is the difference between a refusal
     * they can act on and one they have to investigate — and it costs one query
     * on a page that is already showing every one of those students.
     *
     * Same rule as the count, deliberately: both walk `unresolvedItems()`, so a
     * student who appears in this list is exactly a student the count includes.
     *
     * @return list<int> enrollment ids, in class-number order
     */
    public function pendingEnrollmentIds(Instrument $instrument): array
    {
        $instrument->loadMissing('items:id,instrument_id,is_bonus');

        $itemIds = $instrument->items->pluck('id');

        if ($itemIds->isEmpty()) {
            return [];
        }

        $scores = StudentItemScore::query()
            ->where('instrument_id', $instrument->getKey())
            ->get(['instrument_item_id', 'enrollment_id', 'result_state'])
            ->keyBy(fn (StudentItemScore $score): string => $score->enrollment_id.':'.$score->instrument_item_id);

        $enrollments = Enrollment::query()
            ->where('class_id', $instrument->class_id)
            ->inClassOrder()
            ->get(['id', 'class_id', 'class_number', 'enrolled_on', 'left_on', 'status', 'late_assessment_authorized_at']);

        $pending = [];
        $windows = ClassCohort::windowsFor($enrollments->map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey()));
        $bonusIds = $instrument->items->where('is_bonus', true)->pluck('id');

        foreach ($enrollments as $enrollment) {
            if (! $this->owesDecision($enrollment, $instrument, $windows)) {
                continue;
            }

            if ($this->unresolvedItems($enrollment, $itemIds, $bonusIds, $scores) > 0) {
                $pending[] = (int) $enrollment->getKey();
            }
        }

        return $pending;
    }

    /**
     * How many of this student's cells nobody has decided about yet.
     *
     * A missing row IS «por avaliar» — the grid stores no blank, so absence and
     * `pending` are the same fact and are treated as one here.
     *
     * Numa ausência integral o bónus não se aplica (decisão B2), nem a quem não tem nenhuma questão
     * normal que possa ter pontos (DEC-G.4, bonusDoesNotApply): uma célula de bónus em branco não fica
     * por decidir. «Em revisão» continua em aberto.
     *
     * @param  Collection<int, int|string>  $itemIds
     * @param  Collection<int, int|string>  $bonusIds
     * @param  Collection<string, StudentItemScore>  $scores
     */
    protected function unresolvedItems(Enrollment $enrollment, Collection $itemIds, Collection $bonusIds, Collection $scores): int
    {
        $stateOf = fn (int|string $itemId): ResultState => $scores->get($enrollment->getKey().':'.$itemId)->result_state ?? ResultState::Pending;
        $absent = self::bonusDoesNotApply(array_values($itemIds->diff($bonusIds)->map($stateOf)->all()));
        $unresolved = 0;

        foreach ($itemIds as $itemId) {
            $state = $stateOf($itemId);

            if (in_array($state, self::RESOLVED_STATES, true) || ($absent && $state === ResultState::Pending && $bonusIds->contains($itemId))) {
                continue;
            }

            $unresolved++;
        }

        return $unresolved;
    }

    /**
     * Ausência integral: há pelo menos uma falta entre as questões normais e nenhuma está
     * classificada, por avaliar ou em revisão (dispensa, anulação e «não aplicável» não são
     * aplicáveis). É o mesmo critério com que o motor deixa um bónus sem efeito por falta.
     *
     * @param  list<ResultState>  $normalStates  o estado de cada questão sem bónus
     */
    public static function isFullAbsence(array $normalStates): bool
    {
        $absent = false;

        foreach ($normalStates as $state) {
            if (in_array($state, [ResultState::Assessed, ResultState::Pending, ResultState::UnderReview], true)) {
                return false;
            }

            $absent = $absent || $state === ResultState::Absent || $state === ResultState::AbsentJustified;
        }

        return $absent;
    }

    /**
     * O BÓNUS NÃO SE APLICA a este aluno neste elemento: nenhuma questão normal está classificada, por
     * avaliar ou em revisão — faltou a todas (B2), ou foram todas dispensadas, anuladas ou não
     * aplicáveis (DEC-RESP-20261224-G.4: «um aluno não abrangido por um elemento de avaliação não
     * deverá apresentar uma classificação decorrente desse elemento»).
     *
     * Não muda o motor: aí o bónus já fica sem efeito (`absent` ou `no_normal_points`). Diz só que a
     * célula de bónus em branco não está por decidir — nem bloqueia a conclusão, nem se pede.
     *
     * @param  list<ResultState>  $normalStates  o estado de cada questão sem bónus
     */
    public static function bonusDoesNotApply(array $normalStates): bool
    {
        foreach ($normalStates as $state) {
            if (in_array($state, [ResultState::Assessed, ResultState::Pending, ResultState::UnderReview], true)) {
                return false;
            }
        }

        return $normalStates !== [];
    }

    /**
     * Batched on purpose: the Avaliações page asks about every instrument of a
     * class at once, and doing that one query at a time would be an N+1.
     *
     * @param  EloquentCollection<int, Instrument>  $instruments
     * @return Collection<int, array{applicable: int<0, max>, completed: int<0, max>, under_review: int<0, max>, complete: bool}>
     */
    public function forMany(EloquentCollection $instruments): Collection
    {
        if ($instruments->isEmpty()) {
            return collect();
        }

        $instruments->loadMissing('items:id,instrument_id,is_bonus');

        $enrollmentsByClass = Enrollment::query()
            ->whereIn('class_id', $instruments->pluck('class_id')->unique())
            // Na mesma consulta, se a inscrição tem alguma janela de não frequência: só então se
            // vão ler (o Painel tem um orçamento de consultas, e a maioria das turmas não tem nenhuma).
            ->select(['id', 'class_id', 'enrolled_on', 'left_on', 'status', 'late_assessment_authorized_at'])
            ->withExists('subjectParticipations')
            ->get()
            ->groupBy('class_id');

        $windows = ClassCohort::windowsFor($enrollmentsByClass->flatten(1)
            ->filter(fn (Enrollment $enrollment): bool => (bool) $enrollment->getAttribute('subject_participations_exists'))
            ->map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey()));

        $scoresByInstrument = StudentItemScore::query()
            ->whereIn('instrument_id', $instruments->pluck('id'))
            ->get(['instrument_id', 'instrument_item_id', 'enrollment_id', 'result_state'])
            ->groupBy('instrument_id');

        return $instruments->mapWithKeys(function (Instrument $instrument) use ($enrollmentsByClass, $scoresByInstrument, $windows) {
            $applicableEnrollments = $enrollmentsByClass->get($instrument->class_id, collect())
                ->filter(fn (Enrollment $enrollment) => $this->owesDecision($enrollment, $instrument, $windows));

            $itemIds = $instrument->items->pluck('id');
            $bonusIds = $instrument->items->where('is_bonus', true)->pluck('id');
            $applicable = $applicableEnrollments->count();

            // No questions, or nobody it applies to: there is nothing to
            // complete, and "complete" is false rather than vacuously true.
            if ($itemIds->isEmpty() || $applicable === 0) {
                return [$instrument->id => ['applicable' => $applicable, 'completed' => 0, 'under_review' => 0, 'complete' => false]];
            }

            $scores = $scoresByInstrument->get($instrument->id, collect())
                ->keyBy(fn (StudentItemScore $score) => $score->enrollment_id.':'.$score->instrument_item_id);

            $completed = 0;
            $underReview = 0;

            foreach ($applicableEnrollments as $enrollment) {
                $hasUnderReview = false;

                foreach ($itemIds as $itemId) {
                    if ($scores->get($enrollment->id.':'.$itemId)?->result_state === ResultState::UnderReview) {
                        $hasUnderReview = true;

                        break;
                    }
                }

                if ($hasUnderReview) {
                    $underReview++;
                } elseif ($this->unresolvedItems($enrollment, $itemIds, $bonusIds, $scores) === 0) {
                    // Same predicate the naming path uses, so the count and the
                    // list of names can never disagree about one student.
                    $completed++;
                }
            }

            return [$instrument->id => [
                'applicable' => $applicable,
                'completed' => $completed,
                'under_review' => $underReview,
                'complete' => $completed === $applicable,
            ]];
        });
    }

    /** Machine marker on a bonus cell zeroed by the assisted completion — never typed by a teacher. */
    public const BONUS_NOT_AWARDED = 'lapis:bonus_not_awarded';

    public const COMPLETION_BLOCKED = 'blocked';

    public const COMPLETION_BONUS_ONLY = 'bonus_only';

    public const COMPLETION_READY = 'ready';

    /**
     * The three states of the correction, as the product owner decided them
     * (23/12/2026): mandatory questions still to decide; only bonus cells left;
     * everything decided.
     *
     * A bonus cell nobody filled is not a mandatory decision the teacher forgot:
     * «no bonus» is the natural answer, but it is still the TEACHER'S answer, so
     * the conclusion asks for it explicitly (assisted completion) instead of the
     * correction being blocked — or the cell being silently read as zero.
     *
     * Per student and per cell, over the students a decision is owed for (the
     * same `owesDecision` as everywhere here, non-attendance windows included).
     * «Under review» anywhere blocks, as it always did. A student absent from
     * every applicable mandatory question owes no bonus decision (B2). `bonus_fingerprint` identifies the exact set of empty
     * bonus cells, so a confirmation given on an outdated screen is refused
     * rather than applied to cells the teacher never saw.
     *
     * @return array{state: string, mandatory_pending_students: int, under_review_students: int, bonus_pending_students: int, bonus_pending_cells: int, bonus_pending: list<array{item_ulid: string, code: string, label: string|null, students: int, cells: int}>, bonus_fingerprint: string|null, empty_bonus_cells: list<array{enrollment_id: int, instrument_item_id: int}>, blocking_enrollment_ids: list<int>}
     */
    public function completion(Instrument $instrument): array
    {
        $items = $instrument->items()->get(['id', 'ulid', 'code', 'label', 'is_bonus', 'sequence'])->sortBy('sequence')->values();
        $mandatory = $items->where('is_bonus', false)->pluck('id');
        $bonusItems = $items->where('is_bonus', true);

        $scores = StudentItemScore::query()
            ->where('instrument_id', $instrument->getKey())
            ->get(['instrument_item_id', 'enrollment_id', 'result_state'])
            ->keyBy(fn (StudentItemScore $score): string => $score->enrollment_id.':'.$score->instrument_item_id);

        $enrollments = Enrollment::query()
            ->where('class_id', $instrument->class_id)
            ->inClassOrder()
            ->get(['id', 'class_id', 'class_number', 'enrolled_on', 'left_on', 'status', 'late_assessment_authorized_at']);

        $windows = ClassCohort::windowsFor($enrollments->map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey()));
        $enrollments = $enrollments->filter(fn (Enrollment $enrollment): bool => $this->owesDecision($enrollment, $instrument, $windows));
        $bonusIds = $bonusItems->pluck('id');

        $mandatoryPending = 0;
        $underReview = 0;
        $blockingIds = [];
        $bonusStudents = 0;
        $emptyCells = [];
        $perItem = [];

        foreach ($enrollments as $enrollment) {
            $states = $items->mapWithKeys(fn ($item): array => [$item->id => $scores->get($enrollment->id.':'.$item->id)?->result_state]);

            if ($states->contains(fn ($state): bool => $state === ResultState::UnderReview)) {
                $underReview++;
                $blockingIds[] = (int) $enrollment->getKey();

                continue;
            }

            if ($this->unresolvedItems($enrollment, $mandatory, $bonusIds, $scores) > 0) {
                $mandatoryPending++;
                $blockingIds[] = (int) $enrollment->getKey();

                continue;
            }

            // Ausência integral (decisão B2) ou nenhuma questão normal com pontos possíveis (DEC-G.4): o
            // bónus não se aplica. A célula em branco fica de fora — não bloqueia, não se pede
            // confirmação e nunca recebe um 0 «classificado».
            if (self::bonusDoesNotApply(array_values($mandatory->map(fn ($itemId): ResultState => $states[$itemId] ?? ResultState::Pending)->all()))) {
                continue;
            }

            $missingBonus = false;

            foreach ($bonusItems as $item) {
                if (! in_array($states[$item->id], self::RESOLVED_STATES, true)) {
                    $missingBonus = true;
                    $emptyCells[] = ['enrollment_id' => (int) $enrollment->getKey(), 'instrument_item_id' => (int) $item->id];
                    $perItem[$item->id] = ($perItem[$item->id] ?? 0) + 1;
                }
            }

            if ($missingBonus) {
                $bonusStudents++;
            }
        }

        $state = match (true) {
            $items->isEmpty() || $enrollments->isEmpty() || $mandatoryPending > 0 || $underReview > 0 => self::COMPLETION_BLOCKED,
            $emptyCells !== [] => self::COMPLETION_BONUS_ONLY,
            default => self::COMPLETION_READY,
        };

        $keys = array_map(fn (array $cell): string => $cell['enrollment_id'].':'.$cell['instrument_item_id'], $emptyCells);
        sort($keys);

        return [
            'state' => $state,
            'mandatory_pending_students' => $mandatoryPending,
            'under_review_students' => $underReview,
            'bonus_pending_students' => $bonusStudents,
            'bonus_pending_cells' => count($emptyCells),
            'bonus_pending' => array_values($bonusItems
                ->filter(fn ($item): bool => isset($perItem[$item->id]))
                ->map(fn ($item): array => [
                    'item_ulid' => (string) $item->ulid,
                    'code' => (string) $item->code,
                    'label' => $item->label === null ? null : (string) $item->label,
                    'students' => $perItem[$item->id],
                    'cells' => $perItem[$item->id],
                ])->all()),
            'bonus_fingerprint' => $emptyCells === [] ? null : hash('sha256', implode(',', $keys)),
            'empty_bonus_cells' => $emptyCells,
            'blocking_enrollment_ids' => $blockingIds,
        ];
    }

    /**
     * Whether a decision is OWED for this student before the correction can be
     * concluded: the instrument applies to them AND the teacher may mark them.
     *
     * A former student whose row is locked for this instrument (E09: no exit
     * date, no authorization) cannot be what blocks the conclusion — the grid
     * and RecordScores both refuse to write them. Only the conclusion is
     * concerned: the results and classification engines count whoever they
     * counted before.
     *
     * @param  Collection<int, Collection<int, SubjectParticipation>>  $windows  o resultado de `ClassCohort::windowsFor()`
     */
    protected function owesDecision(Enrollment $enrollment, Instrument $instrument, Collection $windows): bool
    {
        return self::covers($enrollment, $instrument, $windows)
            && $enrollment->acceptsScoresFor($instrument);
    }

    /**
     * «Este elemento é deste aluno?» — a regra do motor (ElementEligibility: datas da inscrição e
     * janelas de não frequência), a mesma que o progresso, «Avaliações» e a grelha usam.
     *
     * @param  Collection<int, Collection<int, SubjectParticipation>>  $windows  o resultado de `ClassCohort::windowsFor()`
     */
    public static function covers(Enrollment $enrollment, Instrument $instrument, Collection $windows): bool
    {
        return ElementEligibility::appliesTo(
            $enrollment->enrolled_on,
            $enrollment->left_on,
            ClassResultsCalculator::plainNonAttendanceWindows($windows, (int) $enrollment->getKey()),
            $instrument->applied_on,
        );
    }

    /**
     * PORQUE é que o elemento não é deste aluno (entrou depois, já tinha saído, não frequentava), ou
     * null quando é — a mesma resposta que covers(), com o motivo (NotApplicableReason).
     *
     * @param  Collection<int, Collection<int, SubjectParticipation>>  $windows  o resultado de `ClassCohort::windowsFor()`
     */
    public static function notApplicableReason(Enrollment $enrollment, Instrument $instrument, Collection $windows): ?NotApplicableReason
    {
        return NotApplicableReason::forDates(
            $enrollment->enrolled_on,
            $enrollment->left_on,
            ClassResultsCalculator::plainNonAttendanceWindows($windows, (int) $enrollment->getKey()),
            $instrument->applied_on,
        );
    }

    /**
     * SÓ a inscrição: inscrito até ao dia em que o elemento foi aplicado e sem ter saído antes. Não
     * vê a frequência da disciplina — para «este elemento é deste aluno?» usa-se covers(). Existe
     * para quem tem de distinguir «fora do período de inscrição» de «não frequentava».
     */
    public static function isWithinEnrolment(Enrollment $enrollment, CarbonInterface $appliedOn): bool
    {
        return ElementEligibility::appliesTo($enrollment->enrolled_on, $enrollment->left_on, [], $appliedOn);
    }
}
