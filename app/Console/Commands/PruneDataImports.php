<?php

namespace App\Console\Commands;

use App\Casts\ProtectedImportSnapshot;
use App\Console\Commands\Concerns\PrunesPrivateStorage;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Support\Import\DataImportTempStorage;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes backup uploads that nobody came back to confirm.
 *
 * A teacher uploads a backup, sees the preview, and closes the tab — or
 * simply never confirms within the retention window. Nothing in the wizard
 * runs on the way out, so without this the file would sit on the private
 * disk indefinitely. Same reasoning and shape as
 * PruneCorrectionImportTempStorage: `withoutGlobalScope('organization')`
 * because this runs from the scheduler, where no tenant is ever resolved
 * (§16 of the lifecycle brief already documents why that matters here).
 *
 * FOUR passes, and the last two are nets under the first two:
 *
 *   1. an import still open past its `expires_at` — cancelled, file removed;
 *   2. an import already in a terminal state that is STILL holding a file
 *      past that window. `Imported` and `Cancelled` get here only when the
 *      wizard's own delete failed; `Failed` used to get here always, because
 *      DataImportController::confirm() marked the row and walked away from
 *      the upload. Terminal history is not rewritten — only the file goes;
 *   3. a row still holding its parsed backup (`canonical_snapshot`) when it
 *      no longer may: any terminal row, of any age — and the rows written
 *      before 0.332.2 only with `--retroactive` (see below) — and any open row
 *      past its window whose file was already gone (passes 1–2 only look at
 *      rows that still point at a file). An open one is cancelled with it;
 *   4. a file on disk with no row pointing at it at all, old enough that no
 *      wizard could still be using it.
 *
 * THE SNAPSHOT'S LIFETIME (0.332.2). It exists so the preview and the restore
 * can work without re-reading the upload, and for nothing else: an open
 * session keeps it, encrypted, until it ends or its window
 * (`retention.data_export_availability_hours`) passes; a session that ends
 * erases it in the same write (ExecuteDataImport, DataImportController); and
 * passes 1 and 3 erase whatever is left. Unlike the file, erasing a column
 * cannot half-fail, so it never waits on the file's outcome.
 *
 * WHAT IS NOT ERASED BY DEFAULT: the snapshots written before 0.332.2, still
 * in plain JSON. Erasing them is deleting historical data, which needs the
 * product owner's express decision (CLAUDE.md §31), so the scheduled run never
 * touches them: they are recognised by their form (a plain object, not the
 * sealed string) and skipped by every pass. `--retroactive` — run by hand,
 * once, with that authorisation — erases them too. Without it they stay
 * exactly as they were, readable as before.
 *
 * THE RULE, learned the hard way in production on 2026-08-30: never clear
 * `stored_path` before the file is confirmed gone. The pointer is the only
 * record of whose data an upload held; dropping it while the file survives
 * turns a retained backup into an unattributable one. So every delete here
 * goes through RemovalOutcome, a failure leaves the row exactly as it was
 * for the next run to retry, and the command exits non-zero so the failure
 * is visible to something other than a stack trace.
 */
class PruneDataImports extends Command
{
    use PrunesPrivateStorage;

    protected $signature = 'data-imports:prune
        {--retroactive : Apaga também as análises anteriores à 0.332.2 (guardadas em claro). Só com autorização expressa — é eliminar dados históricos.}';

    protected $description = 'Delete abandoned backup uploads and close the imports that owned them';

    /** Whether this run may erase the snapshots written before 0.332.2 (see the class docblock). */
    protected bool $retroactive = false;

    public function __construct(protected DataImportTempStorage $storage)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->pruneFailures = 0;
        $this->retroactive = (bool) $this->option('retroactive');
        $now = now();

        $cancelled = $this->cancelAbandonedImports($now);
        $swept = $this->sweepTerminalLeftovers($now);
        $snapshots = $this->eraseLeftoverSnapshots($now);
        $orphans = $this->pruneOrphanFiles($now->copy()->subDay()->getTimestamp());

        $this->info("{$cancelled} importação(ões) abandonada(s) encerrada(s); {$swept} ficheiro(s) residual(is) de importações terminadas removido(s); {$snapshots} análise(s) de restauro apagada(s); {$orphans} ficheiro(s) órfão(s) removido(s).");

        if ($this->pruneFailed()) {
            $this->error("{$this->pruneFailures} operação(ões) de limpeza falhou/falharam — nada foi dado como removido sem prova. Ver o registo para o motivo.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Pass 1 — still open, past the window. The session is cancelled, and
     * both copies of the backup go: the upload and the parsed snapshot. Until
     * 0.332.2 the snapshot stayed here as "the record of what the backup
     * said"; that record is the summary, the fingerprint and the audit log —
     * never a second, indefinite copy of every student's name.
     */
    protected function cancelAbandonedImports(CarbonInterface $now): int
    {
        $cancelled = 0;

        foreach ($this->expiredWithFile([DataImportStatus::Uploaded, DataImportStatus::Validated], $now) as $import) {
            // Re-read under the row lock: a confirmation running right now may have applied it. Only an import
            // that is still open (and still expired) is cancelled.
            $done = DB::transaction(function () use ($import, $now): bool {
                $locked = DataImport::query()->withoutGlobalScope('organization')->whereKey($import->getKey())->lockForUpdate()->first();

                if ($locked === null || ! $locked->status->isOpen() || ($locked->expires_at !== null && $locked->expires_at->greaterThanOrEqualTo($now))) {
                    return false;
                }

                if (! $this->removeFileOf($locked)) {
                    return false;
                }

                $locked->forceFill([
                    'stored_path' => null,
                    'status' => DataImportStatus::Cancelled,
                    'failure_reason' => __('Importação abandonada; o ficheiro carregado foi removido.'),
                ] + $this->snapshotErasureFor($locked))->save();

                return true;
            });

            $cancelled += $done ? 1 : 0;
        }

        return $cancelled;
    }

    /**
     * Pass 2 — terminal, but still holding the upload past its window.
     *
     * The status is left exactly as it is. An import that failed, failed; one
     * that was imported, was imported. What is corrected here is only the
     * file that should not have outlived it, and the pointer that goes with
     * it — never the history a teacher may already have been shown.
     */
    protected function sweepTerminalLeftovers(CarbonInterface $now): int
    {
        $swept = 0;

        $terminal = array_filter(
            DataImportStatus::cases(),
            fn (DataImportStatus $status): bool => $status->isFinal(),
        );

        foreach ($this->expiredWithFile($terminal, $now) as $import) {
            if (! $this->removeFileOf($import)) {
                continue;
            }

            $import->forceFill(['stored_path' => null] + $this->snapshotErasureFor($import))->save();

            $swept++;
        }

        return $swept;
    }

    /**
     * Pass 3 — the parsed backup outliving its session. A terminal row loses
     * it whatever its age (the window governs the file, not this); an open row
     * loses it only past its window, and is cancelled with it — it can no
     * longer be confirmed without one — unless pass 1 could not remove its
     * file: then only the snapshot goes, and pass 1 closes it once the file is
     * proven gone. A terminal row loses its snapshot even when its file would
     * not delete. This pass never touches `stored_path`, so the pointer the
     * next run needs is kept either way.
     *
     * Updated in place, without loading the rows: the snapshot is the
     * largest value in the table and nothing here needs to read it.
     */
    protected function eraseLeftoverSnapshots(CarbonInterface $now): int
    {
        $final = array_map(
            fn (DataImportStatus $status): string => $status->value,
            array_values(array_filter(DataImportStatus::cases(), fn (DataImportStatus $status): bool => $status->isFinal())),
        );
        $open = array_map(
            fn (DataImportStatus $status): string => $status->value,
            array_values(array_filter(DataImportStatus::cases(), fn (DataImportStatus $status): bool => $status->isOpen())),
        );

        $erased = $this->erasableSnapshots()
            ->whereIn('status', $final)
            ->update(['canonical_snapshot' => null, 'updated_at' => $now]);

        $openPastWindow = fn () => $this->erasableSnapshots()
            ->whereIn('status', $open)
            ->where(function ($query) use ($now) {
                $query->where('expires_at', '<', $now)->orWhereNull('expires_at');
            });

        // No file left: nothing else will ever close it, so it is closed here.
        $erased += $openPastWindow()->whereNull('stored_path')->update([
            'canonical_snapshot' => null,
            'status' => DataImportStatus::Cancelled->value,
            'failure_reason' => __('Importação abandonada; a análise do ficheiro foi apagada.'),
            'updated_at' => $now,
        ]);

        // A file pass 1 could not remove: the snapshot still goes (a stuck file is
        // no reason to keep a second copy), the state and the pointer stay for the
        // retry. Confirming it now is refused by ExecuteDataImport.
        $erased += $openPastWindow()->whereNotNull('stored_path')->update([
            'canonical_snapshot' => null,
            'updated_at' => $now,
        ]);

        return $erased;
    }

    /**
     * The rows whose snapshot this run may erase: every one when retroactive,
     * otherwise only the sealed form — written since 0.332.2. The stored form of
     * a sealed snapshot is the JSON string `"lapis-enc:gz1:…"`, so a prefix match
     * on the column tells the two apart without reading any content (MySQL
     * compares a JSON column through its text form, quotes included).
     *
     * @return Builder<DataImport>
     */
    protected function erasableSnapshots(): Builder
    {
        $query = DataImport::query()
            ->withoutGlobalScope('organization')
            ->whereNotNull('canonical_snapshot');

        return $this->retroactive
            ? $query
            : $query->where('canonical_snapshot', 'like', '"'.ProtectedImportSnapshot::PREFIX.'%');
    }

    /**
     * The attribute that erases one loaded row's snapshot, or nothing when this
     * run may not (a pre-0.332.2 plain snapshot, without `--retroactive`).
     *
     * @return array<string, null>
     */
    protected function snapshotErasureFor(DataImport $import): array
    {
        $raw = $import->getRawOriginal('canonical_snapshot');

        if ($raw === null) {
            return [];
        }

        $sealed = ProtectedImportSnapshot::isSealed(json_decode((string) $raw, true));

        return $sealed || $this->retroactive ? ['canonical_snapshot' => null] : [];
    }

    /**
     * Imports in the given states that still point at a file and whose
     * window has passed. A null `expires_at` is treated as expired for the
     * same reason it always was: a row with no window is a row nothing will
     * ever come back for.
     *
     * @param  array<int, DataImportStatus>  $statuses
     * @return Collection<int, DataImport>
     */
    protected function expiredWithFile(array $statuses, CarbonInterface $now): Collection
    {
        return DataImport::query()
            ->withoutGlobalScope('organization')
            ->whereNotNull('stored_path')
            ->whereIn('status', array_map(fn (DataImportStatus $status): string => $status->value, $statuses))
            ->where(function ($query) use ($now) {
                $query->where('expires_at', '<', $now)->orWhereNull('expires_at');
            })
            ->get();
    }

    /**
     * Deletes one import's upload, and answers whether the row may now
     * forget where it was. A failure is counted and logged with the id — not
     * the path, which is a private disk location — and the row is left
     * untouched for the next run.
     */
    protected function removeFileOf(DataImport $import): bool
    {
        $outcome = $this->storage->delete($import->stored_path);

        if ($outcome->pointerMayBeCleared()) {
            return true;
        }

        $this->noteFailure('data_import.prune.delete_failed', [
            'data_import_id' => $import->getKey(),
            'organization_id' => $import->organization_id,
            'status' => $import->status->value,
            'outcome' => $outcome->value,
        ]);

        return false;
    }

    /**
     * Files with no import row pointing at them — a row deleted, a write
     * that raced a failure. Only touched once older than the cutoff, so an
     * upload in flight is never pulled out from under a live wizard.
     *
     * `Storage::files()` and `Storage::lastModified()` are NOT covered by the
     * disk's own `'throw' => false`: unlike `delete()` and `copy()`, Laravel
     * wraps neither in a try/catch, so a directory the process cannot read
     * throws straight out of here. That is exactly what happened in
     * production every hour from 2026-08-30 02:00. It is an operational
     * condition, not a fatal one — it is reported and counted, never
     * swallowed, and never allowed to look like success.
     */
    protected function pruneOrphanFiles(int $cutoff): int
    {
        $disk = Storage::disk('local');
        $root = $this->storage->root();

        if (! $disk->exists($root)) {
            return 0;
        }

        $known = DataImport::query()
            ->withoutGlobalScope('organization')
            ->whereNotNull('stored_path')
            ->pluck('stored_path')
            ->flip();

        $files = $this->listFilesSafely($disk, $root);

        if ($files === null) {
            return 0;
        }

        $removed = 0;

        foreach ($files as $file) {
            if ($known->has($file)) {
                continue;
            }

            $modifiedAt = $this->modifiedAtSafely($disk, $file);

            // An age we could not read is not a licence to delete: the file
            // may have gone away underneath us, or stopped being readable.
            if ($modifiedAt === null || $modifiedAt >= $cutoff) {
                continue;
            }

            if ($disk->delete($file)) {
                $removed++;

                continue;
            }

            $this->noteFailure('data_import.prune.orphan_delete_failed', ['directory' => $root]);
        }

        return $removed + $this->pruneOrphanImageDirectories($known->keys()->map(fn (mixed $upload): string => (string) $upload)->values()->all(), $cutoff);
    }

    /**
     * The folders of images read out of an upload (`BackupImages`, `<upload>-imagens/`) whose
     * upload no import row names any more — a process that died between reading and saving, a
     * row gone. Photographs of students in the clear: never left behind. Same cutoff as the files.
     *
     * @param  array<int, string>  $knownUploads
     */
    protected function pruneOrphanImageDirectories(array $knownUploads, int $cutoff): int
    {
        $disk = Storage::disk('local');
        $known = array_flip(array_map(fn (string $upload): string => $this->storage->imagesDirectory($upload), $knownUploads));
        $removed = 0;

        try {
            $directories = $disk->directories($this->storage->root());
        } catch (\Throwable) {
            $this->noteFailure('data_import.prune.orphan_delete_failed', ['directory' => $this->storage->root()]);

            return 0;
        }

        foreach ($directories as $directory) {
            if (! str_ends_with($directory, '-imagens') || isset($known[$directory])) {
                continue;
            }

            try {
                $files = $disk->allFiles($directory);
                $newest = $files === [] ? 0 : max(array_map(fn (string $file): int => $disk->lastModified($file), $files));
            } catch (\Throwable) {
                continue;
            }

            if ($newest >= $cutoff) {
                continue;
            }

            if ($disk->deleteDirectory($directory)) {
                $removed++;

                continue;
            }

            $this->noteFailure('data_import.prune.orphan_delete_failed', ['directory' => $this->storage->root()]);
        }

        return $removed;
    }
}
