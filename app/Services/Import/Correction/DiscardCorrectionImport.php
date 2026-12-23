<?php

namespace App\Services\Import\Correction;

use App\Models\CorrectionImport;
use App\Models\CorrectionImportStatus;
use App\Support\Import\CorrectionImportTempStorage;
use Illuminate\Support\Facades\DB;

/**
 * Ends an import nobody is going to confirm: the teacher's cancel, or the
 * prune of one nobody came back for.
 *
 * One door for both, so the two can never disagree about what is left
 * (lapis-31, S6):
 *  - the parsed grid keeps only the description of the test
 *    (CanonicalCorrectionGridSnapshot::discarded);
 *  - the source's own metadata and the original file name go — a file called
 *    «Teste 8.º F - Ana Silva.xlsx» names a student;
 *  - the mapping forgets who each row was and the conflict choices, keeping
 *    only the mode the teacher was working in;
 *  - the uploaded file is deleted, and the pointer to it cleared only once
 *    that is proven.
 *
 * Re-read under a lock, inside a transaction: a cancel or a prune racing a
 * confirmation must lose to it, never overwrite an import that was written
 * (the same shape ImportCorrectionGrid::confirm uses).
 *
 * Only from now on. An import that ended before this existed is history; the
 * prune only retries the file of a row this class discarded (`discarded` in
 * its snapshot), never one it did not.
 */
class DiscardCorrectionImport
{
    public function __construct(protected CorrectionImportTempStorage $storage) {}

    /**
     * `$onlyOnceTheFileIsGone`: the prune's rule — an abandoned import is not
     * recorded as cleaned up while its file is still on disk; the row stays
     * open, untouched, and the next run retries it. The teacher's own cancel
     * does not wait: what was read about the students goes at once, and the
     * file follows on the next prune.
     *
     * @return DiscardOutcome|null null when the import was no longer open (a
     *                             confirmation won the race) — nothing changed
     */
    public function discard(CorrectionImport $import, ?string $failureReason = null, bool $onlyOnceTheFileIsGone = false): ?DiscardOutcome
    {
        return DB::transaction(function () use ($import, $failureReason, $onlyOnceTheFileIsGone): ?DiscardOutcome {
            $locked = CorrectionImport::query()
                ->withoutGlobalScope('organization')
                ->whereKey($import->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null || ! $locked->status->isOpen()) {
                return null;
            }

            $fileRemoved = $this->storage->delete($locked->stored_path)->pointerMayBeCleared();

            if (! $fileRemoved && $onlyOnceTheFileIsGone) {
                return new DiscardOutcome(fileRemoved: false, discarded: false);
            }

            $locked->forceFill([
                'status' => CorrectionImportStatus::Cancelled,
                'canonical_snapshot' => CanonicalCorrectionGridSnapshot::discarded($locked->canonical_snapshot)
                    // A row with nothing parsed still says it was discarded, so
                    // the prune can tell it from history.
                    ?? ['discarded' => true, 'students_minimised' => true],
                'source_metadata' => null,
                'original_filename' => null,
                'mapping_snapshot' => self::forgetWho($locked->mapping_snapshot),
                ...($fileRemoved ? ['stored_path' => null] : []),
                ...($failureReason === null ? [] : ['failure_reason' => $failureReason]),
            ])->save();

            return new DiscardOutcome(fileRemoved: $fileRemoved);
        });
    }

    /**
     * A row this class discarded whose file could not be deleted then. Only the
     * file is retried; nothing else about the row changes.
     */
    public function retryFile(CorrectionImport $import): bool
    {
        if (! $this->storage->delete($import->stored_path)->pointerMayBeCleared()) {
            return false;
        }

        $import->forceFill(['stored_path' => null])->save();

        return true;
    }

    /**
     * @param  array<string, mixed>|null  $mapping
     * @return array<string, mixed>|null
     */
    private static function forgetWho(?array $mapping): ?array
    {
        if ($mapping === null) {
            return null;
        }

        return [...$mapping, 'students' => [], 'conflicts' => []];
    }
}
