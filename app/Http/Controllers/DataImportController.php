<?php

namespace App\Http\Controllers;

use App\Actions\DataImports\ExecuteDataImport;
use App\Actions\DataImports\WriteBackupImages;
use App\Http\Controllers\Concerns\RefusesDuringImpersonation;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Models\EducationLevel;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Services\Import\Backup\BuildImportPlan;
use App\Services\Import\Backup\BuildReplacementPlan;
use App\Services\Import\Backup\ReadBackupUpload;
use App\Services\Import\Backup\SubjectAmbiguity;
use App\Services\Import\Backup\ValidateBackupPayload;
use App\Support\Assessment\SelfAssessmentReadOnlyException;
use App\Support\Assessment\SelfAssessmentWrites;
use App\Support\Backup\BackupImages;
use App\Support\Backup\EncryptedBackup;
use App\Support\Backup\UploadLimit;
use App\Support\Entitlements\Entitlements;
use App\Support\HigherEducation\Conditions;
use App\Support\Import\Backup\BackupValidationException;
use App\Support\Import\Backup\ImportNoLongerConfirmableException;
use App\Support\Import\Backup\RestoreBlockedException;
use App\Support\Import\DataImportTempStorage;
use App\Support\Retention\RetentionPolicy;
use App\Support\Tenancy\CurrentOrganization;
use App\Support\Usage\UsageEventType;
use App\Support\Usage\UsageFailureCode;
use App\Support\Usage\UsageFeature;
use App\Support\Usage\UsageRecorder;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The restore wizard's three steps, kept as thin as CorrectionImportController:
 * nothing here parses, classifies or writes. ReadBackupUpload reads the file,
 * ValidateBackupPayload validates and whitelists it, BuildImportPlan
 * classifies it, ExecuteDataImport persists it. This chooses what to render
 * and translates domain exceptions into a message a teacher can read (§52).
 *
 * Reachable only when the account and the current organization are both
 * operational — EnsureAccountIsOperational blocks every non-GET route here
 * during a closure window, and there is no entry for these route names in
 * its allow-list (§37-38): unlike export, import is never permitted while
 * either is winding down.
 *
 * Route-bound parameters are named $dataImport, matching {data_import} —
 * Laravel's implicit binding only normalises snake_case ↔ camelCase (the
 * same reason DataExportController's own binding is $dataExport, not
 * $export); a name it cannot correlate resolves to an empty, unsaved model
 * instead of failing loudly, which is a much harder bug to notice.
 */
class DataImportController extends Controller
{
    use RefusesDuringImpersonation;

    /**
     * Where the rows `ValidateBackupPayload` refused are remembered between
     * the upload and the preview. Until 0.155.1 they were dropped on the
     * floor: `edit()` rebuilt the plan with an empty list, so a refused row
     * simply vanished from what the teacher was asked to confirm.
     *
     * Kept inside `canonical_snapshot` (no migration) under a key no backup
     * collection uses, and holding only DESCRIPTORS — domain, the row's ulid
     * when it is a real ULID, and the validator's fixed sentence. Never the
     * refused row itself: nothing invalid re-enters the canonical data, and
     * no free text (an observation's body, a description) is repeated on
     * screen or anywhere else. `BuildImportPlan` never reads this key, and
     * `ExecuteDataImport` never writes a refused row either way.
     */
    public const string VALIDATION_ISSUES_KEY = 'validation_issues';

    /**
     * The images read out of the upload (`BackupImages::extract()`): where each photo was kept,
     * by student ulid, the logo, and how many were refused. Paths on the private disk, never
     * the bytes; a key no backup collection uses, read only by `ExecuteDataImport`.
     */
    public const string IMAGES_KEY = 'backup_images';

    /**
     * A ZIP with the optional images: the 50 MB the reader allows the rest of the copy, plus the
     * images' own total (the copy is stored, so compressed and uncompressed sizes are close).
     */
    public const int MAX_UPLOAD_KILOBYTES = 51200 + BackupImages::MAX_TOTAL_BYTES / 1024;

    /** A `backup-lapis.json` on its own keeps the limit it always had. */
    public const int MAX_JSON_KILOBYTES = 20480;

    /** Query string set when the server refused a restore request too big to read. */
    public const string TOO_LARGE_QUERY = 'erro';

    public const string TOO_LARGE_VALUE = 'tamanho';

    /**
     * The domains whose records, deleted in the destination after the export, may
     * be brought back by express choice.
     *
     * @var list<string>
     */
    private const array RECOVERABLE_DOMAINS = ['evidence_records', 'interventions', 'instruments', 'assessment_profiles'];

    /**
     * The areas behind a capability of their own, and the backup domains that live in each
     * (a trailing `*` is a prefix). See `areaNotices()`.
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    private const array AREAS = [
        'lessons' => ['Aulas e Sumários', [
            'class_groups', 'class_group_memberships', 'recurring_lesson_slots', 'cancelled_lesson_occurrences',
            'lessons', 'lesson_summaries', 'lesson_plans', 'lesson_attendances', 'lesson_reminders',
            'lesson_outcome_rectifications', 'lesson_sequences', 'timetable_activities', 'timetable_activity_occurrences',
        ]],
        'accompaniment' => ['Educação Especial e Inclusão', [
            'accompaniment*', 'student_goals', 'diary_tags', 'student_pedagogical_profiles',
            'student_notebook_entries', 'pedagogical_resources',
        ]],
        'higher_education' => ['Ensino Superior', ['higher_education_*']],
    ];

    public function __construct(
        protected DataImportTempStorage $storage,
        protected ReadBackupUpload $reader,
        protected ValidateBackupPayload $validator,
        protected BuildImportPlan $planner,
        protected ExecuteDataImport $executor,
        protected CurrentOrganization $currentOrganization,
        protected RetentionPolicy $retentionPolicy,
        protected AuditLog $audit,
        protected Entitlements $entitlements,
        protected BuildReplacementPlan $replacementPlanner,
    ) {}

    public function create(Request $request): Response
    {
        Gate::authorize('create', DataImport::class);

        return Inertia::render('imports/data/Create', [
            // The largest copy this server lets through (`UploadLimit`): the page says it before
            // sending, instead of a file that never reaches the application.
            'maxUploadBytes' => UploadLimit::bytes(),
            'maxUploadLabel' => UploadLimit::label(),
            // Set by the handler of a request bigger than the server takes (bootstrap/app.php).
            // The page forgets it once another file is chosen, and the next send's own error wins.
            'tooLarge' => $request->query(self::TOO_LARGE_QUERY) === self::TOO_LARGE_VALUE ? $this->tooLargeMessage() : null,
        ]);
    }

    private function uploadedSize(Request $request): ?int
    {
        $file = $request->file('file');
        $size = $file instanceof UploadedFile ? $file->getSize() : false;

        return is_int($size) ? $size : null;
    }

    /**
     * A file PHP did not keep. Only a file over `upload_max_filesize` is a copy too big for this
     * server; an interrupted send or a server that could not write the file is not, and asking
     * the teacher to export again without photographs would send them the wrong way.
     */
    private function uploadFailedMessage(Request $request): string
    {
        $file = $request->file('file');
        $error = $file instanceof UploadedFile ? $file->getError() : UPLOAD_ERR_OK;

        return in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? $this->tooLargeMessage()
            : (string) __('O carregamento da cópia não terminou. Tente novamente.');
    }

    /** What a teacher is told about a copy bigger than this server takes, whatever stopped it. */
    public function tooLargeMessage(?int $size = null): string
    {
        return (string) __(
            $size === null
                ? 'Esta cópia é maior do que o que este servidor aceita no restauro (até :limit). Se a exportou com fotografias, exporte-a de novo sem fotografias; a cópia continua a abrir fora do Lapispro (veja a ajuda «Exportar os seus dados»).'
                : 'Esta cópia tem :size e este servidor só aceita cópias até :limit no restauro. Se a exportou com fotografias, exporte-a de novo sem fotografias; a cópia continua a abrir fora do Lapispro (veja a ajuda «Exportar os seus dados»).',
            ['limit' => UploadLimit::label(), 'size' => $size === null ? '' : UploadLimit::label($size, roundUp: true)],
        );
    }

    /**
     * Reads and validates the file into a plan. Deliberately writes nothing
     * pedagogical: at this point the teacher has only asked "what is in
     * this backup?" (§1 of the import brief — never upload → write).
     */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', DataImport::class);
        $this->refuseDuringImpersonation($request);

        $data = $request->validate([
            'file' => [
                'required',
                'file',
                // With the optional images the copy grows: the application's limit, or the
                // server's if smaller (`UploadLimit`).
                'max:'.UploadLimit::kilobytes(),
                'extensions:zip,json',
                'mimetypes:application/zip,application/x-zip-compressed,application/json,text/plain',
            ],
            // A copy protected with a password (`EncryptedBackup`): its password or its recovery
            // key, in one field. Used here, to open the file, and never stored (`dontFlash`).
            'secret' => ['nullable', 'string', 'max:200'],
        ], [
            'file.max' => $this->tooLargeMessage($this->uploadedSize($request)),
            // PHP dropped the file: over `upload_max_filesize`, or a send that did not finish.
            'file.uploaded' => $this->uploadFailedMessage($request),
        ]);

        $upload = $data['file'];
        $originalName = (string) $upload->getClientOriginalName();
        $extension = strtolower((string) $upload->getClientOriginalExtension());
        $hash = hash_file('sha256', $upload->getRealPath());

        if ($hash === false) {
            return back()->withErrors(['file' => __('Não foi possível ler o ficheiro carregado.')]);
        }

        $storedPath = $this->storage->store($upload->getRealPath(), $originalName);

        $absolute = $this->storage->absolutePath($storedPath);
        $encrypted = $extension === 'zip' && EncryptedBackup::isPackage($absolute);

        $images = ['photos' => [], 'logo' => null, 'refused' => 0];
        $validated = null;

        // A ZIP is read while its plain form exists (the upload itself, or the protected copy
        // opened for a moment): the JSON, and then the images it carries (`BackupImages`), into a
        // private directory next to the upload that goes with it.
        $readZip = function (string $plainZip) use (&$validated, &$images, $storedPath): void {
            $validated = $this->validator->validate($this->reader->readZip($plainZip));
            $images = BackupImages::extract($plainZip, $this->storage->imagesDirectory($storedPath), $this->studentUlids($validated['canonical']));
        };

        try {
            // A JSON file on its own is read whole into memory: it keeps the limit it always had.
            if ($extension !== 'zip' && (int) $upload->getSize() > self::MAX_JSON_KILOBYTES * 1024) {
                throw BackupValidationException::tooLarge();
            }

            match (true) {
                $encrypted => $this->readProtected($absolute, (string) ($data['secret'] ?? ''), $readZip),
                $extension === 'zip' => $readZip($absolute),
                default => $validated = $this->validator->validate($this->reader->readJson($absolute)),
            };
        } catch (Throwable $unexpected) {
            // Whatever went wrong, nothing of the upload stays: not the file, not the photographs
            // read out of it (`DataImportTempStorage::delete` takes the images folder too).
            $this->storage->delete($storedPath);

            if (! $unexpected instanceof BackupValidationException) {
                throw $unexpected;
            }

            $exception = $unexpected;

            // A missing or wrong password is said beside the password field, the rest beside the file.
            $field = $encrypted && in_array($exception->getMessage(), [BackupValidationException::secretRequired()->getMessage(), BackupValidationException::wrongSecret()->getMessage()], true) ? 'secret' : 'file';

            return back()->withErrors([$field => $exception->getMessage()]);
        }

        if ($validated === null) {
            $this->storage->delete($storedPath);

            return back()->withErrors(['file' => BackupValidationException::notAZipOrJson()->getMessage()]);
        }

        try {
            $dataImport = $this->createImport($request, $validated, $images, $originalName, $storedPath, $hash, (int) $upload->getSize());
        } catch (Throwable $exception) {
            // The row that would have pointed at the upload and its images was never saved.
            $this->storage->delete($storedPath);

            throw $exception;
        }

        $this->audit->record(
            'data_import.uploaded',
            $dataImport,
            causer: $request->user(),
            summary: __('Carregou um backup de dados para restauro.'),
            properties: ['fingerprint' => substr($hash, 0, 12), 'source_schema_version' => $dataImport->source_schema_version, 'protected' => $encrypted, 'images' => $this->imagesSummary($images)],
        );

        return to_route('data-imports.edit', $dataImport);
    }

    /**
     * @param  array{canonical: array<string, mixed>, rowIssues: list<array{domain: string, ulid: string|null, reason: string}>}  $validated
     * @param  array<string, mixed>  $images
     */
    protected function createImport(Request $request, array $validated, array $images, string $originalName, string $storedPath, string $hash, int $size): DataImport
    {
        return DataImport::create([
            'status' => DataImportStatus::Validated->value,
            'original_filename' => $originalName,
            'stored_path' => $storedPath,
            'file_sha256' => $hash,
            'file_size' => $size,
            'source_schema_version' => $validated['canonical']['schema_version'],
            'source_app_version' => $validated['canonical']['app_version'],
            'source_generated_at' => $validated['canonical']['generated_at'],
            'source_organization' => $validated['canonical']['organization'],
            'canonical_snapshot' => $validated['canonical'] + [
                self::VALIDATION_ISSUES_KEY => $this->storableIssues($validated['rowIssues']),
                self::IMAGES_KEY => $images,
            ],
            'requested_by' => $request->user()->getKey(),
            'expires_at' => now()->addHours($this->retentionPolicy->dataExportAvailabilityHours()),
        ]);
    }

    /**
     * Opens a protected copy with its password or its recovery key (one field: a value shaped
     * like a recovery key is tried as one first, then as a password) into a temporary plain
     * ZIP next to the upload, reads it exactly like any other copy, and deletes it at once.
     *
     * @throws BackupValidationException
     */
    protected function readProtected(string $packagePath, #[\SensitiveParameter] string $secret, callable $read): void
    {
        if ($secret === '') {
            throw BackupValidationException::secretRequired();
        }

        $plain = dirname($packagePath).DIRECTORY_SEPARATOR.'aberta-'.bin2hex(random_bytes(8)).'.zip';

        try {
            $key = EncryptedBackup::normalizeRecoveryKey($secret);

            try {
                EncryptedBackup::open($packagePath, $plain, $key === null ? $secret : null, $key);
            } catch (BackupValidationException $exception) {
                if ($key === null || $exception->getMessage() !== BackupValidationException::wrongSecret()->getMessage()) {
                    throw $exception;
                }

                // Shaped like a recovery key but not this copy's: maybe it is the password.
                EncryptedBackup::open($packagePath, $plain, $secret, null);
            }

            $read($plain);
        } finally {
            if (is_file($plain)) {
                @unlink($plain);
            }
        }
    }

    /**
     * The preview — rebuilt fresh on every visit against the current
     * database state, never trusted from an earlier render, so a class
     * created (or the backup imported) by someone else in the meantime is
     * never missed (§13, §53).
     */
    public function edit(Request $request, DataImport $dataImport): Response
    {
        // Segunda camada: o middleware EnforceSupportSessionAccountBoundaries já recusa.
        $this->refuseDuringImpersonation($request);
        Gate::authorize('view', $dataImport);

        $organization = $this->currentOrganization->get();
        $plan = $dataImport->status === DataImportStatus::Validated
            ? $this->planner->build($dataImport->canonical_snapshot ?? [], $organization, $request->user(), $this->storedIssues($dataImport))
            : null;
        $images = null;

        if ($plan !== null) {
            $stored = (array) ($dataImport->canonical_snapshot[self::IMAGES_KEY] ?? []);
            $images = $this->imagesSummary($stored) === null ? null : [
                ...app(WriteBackupImages::class)->eligibility($stored, $plan['rows'], $dataImport->canonical_snapshot ?? [], $organization, $request->user()),
                'refused' => (int) ($stored['refused'] ?? 0),
            ];

            // A restore that only brings photos (a photo lost since the copy) is a restore.
            if ($images !== null && ($images['photos'] > 0 || $images['logo']) && $plan['blocking'] === [] && $plan['subject_pending'] === 0) {
                $plan['can_confirm'] = true;
            }
        }

        return Inertia::render('imports/data/Preview', [
            'dataImport' => [
                'ulid' => $dataImport->ulid,
                'status' => $dataImport->status->value,
                'status_label' => $dataImport->status->label(),
                'original_filename' => $dataImport->original_filename,
                'source_schema_version' => $dataImport->source_schema_version,
                'source_app_version' => $dataImport->source_app_version,
                'source_generated_at' => $dataImport->source_generated_at?->toIso8601String(),
                'source_organization' => $dataImport->source_organization,
                // After the restore the snapshot is gone: the flag is then read from the summary.
                'evaluation_sheets_omitted' => ($dataImport->summary['evaluation_sheets_omitted'] ?? $dataImport->canonical_snapshot['evaluation_sheets_omitted'] ?? false) === true,
                'summary' => $dataImport->summary,
                'failure_reason' => $dataImport->failure_reason,
            ],
            'destination' => ['name' => $organization->name, 'type' => $organization->type->value],
            'plan' => $plan,
            // The restore with replacement, offered only when there is something to replace:
            // counts, neutral examples and the refusals — never the values themselves.
            'replacement' => $plan === null ? null : BuildReplacementPlan::forPreview(
                $this->replacementPlanner->build($dataImport->canonical_snapshot ?? [], $plan['rows'], $organization, $request->user()),
            ),
            // The images the copy carries (read at upload), by the rules of the restore: how many
            // go in, how many stay out and why — never which.
            'images' => $images,
            'areaNotices' => $plan === null ? [] : $this->areaNotices($plan['counts']),
        ]);
    }

    /**
     * The areas this restore writes into that the organization's plan does not open. The
     * rows are written all the same — a backup restores whole, and what it brings is the
     * teacher's — but the teacher is told where they will not see them (since the restore
     * is open to every plan, a Base account restoring a Pro copy is the ordinary case).
     *
     * @param  array<string, array<string, int>>  $counts
     * @return list<string>
     */
    protected function areaNotices(array $counts): array
    {
        $notices = [];

        foreach (self::AREAS as $module => [$label, $domains]) {
            if ($this->entitlements->canRead($module)) {
                continue;
            }

            $new = 0;

            foreach ($counts as $domain => $tally) {
                if (in_array($domain, $domains, true) || collect($domains)->contains(fn (string $prefix): bool => str_ends_with($prefix, '*') && str_starts_with($domain, rtrim($prefix, '*')))) {
                    $new += (int) ($tally['new'] ?? 0);
                }
            }

            if ($new > 0) {
                $notices[] = __('«:area» não faz parte do plano desta conta: :count registo(s) desta área ficam guardados e voltam a sair nas exportações, mas só aparecem quando a área estiver disponível.', ['area' => $label, 'count' => (string) $new]);
            }
        }

        return $notices;
    }

    public function confirm(Request $request, DataImport $dataImport, UsageRecorder $usage, CurrentOrganization $currentOrganization): RedirectResponse
    {
        Gate::authorize('confirm', $dataImport);
        $this->refuseDuringImpersonation($request);

        // Recovery containment (docs/self-assessment-recovery.md): while the
        // self-assessment is read-only, no backup is restored. Said here, before
        // the executor, so the import stays exactly as it was — confirmable,
        // its upload kept — rather than being recorded as a failure below.
        if (SelfAssessmentWrites::readOnly()) {
            return back()->withErrors(['import' => SelfAssessmentWrites::restoreRefusal()]);
        }

        // O restauro é recuperação do próprio trabalho e não pede a aceitação das condições do superior.
        // Numa organização autorizada a dados reais, repor dados do superior exige a 2FA ativa.
        /** @var User $actor */
        $actor = $request->user();

        if (Conditions::needsTwoFactor($currentOrganization->get(), $actor) && $this->carriesHigherEducation($dataImport)) {
            return back()->withErrors(['import' => Conditions::refusal($currentOrganization->get(), $actor)]);
        }

        $validated = $request->validate([
            // The fingerprint of the preview the teacher is confirming, and the deleted
            // records they chose to bring back (nothing is recovered by omission).
            'plan_fingerprint' => ['nullable', 'string', 'max:128'],
            'recover' => ['nullable', 'array:'.implode(',', self::RECOVERABLE_DOMAINS)],
            'recover.*' => ['array', 'max:2000'],
            'recover.*.*' => ['string', 'ulid', 'distinct'],
            // The restore with replacement: the domains chosen, each with the fingerprint of its
            // part of the replacement preview, and the explicit confirmation. Without both,
            // nothing is replaced.
            'replace' => ['nullable', 'array:'.implode(',', BuildReplacementPlan::DOMAINS)],
            'replace.*' => ['string', 'max:128'],
            'replace_confirmed' => ['exclude_without:replace', 'required', 'accepted'],
        ], [
            'replace_confirmed.required' => __('Confirme que quer substituir os registos pelos valores da cópia.'),
            'replace_confirmed.accepted' => __('Confirme que quer substituir os registos pelos valores da cópia.'),
        ]);

        /** @var array<string, list<string>> $recover */
        $recover = $validated['recover'] ?? [];

        if (array_sum(array_map('count', $recover)) > 2000) {
            return back()->withErrors(['recover' => __('Selecionou demasiados registos para recuperar de uma só vez.')]);
        }

        try {
            $imported = $this->executor->execute($dataImport, $request->user(), $recover, $validated['plan_fingerprint'] ?? null, $validated['replace'] ?? []);
        } catch (SelfAssessmentReadOnlyException $exception) {
            // The mode was switched on between the check above and the write:
            // the same refusal, and still not a failure.
            return back()->withErrors(['import' => $exception->getMessage()]);
        } catch (ImportNoLongerConfirmableException) {
            // Another confirmation of the same import got the lock first and applied it (or it was cancelled
            // meanwhile). This request wrote nothing, and it is not a failure: what the import is now stays.
            return $this->alreadySettled($dataImport);
        } catch (RestoreBlockedException $exception) {
            // Lesson numbers that collide with lessons the destination already
            // has: nothing was written (the executor refuses before its first
            // write), and — like the read-only refusal — this is not a failure.
            return back()->withErrors(['import' => $exception->getMessage()]);
        } catch (Throwable $exception) {
            // Uma falha técnica do restauro, só com o código (nunca a mensagem).
            $usage->failure(UsageFeature::ImportExport, UsageFailureCode::fromThrowable($exception), 'data-imports.confirm');

            // The write transaction already rolled back on its own — this is
            // bookkeeping outside it, not a retry of it. The technical detail
            // stays in the log (§91: never a stack trace in the UI); the row
            // records only that it failed and who was told.
            // The class and the code only: a database error's message can carry values from the file (names).
            Log::error('data_import.confirm failed', ['data_import_id' => $dataImport->getKey()] + $this->failureContext($exception));

            // `Failed` is terminal (DataImportStatus::isFinal), and its own
            // docblock says the upload has no reason to exist past this
            // point — but until 0.101.3 nothing acted on that: the row was
            // marked and the backup was left on the private disk, outside
            // every cleanup pass. Removed here, at the moment the state
            // becomes terminal; and if the delete cannot be proven, the
            // pointer stays so data-imports:prune can retry it later.
            // The snapshot goes with the state: a failed session is never confirmed
            // again (only a fresh upload moves forward), so the parsed backup it held
            // has no use left. Unlike the file, erasing it cannot half-fail.
            // ATOMIC: only an import that is still open becomes «falhada». Read again under the row lock — the
            // confirmation that got the lock first may have applied it meanwhile — and an applied import is never
            // overwritten, nor its analysis erased.
            try {
                $markedFailed = DB::transaction(function () use ($dataImport): bool {
                    $locked = DataImport::query()->whereKey($dataImport->getKey())->lockForUpdate()->first();

                    if ($locked === null || ! $locked->status->canBeConfirmed()) {
                        return false;
                    }

                    $attributes = [
                        'status' => DataImportStatus::Failed->value,
                        'failure_reason' => __('A importação falhou. Tente novamente ou contacte o suporte.'),
                        'canonical_snapshot' => null,
                    ];

                    if ($this->storage->delete($locked->stored_path)->pointerMayBeCleared()) {
                        $attributes['stored_path'] = null;
                    }

                    $locked->forceFill($attributes)->save();

                    return true;
                });
            } catch (Throwable $bookkeeping) {
                // Typically the lock still held by the confirmation that is applying it (a long restore), but not
                // necessarily: the state is not touched, the cause is logged, and the message does not guess it.
                Log::error('data_import.confirm failure not recorded', ['data_import_id' => $dataImport->getKey()] + $this->failureContext($bookkeeping));
                Inertia::flash('toast', ['type' => 'info', 'message' => __('Não foi possível confirmar o resultado da importação; volte a esta página dentro de momentos.')]);

                return to_route('data-imports.edit', $dataImport);
            }

            if (! $markedFailed) {
                return $this->alreadySettled($dataImport);
            }

            $this->audit->record(
                'data_import.failed',
                $dataImport,
                causer: $request->user(),
                summary: __('A importação de um backup falhou.'),
            );

            return back()->withErrors(['import' => __('A importação falhou. Tente novamente ou contacte o suporte.')]);
        }

        // The pointer is dropped only on a delete we can prove happened. A
        // file still on disk with no row naming it is unattributable — worse
        // than one the nightly prune will pick up on its next pass.
        if ($this->storage->delete($imported->stored_path)->pointerMayBeCleared()) {
            $imported->forceFill(['stored_path' => null])->save();
        }

        $restoredRows = (int) $usage->attempt(fn (): int => $this->restoredRows($imported->summary ?? []), 0);

        if ($restoredRows > 0) {
            $usage->action(UsageEventType::BackupRestored, $imported, $restoredRows);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Importação concluída.')]);

        return to_route('data-imports.edit', $dataImport);
    }

    /**
     * O total de linhas que o restauro criou ou repôs, lido do resumo que o
     * executor acabou de gravar: os agregados `{created, skipped}`, os `*_created`
     * e os `*_recovered`.
     *
     * @param  array<string, mixed>  $summary
     */
    protected function restoredRows(array $summary): int
    {
        $total = 0;

        foreach ($summary as $key => $value) {
            if ($key === 'replaced' && is_array($value)) {
                $total += array_sum(array_filter($value, 'is_int'));
            } elseif (is_array($value) && is_int($value['created'] ?? null)) {
                $total += $value['created'];
            } elseif (is_int($value) && (str_ends_with($key, '_created') || str_ends_with($key, '_recovered'))) {
                $total += $value;
            }
        }

        return $total;
    }

    /**
     * A correspondência que o professor indicou para as disciplinas homónimas de uma cópia sem referência
     * estável nas linhas (SubjectAmbiguity). Só guarda: nada pedagógico é escrito aqui. Cada escolha é
     * validada contra a análise atual — só grupos, conjuntos e disciplinas que ela mostra, ou «não
     * restaurar» —, fica no instantâneo da importação e entra na impressão digital do plano.
     */
    public function subjectChoices(Request $request, DataImport $dataImport): RedirectResponse
    {
        Gate::authorize('confirm', $dataImport);
        $this->refuseDuringImpersonation($request);

        $validated = $request->validate([
            'choices' => ['required', 'array', 'max:200'],
            'choices.*' => ['array', 'max:500'],
            'choices.*.*' => ['string', 'max:80'],
        ]);

        // Sob bloqueio, e com o estado verificado DENTRO dele: uma confirmação ou um cancelamento noutro separador
        // apagam o instantâneo, e guardar a escolha nunca o pode repor.
        $accepted = DB::transaction(function () use ($dataImport, $validated, $request): ?array {
            $locked = DataImport::query()->whereKey($dataImport->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== DataImportStatus::Validated || $locked->canonical_snapshot === null) {
                return null;
            }

            $snapshot = $locked->canonical_snapshot;
            $withoutChoices = $snapshot;
            unset($withoutChoices[SubjectAmbiguity::CHOICES_KEY]);
            $plan = $this->planner->build($withoutChoices, $this->currentOrganization->get(), $request->user(), []);
            $accepted = SubjectAmbiguity::acceptedChoices($plan['subject_ambiguities'], $validated['choices']);
            $locked->forceFill(['canonical_snapshot' => [...$snapshot, SubjectAmbiguity::CHOICES_KEY => $accepted]])->save();

            return $accepted;
        });

        if ($accepted === null) {
            return back()->withErrors(['subject_choices' => __('Esta importação já não pode ser alterada.')]);
        }

        $this->audit->record(
            'data_import.subject_choices',
            $dataImport,
            causer: $request->user(),
            summary: __('Indicou a correspondência das disciplinas com o mesmo nome de um backup.'),
            properties: ['sets' => array_sum(array_map('count', $accepted))],
        );

        return to_route('data-imports.edit', $dataImport);
    }

    public function destroy(Request $request, DataImport $dataImport): RedirectResponse
    {
        Gate::authorize('cancel', $dataImport);
        $this->refuseDuringImpersonation($request);

        // ATOMIC, like the confirmation: re-read under the row lock — a confirmation of the same import may have
        // applied it meanwhile — and only an import that is still open is cancelled. An applied one stays applied.
        $cancelled = DB::transaction(function () use ($dataImport): bool {
            $locked = DataImport::query()->whereKey($dataImport->getKey())->lockForUpdate()->first();

            if ($locked === null || ! $locked->status->isOpen()) {
                return false;
            }

            $attributes = ['status' => DataImportStatus::Cancelled->value, 'canonical_snapshot' => null];

            if ($this->storage->delete($locked->stored_path)->pointerMayBeCleared()) {
                $attributes['stored_path'] = null;
            }

            $locked->forceFill($attributes)->save();

            return true;
        });

        if (! $cancelled) {
            Inertia::flash('toast', ['type' => 'info', 'message' => $dataImport->fresh()?->status === DataImportStatus::Imported
                ? __('Esta importação já tinha sido concluída; não foi cancelada.')
                : __('Esta importação já não estava em curso.')]);

            return to_route('data-imports.edit', $dataImport);
        }

        $this->audit->record(
            'data_import.cancelled',
            $dataImport,
            causer: $request->user(),
            summary: __('Cancelou a importação de um backup de dados.'),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Importação cancelada.')]);

        return to_route('data-imports.create');
    }

    /**
     * What the log may keep about a failure: where it came from and its codes — never its message, which for a
     * database error can carry values from the file (names). A query's SQL keeps its `?` placeholders.
     *
     * @return array<string, mixed>
     */
    protected function failureContext(Throwable $exception): array
    {
        $context = [
            'exception' => $exception::class,
            'code' => $exception->getCode(),
            'file' => basename($exception->getFile()),
            'line' => $exception->getLine(),
        ];

        if ($exception instanceof QueryException) {
            $context['driver_code'] = $exception->errorInfo[1] ?? null;
            $context['sql'] = $exception->getSql();
        }

        return $context;
    }

    /**
     * Another request settled this import first (applied, cancelled or failed): this one wrote nothing and says
     * what the import is now, on its own page.
     */
    protected function alreadySettled(DataImport $dataImport): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'info', 'message' => $dataImport->fresh()?->status === DataImportStatus::Imported
            ? __('Esta importação já tinha sido concluída.')
            : __('Esta importação já não pode ser confirmada.')]);

        return to_route('data-imports.edit', $dataImport);
    }

    /**
     * Only the descriptor survives: a known domain name, a real ULID (a
     * malformed "ulid" is a value from the file and is dropped), and the
     * validator's own sentence. See {@see VALIDATION_ISSUES_KEY}.
     *
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array{domain: string, ulid: string|null, reason: string}>
     */
    protected function storableIssues(array $rowIssues): array
    {
        return array_map(fn (array $issue): array => [
            'domain' => $issue['domain'],
            'ulid' => is_string($issue['ulid']) && Str::isUlid($issue['ulid']) ? $issue['ulid'] : null,
            'reason' => $issue['reason'],
        ], $rowIssues);
    }

    /**
     * An import uploaded before 0.155.1 has no stored issues — read as none,
     * which is exactly what its preview always showed.
     *
     * @return list<array{domain: string, ulid: string|null, reason: string}>
     */
    protected function storedIssues(DataImport $dataImport): array
    {
        $stored = $dataImport->canonical_snapshot[self::VALIDATION_ISSUES_KEY] ?? [];

        if (! is_array($stored)) {
            return [];
        }

        $issues = [];

        foreach ($stored as $issue) {
            if (is_array($issue) && is_string($issue['domain'] ?? null) && is_string($issue['reason'] ?? null)) {
                $issues[] = [
                    'domain' => $issue['domain'],
                    'ulid' => is_string($issue['ulid'] ?? null) ? $issue['ulid'] : null,
                    'reason' => $issue['reason'],
                ];
            }
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $images
     * @return array{photos: int, logo: bool, refused: int}|null
     */
    private function imagesSummary(array $images): ?array
    {
        $photos = is_array($images['photos'] ?? null) ? count($images['photos']) : 0;
        $logo = is_string($images['logo'] ?? null);
        $refused = (int) ($images['refused'] ?? 0);

        return $photos === 0 && ! $logo && $refused === 0 ? null : ['photos' => $photos, 'logo' => $logo, 'refused' => $refused];
    }

    /**
     * @param  array<string, mixed>  $canonical
     * @return array<string, true>
     */
    private function studentUlids(array $canonical): array
    {
        $ulids = [];

        foreach (is_array($canonical['students'] ?? null) ? $canonical['students'] : [] as $student) {
            if (is_array($student) && is_string($student['ulid'] ?? null)) {
                $ulids[$student['ulid']] = true;
            }
        }

        return $ulids;
    }

    /** Se a cópia traz anos ou registos do ensino superior. */
    private function carriesHigherEducation(DataImport $dataImport): bool
    {
        $snapshot = (array) $dataImport->canonical_snapshot;

        return collect($snapshot)->contains(fn (mixed $rows, string $domain): bool => str_starts_with($domain, 'higher_education_') && ! empty($rows))
            || collect((array) ($snapshot['academic_years'] ?? []))->contains(fn (mixed $year): bool => (((array) $year)['education_level'] ?? null) === EducationLevel::Higher->value);
    }
}
