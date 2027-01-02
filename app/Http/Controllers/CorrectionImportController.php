<?php

namespace App\Http\Controllers;

use App\Domain\Import\Correction\CorrectionGridSource;
use App\Domain\Import\Correction\ImportMapping;
use App\Domain\Import\Correction\TabularMapping;
use App\Models\CorrectionImport;
use App\Models\CorrectionImportStatus;
use App\Models\Domain;
use App\Models\InstrumentType;
use App\Models\SchoolClass;
use App\Models\User;
use App\Rules\BelongsToCurrentOrganizationSchoolClass;
use App\Services\Import\Correction\BuildImportPreview;
use App\Services\Import\Correction\CorrectionGridParserRegistry;
use App\Services\Import\Correction\DiscardCorrectionImport;
use App\Services\Import\Correction\ImportCorrectionGrid;
use App\Services\Import\Correction\MappedCorrectionGridParser;
use App\Services\Import\Correction\RecanonicaliseImport;
use App\Services\Import\Correction\ResolveLapisGrid;
use App\Support\Assessment\EnrollmentNotAcceptingAssessmentsException;
use App\Support\Assessment\ScoreExceedsMaximumException;
use App\Support\Import\CorrectionImportException;
use App\Support\Import\CorrectionImportTempStorage;
use App\Support\Import\WithoutLeakingTheGrid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The import wizard's four steps, as thin as they can be.
 *
 * Nothing here parses, matches or writes: the registry reads the file, the
 * preview builder describes it, ImportCorrectionGrid persists it. What is left
 * is validation, authorisation and choosing what to render — which is all a
 * controller should ever be doing in this codebase.
 *
 * The whole group sits behind `module:correction_grid_import`, so a Base
 * organization cannot reach any of it, including by typing a URL. Hiding the
 * button is presentation; this is the access control (§7).
 */
class CorrectionImportController extends Controller
{
    public function __construct(
        protected CorrectionGridParserRegistry $registry,
        protected CorrectionImportTempStorage $storage,
        protected BuildImportPreview $preview,
        protected ImportCorrectionGrid $importer,
        protected RecanonicaliseImport $recanonicalise,
        protected ResolveLapisGrid $lapisGrid,
        protected DiscardCorrectionImport $discard,
    ) {}

    /**
     * Step 1: which class, which source, which file.
     */
    public function create(): Response
    {
        Gate::authorize('create', CorrectionImport::class);

        return Inertia::render('imports/correction/Create', [
            'classes' => $this->classes(),
            // Built from the parsers actually registered, so the list can never
            // offer a source that does not work (§11 of the foundation brief).
            'sources' => $this->registry->descriptors(),
            'accepted_extensions' => $this->registry->acceptedExtensions(),
        ]);
    }

    /**
     * Reads the file into a canonical grid and stores the session. Deliberately
     * writes nothing academic: at this point the teacher has only asked "what is
     * in this file?".
     */
    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('create', CorrectionImport::class);

        $extensions = $this->registry->acceptedExtensions();

        $data = $request->validate([
            'class_id' => ['required', 'integer', new BelongsToCurrentOrganizationSchoolClass],
            'source' => ['required', 'string', 'in:'.implode(',', array_map(
                fn (CorrectionGridSource $source): string => $source->value,
                $this->registry->supportedSources(),
            ))],
            // Extension AND mime type, from the parsers themselves.
            //
            // `mimes:csv` alone would reject real Plickers exports: a CSV of
            // plain ASCII is detected as text/plain, not text/csv, and the rule
            // compares against the canonical type. So the extension is checked
            // as the claim and the mime type as the evidence, with the parser's
            // own list of what a CSV is allowed to look like in the wild (§24).
            // 8 MB is far past any real class's export.
            'file' => [
                'required',
                'file',
                'max:8192',
                'extensions:'.implode(',', $extensions),
                'mimetypes:'.implode(',', $this->registry->acceptedMimeTypes()),
            ],
        ]);

        // whereKey()->firstOrFail() rather than findOrFail(): find() may return a
        // collection when handed an array, and this has to be one class.
        $class = SchoolClass::query()->whereKey($data['class_id'])->firstOrFail();
        Gate::authorize('assess', $class);

        $source = CorrectionGridSource::from($data['source']);
        $parser = $this->registry->for($source);

        if ($parser === null) {
            return back()->withErrors(['source' => __('Esta origem ainda não é suportada.')]);
        }

        $upload = $request->file('file');
        $originalName = (string) $upload->getClientOriginalName();

        if (! $parser->supports($upload->getRealPath(), $originalName)) {
            return back()->withErrors(['file' => __('Este ficheiro não parece ser uma exportação de :origem.', ['origem' => $source->label()])]);
        }

        $hash = $this->storage->hash($upload->getRealPath());
        $grid = $parser->parse($upload->getRealPath(), $originalName);

        // A source that explains itself and came back with a refusal and not a
        // single student has not been «read» — it has been refused. Opening the
        // wizard on it showed «0 alunos no ficheiro», which reads as a finding
        // about the class and hides the one sentence that tells the teacher what
        // to fix. The refusal is said here, on the upload form, and nothing is
        // stored.
        if ($grid->students === [] && ! $source->needsToBeDescribed() && ($refusal = $grid->errors()[0] ?? null) !== null) {
            return back()->withErrors(['file' => $refusal->message.' '.__('Corrija este ponto no ficheiro e carregue-o de novo. A origem «:origem» também lê as notas por pergunta, mas sem os grupos e sem as cotações, que terá de indicar.', ['origem' => CorrectionGridSource::Generic->label()])]);
        }

        $storedPath = $this->storage->store($upload->getRealPath(), $originalName);

        // The snapshot is the whole file — names, answers, everything. If this
        // write fails, the payload must not travel into the log with the
        // exception message (WithoutLeakingTheGrid).
        $import = WithoutLeakingTheGrid::run(fn (): CorrectionImport => CorrectionImport::create([
            'class_id' => $class->getKey(),
            'source' => $source->value,
            'status' => CorrectionImportStatus::Parsed->value,
            'original_filename' => $originalName,
            'stored_path' => $storedPath,
            'file_sha256' => $hash,
            'file_size' => $upload->getSize(),
            'uploaded_by' => $this->user()->getKey(),
            'canonical_snapshot' => $grid->toArray(),
            'source_metadata' => $grid->sourceMetadata,
            // Which granularity a new import opens on is a property of the
            // source — Plickers states one score per student, Intuitivo states
            // the test's sections — and it is stated on the source itself so
            // nothing else branches on a provider. The teacher changes it in one
            // click; this only decides where they start (§16).
            'mapping_snapshot' => (new ImportMapping(resultMode: $source->defaultResultMode()))->toArray(),
        ]), 'ao guardar a análise do ficheiro');

        // A grid Lapispro produced arrives already answered: which evaluation,
        // which question in which column, which student on which row. Checked
        // against the database here — never taken on the file's word — and if
        // any of it fails the import stays open on the ordinary questions (§6).
        $this->lapisGrid->for($import);

        return to_route('correction-imports.edit', $import->fresh());
    }

    /**
     * Steps 2 to 4, all reading from the same preview so the teacher never sees
     * one screen say ready and another say otherwise.
     */
    public function edit(CorrectionImport $import): Response|RedirectResponse
    {
        Gate::authorize('view', $import);

        // A session that has ended is not a wizard any more. A confirmed one
        // belongs to its instrument, and the grid is what the teacher actually
        // wanted; a cancelled one has no file and no future, so it goes back to
        // step 1 rather than rendering a preview of something discarded.
        if ($import->status === CorrectionImportStatus::Imported && $import->instrument_id !== null) {
            return to_route('instruments.show', $import->instrument);
        }

        if ($import->status->isFinal()) {
            return to_route('correction-imports.create')
                ->with('success', __('Essa importação já não está ativa.'));
        }

        // camelCase keys, like every other page: Vue matches prop names exactly,
        // and `import` in particular cannot be one — it is a reserved word in a
        // template expression and the build fails on it.
        return Inertia::render('imports/correction/Wizard', [
            'correctionImport' => [
                'ulid' => $import->ulid,
                'status' => $import->status->value,
                'statusLabel' => $import->status->label(),
                'originalFilename' => $import->original_filename,
                'class' => ['id' => $import->class_id, 'label' => $import->schoolClass->label],
            ],
            'preview' => $this->preview->for($import),
            'conflicts' => $this->preview->conflicts($import),
            'duplicateOfEarlierImport' => $this->seenBefore($import),
            'catalogue' => $this->catalogue($import),
            // Null for every source that explains itself. Present only for a
            // sheet the teacher has to describe, and never persisted: it carries
            // their own students' names and is rebuilt per request (§39).
            'tabular' => $this->tabular($import),
        ]);
    }

    /**
     * What the uploaded sheet looks like, for the screen that asks what it means.
     *
     * Asks the parser for a capability rather than comparing against a source
     * name, so a fourth format that also needs describing gets this for free and
     * the two that do not are never dragged through it (§7).
     *
     * @return array<string, mixed>|null
     */
    protected function tabular(CorrectionImport $import): ?array
    {
        $parser = $this->registry->for($import->source);

        if (! $parser instanceof MappedCorrectionGridParser) {
            return null;
        }

        $path = $import->stored_path;

        if ($path === null || ! $this->storage->exists($path)) {
            // The upload is gone — pruned, or cancelled elsewhere. The grid
            // already understood stays on screen; only re-describing is closed.
            return ['readable' => false, 'message' => __('O ficheiro carregado já não está disponível. Recomece a importação para alterar a estrutura da folha.')];
        }

        return $parser->describe(
            $this->storage->absolutePath($path),
            ImportMapping::fromArray($import->mapping_snapshot),
        );
    }

    /**
     * Every decision the teacher makes in the wizard lands here. Stored as a
     * mapping snapshot and re-described by the preview, which is what decides
     * whether the import may be confirmed.
     */
    public function update(Request $request, CorrectionImport $import): RedirectResponse
    {
        Gate::authorize('update', $import);

        $data = $request->validate([
            'mode' => ['required', 'string', 'in:'.ImportMapping::MODE_CREATE.','.ImportMapping::MODE_ASSOCIATE],
            'result_mode' => ['sometimes', 'string', 'in:'.implode(',', ImportMapping::resultModes())],
            'instrument_id' => ['nullable', 'integer'],
            'students' => ['array'],
            'items' => ['array'],
            'points' => ['array'],
            'domains' => ['array'],
            'overall_domains' => ['array'],
            'overall_item_id' => ['nullable', 'integer'],
            'group_domains' => ['array'],
            'conflicts' => ['array'],
            'instrument' => ['array'],
            // What the teacher said their own sheet means. Shape-checked here
            // and value-checked in TabularMapping, which drops anything that is
            // not a column letter or a row number rather than carrying it
            // forward to fail somewhere with no idea what it is looking at.
            'table' => ['array'],
        ]);

        $stored = ImportMapping::fromArray($import->mapping_snapshot);

        $mapping = new ImportMapping(
            mode: $data['mode'],
            // Only an element of this import's class: one of another class is never stored, so the preview never
            // reads its date or its states to decide who is paired (the confirmation already refused it).
            instrumentId: $this->sanitiseInstrument($data['instrument_id'] ?? null, $import),
            students: $this->sanitiseStudents($data['students'] ?? [], $import),
            items: $this->sanitiseItems($data['items'] ?? [], $import),
            points: array_map(fn ($value): string => (string) $value, $data['points'] ?? []),
            domains: $this->sanitiseDomains($data['domains'] ?? []),
            conflicts: array_map(fn ($value): string => (string) $value, $data['conflicts'] ?? []),
            instrumentAttributes: $data['instrument'] ?? [],
            // A request that says nothing about the result mode is not asking to
            // change it. Whatever this import already decided stands — which is
            // also what keeps a mapping stored before the simple mode existed
            // from silently becoming a different kind of import.
            resultMode: $data['result_mode'] ?? $stored->resultMode,
            overallDomains: $this->sanitiseAllocations($data['overall_domains'] ?? []),
            overallItemId: $this->sanitiseOverallItem($data['overall_item_id'] ?? null, $import),
            groupDomains: $this->sanitiseDomains($data['group_domains'] ?? []),
            table: TabularMapping::fromArray(is_array($data['table'] ?? null) ? $data['table'] : $stored->table->toArray()),
        );

        // Under the same lock as the cancel and the confirmation, re-checked:
        // a PATCH that loses the race to a cancel must not write the students
        // back into a discarded import, nor bring it back to «ready» (S6).
        $stillOpen = DB::transaction(function () use ($import, $mapping): bool {
            $locked = CorrectionImport::query()->whereKey($import->getKey())->lockForUpdate()->first();

            if ($locked === null || ! $locked->status->isOpen()) {
                return false;
            }

            $locked->forceFill([
                'mapping_snapshot' => $mapping->toArray(),
                'instrument_id' => $mapping->createsInstrument() ? null : $mapping->instrumentId,
            ])->save();

            // A sheet whose meaning is the teacher's to state is re-read here, so
            // that the grid the preview describes is the grid these decisions imply.
            // Does nothing for a source that explained itself.
            $this->recanonicalise->for($locked);

            // Readiness is the preview's answer, never the interface's — the button
            // and the door have to agree.
            $preview = $this->preview->for($locked->fresh());

            $locked->forceFill([
                'status' => $preview['can_confirm'] ? CorrectionImportStatus::Ready : CorrectionImportStatus::NeedsMapping,
            ])->save();

            return true;
        });

        if (! $stillOpen) {
            return to_route('correction-imports.create')
                ->with('success', __('Essa importação já não está ativa.'));
        }

        return back();
    }

    public function confirm(Request $request, CorrectionImport $import): RedirectResponse
    {
        Gate::authorize('confirm', $import);

        // The teacher's express confirmation that rows of students who no
        // longer attend are left out (E09). Absent means «not confirmed»; when
        // sent it must be an acceptance, never a quiet default.
        $request->validate(['skip_blocked_students' => ['sometimes', 'accepted']], [
            'skip_blocked_students.accepted' => 'Confirme que estas linhas ficam de fora da importação.',
        ]);

        try {
            $instrument = $this->importer->confirm($import, $this->user(), $request->boolean('skip_blocked_students'));
        } catch (CorrectionImportException|EnrollmentNotAcceptingAssessmentsException|ScoreExceedsMaximumException $exception) {
            // A mark outside its question's range (above the cotação, or negative outside a
            // deduction) refuses the whole import — RecordScores is the last line of defence —
            // and the teacher is told which question, instead of an error page.
            return back()->withErrors(['confirm' => $exception->getMessage()]);
        }

        // Straight to the normal correction grid: the point of the whole feature
        // is that the marks land where the teacher already works, and the
        // message says plainly that reviewing comes before concluding (§28).
        Inertia::flash('toast', ['type' => 'success', 'message' => $this->resultMessage($import->refresh())]);

        return to_route('instruments.show', $instrument);
    }

    /**
     * What the import did, including what it left out and why: nothing is
     * dropped silently.
     */
    protected function resultMessage(CorrectionImport $import): string
    {
        $message = __('Importação concluída. Reveja a correção antes de a concluir.');
        $leftOut = (int) ($import->summary['students_left_out'] ?? 0);

        if ($leftOut === 0) {
            return $message;
        }

        $inFile = (int) ($import->summary['students_in_file'] ?? 0);
        $imported = (int) ($import->summary['students_imported'] ?? 0);
        $noExitDate = (int) ($import->summary['students_left_out_no_exit_date'] ?? 0);
        $afterExit = (int) ($import->summary['students_left_out_applied_after_exit'] ?? 0);

        $reasons = array_values(array_filter([
            $noExitDate > 0 ? 'sem data de saída registada: '.$noExitDate : null,
            $afterExit > 0 ? 'elemento aplicado depois da saída: '.$afterExit : null,
        ]));

        return $message.' '.__('Alunos identificados no ficheiro: :inFile; importados: :imported; excluídos: :count, porque já não frequentam a turma (:reasons).', [
            'inFile' => $inFile,
            'imported' => $imported,
            'count' => $leftOut,
            'reasons' => implode('; ', $reasons),
        ]);
    }

    /**
     * Discards a session the teacher decided against.
     *
     * Only the conversation goes: the uploaded file is deleted and the session
     * is marked cancelled. Nothing academic is touched, because a session that
     * was never confirmed produced nothing academic — and the policy refuses
     * this entirely once the import has been written, where the instrument's own
     * rules take over (§6).
     *
     * Straight back to step 1, not to Avaliações: a teacher cancelling an import
     * is almost always about to try another file, and sending them to a list
     * they did not ask for makes them find their way back.
     */
    public function destroy(CorrectionImport $import): RedirectResponse
    {
        Gate::authorize('delete', $import);

        // One door with the prune: what the file said about the students goes,
        // under a lock that a confirmation racing this request wins (S6).
        $outcome = $this->discard->discard($import);

        if ($outcome === null) {
            return to_route('correction-imports.create')
                ->with('success', __('Essa importação já não está ativa.'));
        }

        // The pointer goes only if the file did; the hourly prune retries it.
        // The message says exactly which happened.
        return to_route('correction-imports.create')->with('success', $outcome->fileRemoved
            ? __('Importação cancelada. O ficheiro e os dados dos alunos foram descartados.')
            : __('Importação cancelada. Os dados dos alunos foram descartados; o ficheiro carregado será removido na próxima limpeza automática.'));
    }

    /**
     * An enrolment id the teacher sends has to belong to THIS import's class.
     * Anything else is dropped rather than trusted — a request is not a source
     * of truth about who is in a class.
     *
     * @param  array<string, mixed>  $students
     * @return array<string, int|null>
     */
    protected function sanitiseStudents(array $students, CorrectionImport $import): array
    {
        $allowed = $import->schoolClass->enrollments()->pluck('id')->flip();

        $clean = [];
        $used = [];

        foreach ($students as $sourceKey => $enrollmentId) {
            if ($enrollmentId === null || $enrollmentId === '') {
                // An explicit decision to leave the row out. Kept, because it is
                // exactly what distinguishes "ignored" from "not yet decided".
                $clean[(string) $sourceKey] = null;

                continue;
            }

            $enrollmentId = (int) $enrollmentId;

            if (! $allowed->has($enrollmentId)) {
                continue;
            }

            // One student cannot be two rows of the same file. Whichever row
            // claimed them first keeps them; the second is dropped back to
            // undecided rather than silently overwriting — two source rows
            // pointing at one student means one of them is somebody else, and
            // the teacher has to say which (§7). Enforced here and not only in
            // the interface, because a request is not to be trusted about it.
            if (isset($used[$enrollmentId])) {
                continue;
            }

            $used[$enrollmentId] = true;
            $clean[(string) $sourceKey] = $enrollmentId;
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $items
     * @return array<string, int>
     */
    protected function sanitiseItems(array $items, CorrectionImport $import): array
    {
        $allowed = $import->schoolClass->instruments()
            ->with('items:id,instrument_id')
            ->get()
            ->flatMap(fn ($instrument) => $instrument->items->pluck('id'))
            ->flip();

        $clean = [];

        foreach ($items as $sourceKey => $itemId) {
            if ($itemId !== null && $itemId !== '' && $allowed->has((int) $itemId)) {
                $clean[(string) $sourceKey] = (int) $itemId;
            }
        }

        return $clean;
    }

    /**
     * @param  array<string, mixed>  $domains
     * @return array<string, list<array{domain_id: int, allocation_percent: string}>>
     */
    protected function sanitiseDomains(array $domains): array
    {
        $clean = [];

        foreach ($domains as $sourceKey => $allocations) {
            if (! is_array($allocations)) {
                continue;
            }

            $rows = $this->sanitiseAllocations($allocations);

            if ($rows !== []) {
                $clean[(string) $sourceKey] = $rows;
            }
        }

        return $clean;
    }

    /**
     * Domain allocations, with anything that is not a real domain dropped.
     *
     * @param  array<int|string, mixed>  $allocations
     * @return list<array{domain_id: int, allocation_percent: string}>
     */
    protected function sanitiseAllocations(array $allocations): array
    {
        $allowed = Domain::query()->pluck('id')->flip();

        $rows = [];

        foreach ($allocations as $allocation) {
            if (! is_array($allocation)) {
                continue;
            }

            $domainId = (int) ($allocation['domain_id'] ?? 0);

            if ($allowed->has($domainId)) {
                $rows[] = [
                    'domain_id' => $domainId,
                    'allocation_percent' => (string) ($allocation['allocation_percent'] ?? '100'),
                ];
            }
        }

        return $rows;
    }

    /**
     * The question a global result is aimed at has to be one of this class's
     * own. Same rule as every other id in this controller: a request is not a
     * source of truth about what belongs to whom.
     */
    protected function sanitiseInstrument(mixed $instrumentId, CorrectionImport $import): ?int
    {
        if ($instrumentId === null || $instrumentId === '') {
            return null;
        }

        return $import->schoolClass->instruments()->whereKey((int) $instrumentId)->exists() ? (int) $instrumentId : null;
    }

    protected function sanitiseOverallItem(mixed $itemId, CorrectionImport $import): ?int
    {
        if ($itemId === null || $itemId === '') {
            return null;
        }

        $allowed = $import->schoolClass->instruments()
            ->with('items:id,instrument_id')
            ->get()
            ->flatMap(fn ($instrument) => $instrument->items->pluck('id'))
            ->flip();

        return $allowed->has((int) $itemId) ? (int) $itemId : null;
    }

    /**
     * Whether this exact file has been through here before. A warning, never a
     * refusal: re-importing a corrected export is a legitimate thing to do (§30).
     */
    protected function seenBefore(CorrectionImport $import): bool
    {
        if ($import->file_sha256 === null) {
            return false;
        }

        return CorrectionImport::query()
            ->where('file_sha256', $import->file_sha256)
            ->whereKeyNot($import->getKey())
            ->where('status', CorrectionImportStatus::Imported)
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    protected function catalogue(CorrectionImport $import): array
    {
        return [
            // The same catalogues the manual instrument form uses. Duplicating
            // them here would be a second place for them to drift.
            'instrument_types' => InstrumentType::query()->orderBy('name')->get(['id', 'code', 'name']),
            'domains' => Domain::query()->orderBy('name')->get(['id', 'name']),
            // The periods of THIS import's class, with their dates.
            //
            // They were missing entirely, and their absence is the whole reason
            // the «Guardar e continuar» button could not be pressed: the
            // instrument needs an academic_period_id, the wizard offered no way
            // to state one, and the readiness rule quite correctly refused. The
            // dates travel too, so the interface can work the period out from
            // the date of application instead of asking a question the teacher
            // has already answered.
            'periods' => $this->periods($import),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function periods(CorrectionImport $import): array
    {
        $periods = $import->schoolClass->academicYear->periods()->orderBy('sequence')->get();

        $rows = [];

        foreach ($periods as $period) {
            $rows[] = [
                'id' => (int) $period->getKey(),
                'label' => $period->label,
                'starts_on' => $period->starts_on->toDateString(),
                'ends_on' => $period->ends_on->toDateString(),
            ];
        }

        return $rows;
    }

    /**
     * The teacher's own classes, with the periods a new instrument could belong
     * to — the same "only my classes" rule the rest of the app keeps (§23).
     *
     * @return list<array<string, mixed>>
     */
    protected function classes(): array
    {
        // Importar correções é avaliar: só as turmas onde se pode, nunca as observadas nem as arquivadas.
        $classes = SchoolClass::query()
            ->writtenBy($this->user())->inSchool()
            ->notArchived()
            ->with(['subject', 'academicYear.periods'])
            ->orderByDesc('created_at')
            ->get();

        $rows = [];

        foreach ($classes as $class) {
            $periods = [];

            foreach ($class->academicYear->periods as $period) {
                $periods[] = ['id' => (int) $period->id, 'label' => $period->label];
            }

            $rows[] = [
                'id' => (int) $class->getKey(),
                'ulid' => $class->ulid,
                'label' => $class->label,
                'subject' => $class->subject->name,
                'periods' => $periods,
            ];
        }

        return $rows;
    }

    protected function user(): User
    {
        /** @var User $user */
        $user = request()->user();

        return $user;
    }
}
