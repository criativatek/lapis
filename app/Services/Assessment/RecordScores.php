<?php

namespace App\Services\Assessment;

use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\ResultState;
use App\Models\ScoreRefusal;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Assessment\CorrectionWorkflowException;
use App\Support\Assessment\EnrollmentNotAcceptingAssessmentsException;
use App\Support\Assessment\ScoreExceedsMaximumException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Saves a batch of grid cells (§12.4).
 *
 * The grid sends only the cells the teacher touched, never the whole sheet — so
 * two teachers marking different columns of the same class do not overwrite each
 * other. A cell cleared back to empty deletes its row rather than storing a zero:
 * the absence of a row IS "por avaliar" (§4.4).
 */
class RecordScores
{
    public function __construct(protected AuditLog $audit) {}

    /**
     * @param  list<array{enrollment_id: int, instrument_item_id: int, result_state: string, lock_version?: int, points_earned?: float|null, scale_level_id?: int|null, state_reason?: string|null}>  $cells
     */
    public function save(Instrument $instrument, array $cells, User $actor): RecordScoresResult
    {
        // Scoring only opens once a grid is prepared, and closes again once
        // its correction is completed — enforced here rather than only in the
        // grid, since hiding the inputs is presentation, not access control.
        // A draft grid in particular has to stay outside this window: it may
        // still hold incomplete structure (null cotações, no domains), which
        // is exactly why it isn't "prepared" yet. Completed keeps its own,
        // more specific message ("reabra a correção") — the closed-and-done
        // case is not the same instruction as "prepare it first".
        if ($instrument->status === InstrumentStatus::Completed) {
            throw CorrectionWorkflowException::correctionIsClosed();
        }

        if (! in_array($instrument->status, [InstrumentStatus::Prepared, InstrumentStatus::InCorrection], true)) {
            throw CorrectionWorkflowException::notReadyForScoring($instrument->status->label());
        }

        // A rejected batch writes nothing at all: these refuse before the
        // first row is touched (and, inside the transaction, roll it back).
        $this->guardAgainstFormerStudents($instrument, $cells);

        return DB::transaction(function () use ($instrument, $cells, $actor): RecordScoresResult {
            // T7: the instrument row is locked — the same lock «Concluir» and a
            // change of cotação (InstrumentBuilder::update) take — and its state
            // and cotações are re-read under it. A batch can no longer land
            // between a correction being closed, or a cotação lowered, and the
            // check that should have refused it. Re-entrant when the caller
            // (CompleteCorrection) already holds the lock in this transaction.
            $locked = Instrument::query()->whereKey($instrument->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === InstrumentStatus::Completed) {
                throw CorrectionWorkflowException::correctionIsClosed();
            }

            if (! in_array($locked->status, [InstrumentStatus::Prepared, InstrumentStatus::InCorrection], true)) {
                throw CorrectionWorkflowException::notReadyForScoring($locked->status->label());
            }

            $this->guardAgainstScoresOutsideTheirRange($locked, $cells);

            $written = 0;
            $created = 0;
            $updated = 0;
            $cleared = 0;
            $changed = 0;
            $versions = [];
            $stale = [];

            foreach ($cells as $cell) {
                $state = ResultState::from($cell['result_state']);
                $score = StudentItemScore::query()
                    ->where('instrument_item_id', $cell['instrument_item_id'])
                    ->where('enrollment_id', $cell['enrollment_id'])
                    ->lockForUpdate()
                    ->first();
                $currentVersion = $score === null ? 0 : $score->lock_version;

                // A caller that never sends a version — every internal writer
                // predating this check: seeders, imports, and any future one
                // that has no browser tab to conflict with — asked for no
                // staleness protection and gets the old unconditional write.
                // Only a request that names a version (the grid's own
                // "Guardar", which always does) can be rejected as stale.
                if (array_key_exists('lock_version', $cell) && $currentVersion !== $cell['lock_version']) {
                    $stale[] = [
                        'enrollment_id' => $cell['enrollment_id'],
                        'instrument_item_id' => $cell['instrument_item_id'],
                        'result_state' => $score?->result_state->value ?? ResultState::Pending->value,
                        'points_earned' => $score?->points_earned === null ? null : (float) $score->points_earned,
                        'state_reason' => $score?->state_reason,
                        'lock_version' => $currentVersion,
                    ];

                    continue;
                }

                // "Pending with no value" is the empty cell — remove the row so the
                // grid returns to genuinely having no data, not a stored blank.
                if ($state === ResultState::Pending) {
                    $deleted = $score?->delete() === true ? 1 : 0;

                    $written += $deleted;
                    $cleared += $deleted;
                    $changed += $deleted;
                    $versions[] = [
                        'enrollment_id' => $cell['enrollment_id'],
                        'instrument_item_id' => $cell['instrument_item_id'],
                        'lock_version' => 0,
                    ];

                    continue;
                }

                // Only an assessed cell may carry a number. The model guard and the
                // database CHECK both refuse otherwise; this keeps the payload honest
                // so a stale client cannot smuggle a value onto an absence.
                $carries = $state->carriesValue();

                $existedBefore = $score !== null;

                $score ??= new StudentItemScore([
                    'instrument_item_id' => $cell['instrument_item_id'],
                    'enrollment_id' => $cell['enrollment_id'],
                ]);
                $score->fill([
                    'instrument_id' => $instrument->id,
                    'result_state' => $state,
                    'points_earned' => $carries ? ($cell['points_earned'] ?? null) : null,
                    'scale_level_id' => $carries ? ($cell['scale_level_id'] ?? null) : null,
                    'state_reason' => $cell['state_reason'] ?? null,
                    'assessed_at' => $carries ? Carbon::now() : null,
                    'assessed_by' => $carries ? $actor->getKey() : null,
                    'lock_version' => $currentVersion + 1,
                ]);

                // Regravar o que já lá estava escreve a linha (a versão sobe)
                // mas não muda nenhuma célula: é isto que as métricas de
                // utilização contam como «elementos afetados».
                if (! $existedBefore || $score->isDirty(['result_state', 'points_earned', 'scale_level_id', 'state_reason'])) {
                    $changed++;
                }

                $score->save();

                $written++;
                $existedBefore ? $updated++ : $created++;
                $versions[] = [
                    'enrollment_id' => $cell['enrollment_id'],
                    'instrument_item_id' => $cell['instrument_item_id'],
                    'lock_version' => $score->lock_version,
                ];
            }

            // Marking anything moves a prepared instrument into correction, so the
            // dashboard's "avaliações por corrigir" reflects reality without the
            // teacher having to set a status by hand.
            if ($written > 0 && $locked->status === InstrumentStatus::Prepared) {
                $instrument->update(['status' => 'in_correction']);
            }

            if ($stale !== []) {
                $this->audit->record(
                    'scores.stale_write_rejected',
                    $instrument,
                    $actor,
                    count($stale).' célula(s) rejeitada(s) por escrita obsoleta.',
                    [
                        'cells' => array_map(fn (array $cell) => [
                            'enrollment_id' => $cell['enrollment_id'],
                            'instrument_item_id' => $cell['instrument_item_id'],
                        ], $stale),
                    ],
                );
            }

            if ($written > 0) {
                $this->audit->record(
                    'scores.recorded',
                    $instrument,
                    $actor,
                    "Notas lançadas em «{$instrument->title}».",
                    [
                        'instrument_id' => $instrument->id,
                        'class_id' => $instrument->class_id,
                        'created' => $created,
                        'updated' => $updated,
                        'cleared' => $cleared,
                    ],
                );
            }

            return new RecordScoresResult($written, $versions, $stale, $changed);
        });
    }

    /**
     * One query for the whole batch. The rule is per enrollment and per instrument
     * (`Enrollment::scoreRefusalFor()`: a former student whose exit date proves the
     * instrument predates it needs no authorization), not per cell:
     * clearing a cell or re-sending an unchanged one is a write too.
     *
     * @param  list<array{enrollment_id: int}>  $cells
     */
    protected function guardAgainstFormerStudents(Instrument $instrument, array $cells): void
    {
        $refusing = Enrollment::refusingScoresAppliedOn(array_column($cells, 'enrollment_id'), $instrument->applied_on);

        if ($refusing->isNotEmpty()) {
            throw EnrollmentNotAcceptingAssessmentsException::forRefusals(
                $refusing->map(fn (Enrollment $enrollment): ScoreRefusal => $enrollment->scoreRefusalFor($instrument->applied_on) ?? ScoreRefusal::NoExitDate)->values()->all(),
            );
        }
    }

    /**
     * A question's own points_possible is a hard ceiling — is_bonus only
     * excuses an item from the denominator (§4.2), it never raises what a
     * single question can itself be worth.
     *
     * And zero is the floor, except on a deduction (a bonus item with cotação
     * 0, InstrumentItem::takesNegativeMarks()), the one item a negative mark
     * exists for. The request only says «numeric» and the database has no
     * CHECK on the sign, so this is the barrier for every path that writes a
     * score through here: the grid, the grid import and the restore with
     * replacement.
     *
     * @param  list<array{enrollment_id: int, instrument_item_id: int, result_state: string, lock_version?: int, points_earned?: float|null, scale_level_id?: int|null, state_reason?: string|null}>  $cells
     */
    protected function guardAgainstScoresOutsideTheirRange(Instrument $instrument, array $cells): void
    {
        $itemsById = $instrument->items()->get(['id', 'code', 'points_possible', 'is_bonus'])->keyBy('id');

        foreach ($cells as $cell) {
            $state = ResultState::from($cell['result_state']);
            $pointsEarned = $cell['points_earned'] ?? null;

            if (! $state->carriesValue() || $pointsEarned === null) {
                continue;
            }

            $item = $itemsById->get($cell['instrument_item_id']);

            if ($item === null) {
                continue;
            }

            if ((float) $pointsEarned > (float) $item->points_possible) {
                throw ScoreExceedsMaximumException::make(
                    $item->code,
                    (string) $pointsEarned,
                    (string) $item->points_possible,
                );
            }

            if ((float) $pointsEarned < 0 && ! $item->takesNegativeMarks()) {
                throw ScoreExceedsMaximumException::belowZero($item->code, (string) $pointsEarned);
            }
        }
    }
}
