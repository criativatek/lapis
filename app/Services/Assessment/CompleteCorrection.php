<?php

namespace App\Services\Assessment;

use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\ResultState;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Support\Assessment\CorrectionWorkflowException;
use Illuminate\Support\Facades\DB;

/**
 * The teacher declaring that an instrument's correction is over — and undoing
 * that declaration.
 *
 * Saving and completing are different acts (§3.3): marking cells persists work,
 * completing states that the work is finished. Nothing here recalculates
 * anything — no score, allocation, total or qualitative rating is touched. It is
 * a workflow transition and nothing else, which is why an instrument's results
 * are byte-for-byte identical either side of it.
 *
 * Whether the correction MAY be closed is not decided here: InstrumentCompleteness
 * owns that rule, and the Avaliações page reads the same answer.
 */
class CompleteCorrection
{
    /** How many empty bonus cells the last assisted completion recorded as «no bonus», for the audit line. */
    public int $bonusCellsRecorded = 0;

    /**
     * How many «sem bónus atribuído» cells the last reopen left as they were
     * because the student no longer accepts marks on this element (T5) — for
     * the message and the audit line.
     */
    public int $bonusCellsKeptForFormerStudents = 0;

    public function __construct(
        protected InstrumentCompleteness $completeness,
        protected RecordScores $recordScores,
    ) {}

    /**
     * Three states (decision of 23/12/2026): mandatory questions pending →
     * refused; only empty bonus cells → refused UNLESS the teacher confirmed
     * «concluir sem atribuir bónus» for exactly the cells they were shown
     * (`$bonusFingerprint`); everything decided → completed as before.
     *
     * The state is recomputed here, under a lock on the instrument, never taken
     * from the screen: another tab may have emptied a mandatory cell since.
     */
    public function complete(Instrument $instrument, User $teacher, bool $confirmEmptyBonus = false, ?string $bonusFingerprint = null): Instrument
    {
        $this->bonusCellsRecorded = 0;

        if ($instrument->status === InstrumentStatus::Cancelled) {
            throw CorrectionWorkflowException::cannotCompleteCancelled();
        }

        if ($instrument->status === InstrumentStatus::Completed) {
            throw CorrectionWorkflowException::alreadyCompleted();
        }

        if ($instrument->status !== InstrumentStatus::InCorrection) {
            throw CorrectionWorkflowException::notInCorrection($instrument->status->label());
        }

        return DB::transaction(function () use ($instrument, $teacher, $confirmEmptyBonus, $bonusFingerprint): Instrument {
            // Serialises two «Concluir» on the same instrument (double click, two tabs).
            $locked = Instrument::query()->whereKey($instrument->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== InstrumentStatus::InCorrection) {
                throw $locked->status === InstrumentStatus::Completed
                    ? CorrectionWorkflowException::alreadyCompleted()
                    : CorrectionWorkflowException::notInCorrection($locked->status->label());
            }

            $completion = $this->completeness->completion($instrument);

            if ($completion['state'] === InstrumentCompleteness::COMPLETION_BLOCKED) {
                throw CorrectionWorkflowException::mandatoryPending(
                    max(1, $completion['mandatory_pending_students']),
                    $completion['under_review_students'],
                );
            }

            if ($completion['state'] === InstrumentCompleteness::COMPLETION_BONUS_ONLY) {
                if (! $confirmEmptyBonus) {
                    throw CorrectionWorkflowException::onlyBonusPending($completion['bonus_pending_students']);
                }

                if ($bonusFingerprint === null || ! hash_equals($completion['bonus_fingerprint'] ?? '', $bonusFingerprint)) {
                    throw CorrectionWorkflowException::bonusChangedSinceConfirmation();
                }

                $this->recordNoBonus($instrument, $completion['empty_bonus_cells'], $teacher);
            }

            $instrument->update([
                'status' => InstrumentStatus::Completed,
                'completed_at' => now(),
                'completed_by' => $teacher->getKey(),
            ]);

            return $instrument;
        });
    }

    /**
     * Back to being editable. The columns are cleared rather than kept as
     * history: they describe the completion currently in force, and a later
     * completion overwrites them with its own date and author.
     */
    public function reopen(Instrument $instrument, User $teacher): Instrument
    {
        if ($instrument->status === InstrumentStatus::Cancelled) {
            throw CorrectionWorkflowException::cannotReopenCancelled();
        }

        // Published is deliberately out of scope: results may already be out
        // there, and un-publishing is a decision this action must not take.
        if ($instrument->status !== InstrumentStatus::Completed) {
            throw CorrectionWorkflowException::notCompleted($instrument->status->label());
        }

        $this->bonusCellsKeptForFormerStudents = 0;

        return DB::transaction(function () use ($instrument, $teacher): Instrument {
            $instrument->update([
                'status' => InstrumentStatus::InCorrection,
                'completed_at' => null,
                'completed_by' => null,
            ]);

            $this->undoNoBonus($instrument, $teacher);

            return $instrument;
        });
    }

    /**
     * «Sem bónus atribuído», written as what it is: a 0 the teacher decided,
     * through the same RecordScores every other mark goes through (lock
     * versions, audit, former-student guard), and marked so it can be told apart
     * from a 0 typed by hand and undone on reopen.
     *
     * @param  list<array{enrollment_id: int, instrument_item_id: int}>  $cells
     */
    protected function recordNoBonus(Instrument $instrument, array $cells, User $teacher): void
    {
        $existing = StudentItemScore::query()
            ->where('instrument_id', $instrument->getKey())
            ->get(['enrollment_id', 'instrument_item_id', 'lock_version'])
            ->keyBy(fn (StudentItemScore $score): string => $score->enrollment_id.':'.$score->instrument_item_id);

        $payload = array_map(function (array $cell) use ($existing): array {
            $score = $existing->get($cell['enrollment_id'].':'.$cell['instrument_item_id']);

            return [
                'enrollment_id' => $cell['enrollment_id'],
                'instrument_item_id' => $cell['instrument_item_id'],
                'result_state' => ResultState::Assessed->value,
                'points_earned' => 0.0,
                'state_reason' => InstrumentCompleteness::BONUS_NOT_AWARDED,
                // No row yet (an empty cell is normally absent): lock version 0.
                'lock_version' => $score instanceof StudentItemScore ? (int) $score->lock_version : 0,
            ];
        }, $cells);

        $result = $this->recordScores->save($instrument, $payload, $teacher);

        // A cell changed between the recount and the write (lock version moved):
        // nothing is half-done — the whole completion is refused and rolls back.
        if ($result->stale !== []) {
            throw CorrectionWorkflowException::bonusChangedSinceConfirmation();
        }

        $this->bonusCellsRecorded = count($payload);
    }

    /**
     * Reopening gives the decision back: only the cells still carrying the
     * marker, still «avaliado» and still 0 return to «por avaliar». A cell the
     * teacher has since edited lost the marker and stays as they left it.
     *
     * T5 — a student who has since left the class without an exit date (or
     * whose exit date does not prove the element predates it) no longer accepts
     * marks on this element, and RecordScores refuses ANY write for them —
     * reopening used to fail whole with a 500. Their cell is left exactly as it
     * is, «sem bónus atribuído» (a 0 in a bonus question, which adds nothing):
     * it preserves the record, writes nothing the former-student guard forbids,
     * and the reopening goes ahead for the rest of the class. The count is
     * reported so the teacher is told, never silently.
     */
    protected function undoNoBonus(Instrument $instrument, User $teacher): void
    {
        $marked = StudentItemScore::query()
            ->where('instrument_id', $instrument->getKey())
            ->where('state_reason', InstrumentCompleteness::BONUS_NOT_AWARDED)
            ->where('result_state', ResultState::Assessed->value)
            ->where('points_earned', 0)
            ->get(['enrollment_id', 'instrument_item_id', 'lock_version']);

        $refusing = Enrollment::refusingScoresAppliedOn(
            $marked->pluck('enrollment_id')->map(intval(...))->all(),
            $instrument->applied_on,
        )->map(fn (Enrollment $enrollment): int => (int) $enrollment->getKey())->all();

        if ($refusing !== []) {
            $isRefusing = fn (StudentItemScore $score): bool => in_array((int) $score->enrollment_id, $refusing, true);
            $this->bonusCellsKeptForFormerStudents = $marked->filter($isRefusing)->count();
            $marked = $marked->reject($isRefusing)->values();
        }

        if ($marked->isEmpty()) {
            return;
        }

        $this->recordScores->save($instrument, array_values($marked->map(fn (StudentItemScore $score): array => [
            'enrollment_id' => (int) $score->enrollment_id,
            'instrument_item_id' => (int) $score->instrument_item_id,
            'result_state' => ResultState::Pending->value,
            'lock_version' => (int) $score->lock_version,
        ])->all()), $teacher);
    }
}
