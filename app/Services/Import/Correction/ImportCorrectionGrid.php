<?php

namespace App\Services\Import\Correction;

use App\Domain\Assessment\Bc;
use App\Domain\Import\Correction\CanonicalCorrectionGrid;
use App\Domain\Import\Correction\CanonicalGroup;
use App\Domain\Import\Correction\CanonicalItem;
use App\Domain\Import\Correction\GroupResultItem;
use App\Domain\Import\Correction\ImportMapping;
use App\Domain\Import\Correction\OverallResultItem;
use App\Domain\Import\Correction\OverallSourceScale;
use App\Models\CorrectionImport;
use App\Models\CorrectionImportStatus;
use App\Models\Instrument;
use App\Models\InstrumentStatus;
use App\Models\ResultState;
use App\Models\ScoreRefusal;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\InstrumentEligibility;
use App\Services\Assessment\RecordScores;
use App\Services\Audit\AuditLog;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\CorrectionImportException;
use App\Support\Import\CorrectionImportTempStorage;
use App\Support\Import\WithoutLeakingTheGrid;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The single door through which an imported grid becomes assessment data.
 *
 * Everything before this is a conversation: a file, a reading of it, decisions
 * the teacher made in the wizard. Nothing academic exists until this runs, and
 * when it does it runs once, inside one transaction, through the same services
 * the manual path uses — InstrumentBuilder for structure, RecordScores for
 * marks. There is deliberately no second set of rules for imported data: an
 * import that could write a mark the grid would have refused is an import that
 * has quietly forked the assessment model.
 *
 * It writes one of two shapes, and never a blend of them (§8). In the ordinary
 * mode it takes the classification the platform already produced and records it
 * as a single result — the shape §4.2 of the domain model reserves for anything
 * assessed directly rather than question by question. In the detailed mode it
 * records the correction question by question, against cotações the teacher
 * decided here. Which one applies is a decision stored in the mapping, not a
 * guess made at write time.
 *
 * Four refusals are load-bearing:
 *
 *  - It writes no mark for a cell the source did not judge. A «-» in Plickers
 *    means nobody answered; it is not a zero and it is certainly not an
 *    absence, which is an event a teacher records rather than something a
 *    parser infers (§25, §26 of the brief; §68/§69 of the design).
 *  - It never completes a correction. Even a grid arriving 100% filled stays
 *    «em correção», because declaring a correction finished is the teacher's
 *    decision and always has been (§3.3).
 *  - It never overwrites a mark silently. A cell that already has a different
 *    value is a conflict the teacher resolves, not a race the file wins.
 *  - It refuses to run twice. Status is re-read under a lock inside the
 *    transaction, so a double submit or an HTTP retry finds the import already
 *    imported and stops.
 */
class ImportCorrectionGrid
{
    /** Width of `instrument_items.code`. */
    protected const ITEM_CODE_MAX_LENGTH = 16;

    /**
     * Cells the file has a mark for and the grid already holds a STATE for —
     * «ausente», «dispensado», «não aplicável» — kept as the teacher left them.
     * Filled by cells(), read by statesKeptBy().
     *
     * @var list<array{enrollment_id: int, instrument_item_id: int, result_state: string}>
     */
    protected array $keptStates = [];

    public function __construct(
        protected InstrumentBuilder $builder,
        protected RecordScores $recordScores,
        protected CorrectionImportTempStorage $storage,
        protected Entitlements $entitlements,
        protected AuditLog $audit,
        protected FindBlockedStudents $blockedStudents,
    ) {}

    /**
     * Applies a fully decided import. Returns the instrument the marks landed on.
     *
     * Rows of students who no longer attend, for an instrument not provably
     * older than their exit, are never written (E09). They are not a reason to
     * refuse the whole file either: without `$skipBlockedStudents` (the
     * teacher's express confirmation) the import is refused naming how many
     * rows are blocked; with it the others are imported and the blocked ones
     * are counted in the summary and the audit trail, never dropped silently.
     * RecordScores stays the last line of defence.
     */
    public function confirm(CorrectionImport $import, User $teacher, bool $skipBlockedStudents = false): Instrument
    {
        if (! $this->entitlements->allowsFor($import->schoolClass->organization, 'correction_grid_import')) {
            throw CorrectionImportException::notEntitled();
        }

        $grid = $this->grid($import);
        $mapping = ImportMapping::fromArray($import->mapping_snapshot);

        $this->guard($import, $grid, $mapping);

        return DB::transaction(function () use ($import, $grid, $mapping, $teacher, $skipBlockedStudents): Instrument {
            // Re-read under a lock, inside the transaction. Two tabs, a double
            // click and an HTTP retry all look identical from here, and all
            // three have to lose (§9).
            $locked = CorrectionImport::query()
                ->whereKey($import->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === CorrectionImportStatus::Imported) {
                throw CorrectionImportException::alreadyImported();
            }

            if (! $locked->status->canBeConfirmed()) {
                throw CorrectionImportException::notReady();
            }

            $instrument = $mapping->createsInstrument()
                ? $this->createInstrument($import, $grid, $mapping)
                : $this->existingInstrument($import, $mapping);

            if ($mapping->createsInstrument()) {
                // The same event the manual form records (§22.4), written inside
                // the transaction so a failed import leaves no trace of it. Ids
                // only: no title, no file name, nothing the grid said.
                $this->audit->record(
                    'instrument.created',
                    $instrument,
                    $teacher,
                    "Elemento de avaliação criado por importação de grelha — {$import->schoolClass->label}.",
                    [
                        'class_id' => $import->class_id,
                        'instrument_id' => $instrument->id,
                        'source' => 'correction_import',
                    ],
                );
            }

            $blocked = $this->blockedStudents->for($this->matchedEnrollments($grid, $mapping), $instrument->applied_on);

            // Checked inside the transaction so the refusal rolls back the
            // instrument created above: nothing is written without the
            // teacher's express confirmation.
            if ($blocked !== [] && ! $skipBlockedStudents) {
                throw ValidationException::withMessages([
                    'skip_blocked_students' => count($blocked) === 1
                        ? __('Uma linha não pode ser importada porque o aluno já não frequenta a turma. Confirme que a deixa de fora, ou registe a data de saída ou uma autorização excecional na página da turma.')
                        : __(':count linhas não podem ser importadas porque os alunos já não frequentam a turma. Confirme que as deixa de fora, ou registe a data de saída ou uma autorização excecional na página da turma.', ['count' => count($blocked)]),
                ]);
            }

            $blockedEnrollmentIds = array_column($blocked, 'enrollment_id');

            $cells = array_values(array_filter(
                $this->cells($grid, $mapping, $instrument),
                fn (array $cell): bool => ! in_array($cell['enrollment_id'], $blockedEnrollmentIds, true),
            ));

            if ($blocked !== []) {
                // Counts only: no name and nothing the file said (§26).
                $this->audit->record(
                    'correction_import.students_left_out',
                    $instrument,
                    $teacher,
                    'Importação de grelha: linhas de alunos que já não frequentam a turma ficaram de fora.',
                    [
                        'class_id' => $import->class_id,
                        'instrument_id' => $instrument->id,
                        'rows_left_out' => count($blocked),
                        'no_exit_date' => count(array_filter($blocked, fn (array $row): bool => $row['reason'] === ScoreRefusal::NoExitDate->value)),
                        'applied_after_exit' => count(array_filter($blocked, fn (array $row): bool => $row['reason'] === ScoreRefusal::AppliedAfterExit->value)),
                    ],
                );
            }

            if ($cells !== []) {
                // RecordScores repeats the rule as the last line of defence (E09).
                $this->recordScores->save($instrument, $cells, $teacher);
            }

            // The provenance still carries every response; a failure here must
            // not put it in the log with the exception message.
            WithoutLeakingTheGrid::run(fn () => $locked->forceFill([
                'instrument_id' => $instrument->getKey(),
                'status' => CorrectionImportStatus::Imported,
                'confirmed_by' => $teacher->getKey(),
                'confirmed_at' => now(),
                // The file goes; what it said stays, minimised (§10).
                'canonical_snapshot' => $this->provenance($grid, $mapping),
                'stored_path' => null,
                'summary' => $this->summary($grid, $mapping, $cells, $blocked),
            ])->save(), 'ao confirmar a importação');

            // Outside nothing: the file is deleted only once the write that
            // makes it redundant has been decided. If the transaction rolls
            // back after this, the row still points at no file — which is the
            // safe direction to fail in.
            $this->storage->delete($import->stored_path);

            return $instrument;
        });
    }

    /**
     * The cells this import would leave as the teacher recorded them, because
     * the grid holds a state there and the file holds a mark — computed by the
     * very rule the confirmation applies, so the preview can say it before the
     * teacher confirms. Writes nothing.
     *
     * @return list<array{enrollment_id: int, instrument_item_id: int, result_state: string}>
     */
    public function statesKeptBy(CorrectionImport $import): array
    {
        $mapping = ImportMapping::fromArray($import->mapping_snapshot);

        // A new instrument holds no state to keep; results per section can only
        // create one (guardGroups refuses the rest).
        if ($mapping->createsInstrument() || $mapping->instrumentId === null || $mapping->importsGroupResults()) {
            return [];
        }

        $instrument = $import->schoolClass->instruments()->find($mapping->instrumentId);
        $snapshot = $import->canonical_snapshot;

        if ($instrument === null || ! is_array($snapshot)) {
            return [];
        }

        $grid = CanonicalCorrectionGridSnapshot::rehydrate($snapshot);
        $this->cells($grid, $mapping, $instrument);

        // Rows of students who no longer attend are left out for a reason of
        // their own (E09) — the same filter confirm() applies.
        $blocked = array_column($this->blockedStudents->for($this->matchedEnrollments($grid, $mapping), $instrument->applied_on), 'enrollment_id');

        return array_values(array_filter(
            $this->keptStates,
            fn (array $cell): bool => ! in_array($cell['enrollment_id'], $blocked, true),
        ));
    }

    /**
     * What was read from the file, rebuilt from the stored snapshot rather than
     * from the file itself — the file may already be gone, and the snapshot is
     * what the teacher actually reviewed.
     */
    protected function grid(CorrectionImport $import): CanonicalCorrectionGrid
    {
        $snapshot = $import->canonical_snapshot;

        // «Nothing was read» used to mean «no questions», which held while every
        // source stated its own questions. A spreadsheet imported as one result
        // per student legitimately has none — the global item is synthesised at
        // write time — and its STUDENTS are what was read. So either one counts
        // as having read something, and the mode-specific guards below decide
        // whether it is the right something.
        if (! is_array($snapshot) || (($snapshot['items'] ?? []) === [] && ($snapshot['students'] ?? []) === [])) {
            throw CorrectionImportException::nothingParsed();
        }

        return CanonicalCorrectionGridSnapshot::rehydrate($snapshot);
    }

    /**
     * Everything that must be true before a single row is written. Checked
     * before the transaction opens so a refusal writes nothing at all — the same
     * shape InstrumentBuilder and RecordScores already use.
     */
    protected function guard(CorrectionImport $import, CanonicalCorrectionGrid $grid, ImportMapping $mapping): void
    {
        if (! $import->status->canBeConfirmed()) {
            throw $import->status === CorrectionImportStatus::Imported
                ? CorrectionImportException::alreadyImported()
                : CorrectionImportException::notReady();
        }

        // A source row the teacher never looked at is not the same as one they
        // chose to leave out. The first blocks; the second does not.
        $undecided = 0;

        foreach ($grid->students as $student) {
            if (! $mapping->wasDecided($student->sourceKey)) {
                $undecided++;
            }
        }

        if ($undecided > 0) {
            throw CorrectionImportException::studentsNotDecided($undecided);
        }

        if ($mapping->importsOverallResult()) {
            $this->guardOverall($grid, $mapping);

            return;
        }

        if ($mapping->importsGroupResults()) {
            $this->guardGroups($grid, $mapping);

            return;
        }

        if ($mapping->createsInstrument()) {
            // Question by question, with no questions, would build an instrument
            // with nothing in it. This is the case `grid()` used to refuse for
            // every mode at once, kept where it is actually true.
            if ($grid->items === []) {
                throw CorrectionImportException::nothingParsed();
            }

            $withoutPoints = 0;

            foreach ($grid->items as $item) {
                if ($this->pointsFor($item, $mapping) === null) {
                    $withoutPoints++;
                }
            }

            if ($withoutPoints > 0) {
                throw CorrectionImportException::missingPoints($withoutPoints);
            }

            return;
        }

        $unmapped = 0;

        foreach ($grid->items as $item) {
            if (! isset($mapping->items[$item->sourceKey])) {
                $unmapped++;
            }
        }

        if ($unmapped > 0) {
            throw CorrectionImportException::itemsNotMapped($unmapped);
        }
    }

    /**
     * What the simple path needs, which is deliberately almost nothing.
     *
     * No cotação, no answer key, no question structure: the platform already
     * decided all of that when it produced the score. What remains is where the
     * result counts, and — when writing onto an instrument that already exists —
     * which of its questions receives it (§13).
     */
    protected function guardOverall(CanonicalCorrectionGrid $grid, ImportMapping $mapping): void
    {
        // Points out of a maximum the file does not state, or states in two
        // contradictory ways: there is no safe percentage to write, and writing
        // the points as if they were one records a classification the student
        // did not have. Refused, with the reason — never guessed (§5).
        $scale = OverallSourceScale::of($grid, $mapping);
        $refusal = $scale->refusal();

        if ($refusal !== null) {
            throw CorrectionImportException::overallScaleUnknown($refusal);
        }

        // Not one student in the file has a classification. Importing would
        // create an instrument with a column nobody is in.
        $withResult = false;

        foreach ($grid->students as $student) {
            if ($scale->percentOf($student) !== null && ! $student->answeredNothing()) {
                $withResult = true;

                break;
            }
        }

        if (! $withResult) {
            throw CorrectionImportException::noOverallResults();
        }

        if (! $mapping->createsInstrument()) {
            if ($mapping->overallItemId === null) {
                throw CorrectionImportException::overallTargetNotChosen();
            }

            return;
        }

        if ($this->effectiveCounts($mapping) && ! $mapping->overallDomainIsDecided()) {
            throw CorrectionImportException::overallDomainNotChosen();
        }
    }

    /**
     * Whether the mapping's instrument will actually count once created — the
     * raw `counts_toward_classification` attribute, overridden to false for a
     * diagnostic purpose, mirroring InstrumentEligibility and what
     * InstrumentBuilder/Instrument::booted() will end up persisting.
     */
    protected function effectiveCounts(ImportMapping $mapping): bool
    {
        if (($mapping->instrumentAttributes['purpose'] ?? null) === InstrumentEligibility::DIAGNOSTIC) {
            return false;
        }

        return (bool) ($mapping->instrumentAttributes['counts_toward_classification'] ?? false);
    }

    /**
     * What the grouped path needs: a section of the test cannot be recorded
     * without knowing what it assesses.
     *
     * Only when the instrument counts — an item with no allocation is legitimate
     * in the model (§4.3) and harmless on an instrument that never enters the
     * calculation. The same rule the overall path already follows.
     */
    protected function guardGroups(CanonicalCorrectionGrid $grid, ImportMapping $mapping): void
    {
        if (! $mapping->createsInstrument()) {
            // Writing grouped results onto an instrument somebody else built
            // would mean guessing which of its questions each group belongs to.
            throw CorrectionImportException::groupsNeedANewInstrument();
        }

        if ($grid->groups === []) {
            throw CorrectionImportException::noGroupsInSource();
        }

        if (! $this->effectiveCounts($mapping)) {
            return;
        }

        $withoutDomain = 0;

        foreach ($grid->groups as $group) {
            if ($mapping->domainsForGroup($group->sourceKey) === []) {
                $withoutDomain++;
            }
        }

        if ($withoutDomain > 0) {
            throw CorrectionImportException::groupsWithoutDomain($withoutDomain);
        }
    }

    /**
     * The teacher's cotação, or the source's own if it ever states one. Never a
     * default: a question with no declared worth has not been decided, and the
     * guard above refuses rather than assuming a value (§3).
     */
    protected function pointsFor(CanonicalItem $item, ImportMapping $mapping): ?string
    {
        $chosen = $mapping->points[$item->sourceKey] ?? null;

        if (is_string($chosen) && $chosen !== '' && is_numeric($chosen)) {
            return $chosen;
        }

        return $item->pointsPossible;
    }

    /**
     * Builds the instrument through InstrumentBuilder, exactly as the manual
     * form does. Not a shortcut around it: the builder is where the structural
     * invariants live, and an import that bypassed them would be the second
     * place those rules exist.
     */
    protected function createInstrument(CorrectionImport $import, CanonicalCorrectionGrid $grid, ImportMapping $mapping): Instrument
    {
        $attributes = $mapping->instrumentAttributes;

        $items = match (true) {
            $mapping->importsOverallResult() => $this->overallItem($mapping),
            $mapping->importsGroupResults() => $this->groupItems($grid, $mapping),
            default => $this->perQuestionItems($grid, $mapping),
        };

        return $this->builder->create($import->schoolClass, [
            'academic_period_id' => (int) ($attributes['academic_period_id'] ?? 0),
            'instrument_type_id' => (int) ($attributes['instrument_type_id'] ?? 0),
            'title' => (string) ($attributes['title'] ?? ''),
            'applied_on' => (string) ($attributes['applied_on'] ?? ''),
            // Marks arrive with it, so it starts where a half-marked instrument
            // belongs — and never at Completed (§29).
            'status' => InstrumentStatus::InCorrection->value,
            'counts_toward_classification' => (bool) ($attributes['counts_toward_classification'] ?? false),
            'purpose' => (string) ($attributes['purpose'] ?? 'formative'),
            // A global result is a result out of a hundred, and the total says
            // so rather than being left for the teacher to reconcile.
            'total_points' => match (true) {
                $mapping->importsOverallResult() => OverallResultItem::POINTS_POSSIBLE,
                // The sum of what the sections are worth, so the declared total
                // and the items cannot disagree.
                $mapping->importsGroupResults() => $this->sumOf($items),
                default => $attributes['total_points'] ?? null,
            },
        ], $items, $mapping->resultMode === ImportMapping::RESULT_PER_QUESTION
            ? $this->instrumentGroups($grid)
            : []);
    }

    /**
     * One synthetic item per section of the test.
     *
     * «Tudo é um item» (domain model §4.2) is not bent here — a group result IS
     * an item, worth what its questions add up to, allocated to the domain the
     * teacher chose. No parallel table of domain scores, and the engine sees the
     * shape it always sees.
     *
     * @return list<array{code: string, label: string, points_possible: float, group_index: int, domains: list<array{domain_id: int, allocation_percent: float}>}>
     */
    protected function groupItems(CanonicalCorrectionGrid $grid, ImportMapping $mapping): array
    {
        $items = [];

        foreach ($grid->groups as $index => $group) {
            $items[] = [
                'code' => GroupResultItem::codeFor($index),
                // The source's own name for the section, kept as the label so
                // the teacher recognises the column. It is a name, never a
                // domain (§4).
                'label' => $group->label ?? GroupResultItem::codeFor($index),
                'points_possible' => (float) $this->groupMaximum($grid, $group->sourceKey),
                // One implicit section: the grouped mode already IS the
                // structure, and a second layer of grouping would show the
                // teacher the same thing twice.
                'group_index' => 0,
                'domains' => array_map(
                    fn (array $allocation): array => [
                        'domain_id' => (int) $allocation['domain_id'],
                        'allocation_percent' => (float) $allocation['allocation_percent'],
                    ],
                    $mapping->domainsForGroup($group->sourceKey),
                ),
            ];
        }

        return $items;
    }

    /**
     * What a section is worth: the sum of its questions' cotações, exactly as
     * the source declares them. Never a share of the total, never inferred.
     */
    protected function groupMaximum(CanonicalCorrectionGrid $grid, string $groupSourceKey): string
    {
        $total = '0';

        foreach ($grid->items as $item) {
            if ($item->groupSourceKey === $groupSourceKey && $item->pointsPossible !== null) {
                $total = Bc::add($total, Bc::of($item->pointsPossible));
            }
        }

        return GroupResultItem::points($total);
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    protected function sumOf(array $items): string
    {
        $total = '0';

        foreach ($items as $item) {
            $total = Bc::add($total, Bc::of((string) $item['points_possible']));
        }

        return GroupResultItem::points($total);
    }

    /**
     * The whole structure of a simple import: one item, worth a hundred, in the
     * domain the teacher chose. Exactly the shape §4.2 of the domain model
     * already prescribes for anything assessed directly rather than question by
     * question.
     *
     * @return list<array{code: string, label: string, points_possible: float, group_index: int, domains: list<array{domain_id: int, allocation_percent: float}>}>
     */
    protected function overallItem(ImportMapping $mapping): array
    {
        return [[
            'code' => OverallResultItem::CODE,
            'label' => OverallResultItem::LABEL,
            'points_possible' => (float) OverallResultItem::POINTS_POSSIBLE,
            'group_index' => 0,
            'domains' => array_map(
                fn (array $allocation): array => [
                    'domain_id' => (int) $allocation['domain_id'],
                    'allocation_percent' => (float) $allocation['allocation_percent'],
                ],
                $mapping->overallDomains,
            ),
        ]];
    }

    /**
     * @return list<array{code: string, label: string|null, points_possible: float, group_index: int, domains: list<array{domain_id: int, allocation_percent: float}>}>
     */
    protected function perQuestionItems(CanonicalCorrectionGrid $grid, ImportMapping $mapping): array
    {
        $groupIndexes = $this->groupIndexes($grid);
        $items = [];

        foreach ($grid->items as $item) {
            $items[] = [
                'code' => $this->itemCode($item),
                'label' => $item->label,
                'points_possible' => (float) $this->pointsFor($item, $mapping),
                // The source's own sections, when it has any. A source without
                // structure (Plickers) yields one implicit group, and a «Grupo 1»
                // the teacher never made would be an invention (§13).
                'group_index' => $groupIndexes[$item->groupSourceKey ?? ''] ?? 0,
                'domains' => array_map(
                    fn (array $allocation): array => [
                        'domain_id' => (int) $allocation['domain_id'],
                        'allocation_percent' => (float) $allocation['allocation_percent'],
                    ],
                    $mapping->domains[$item->sourceKey] ?? [],
                ),
            ];
        }

        return $items;
    }

    /**
     * The code an imported question gets in the instrument.
     *
     * `instrument_items.code` is a short code (16 characters), not a title. A
     * source can hand over a long header as the code — Intuitivo does for a
     * section made of a single column («GRUPO V - Expressão escrita») — and
     * letting it through is a 500 at the very last step. The full text is
     * never lost: it stays as the item's label. When it does not fit, the
     * position stands in, which is unique in the instrument.
     */
    protected function itemCode(CanonicalItem $item): string
    {
        $code = trim((string) $item->code);

        if ($code === '' || mb_strlen($code) > self::ITEM_CODE_MAX_LENGTH) {
            return 'Q'.$item->sequence;
        }

        return $code;
    }

    /**
     * The sections a detailed import needs as real InstrumentGroups.
     *
     * Not decoration: Intuitivo restarts its numbering in every section, so an
     * export has «Item 1» four times. UNIQUE(instrument_group_id, code) — which
     * is per GROUP and not per instrument precisely for this (domain model
     * §4.2) — would refuse them in one section and be right to. Keeping the
     * source's own sections is both the honest reading of the paper and what
     * makes the codes legal.
     *
     * A source that names no sections produces none, and the builder falls back
     * to the instrument's implicit group.
     *
     * @return list<array{label: string|null}>
     */
    protected function instrumentGroups(CanonicalCorrectionGrid $grid): array
    {
        $named = array_values(array_filter($grid->groups, fn (CanonicalGroup $group): bool => ! $group->isImplicit()));

        return array_map(fn (CanonicalGroup $group): array => ['label' => $group->label], $named);
    }

    /**
     * @return array<string, int> source group key => index into instrumentGroups()
     */
    protected function groupIndexes(CanonicalCorrectionGrid $grid): array
    {
        $indexes = [];
        $index = 0;

        foreach ($grid->groups as $group) {
            if (! $group->isImplicit()) {
                $indexes[$group->sourceKey] = $index++;
            }
        }

        return $indexes;
    }

    /**
     * Resolves the instrument the teacher chose, and refuses the states where
     * writing would be wrong — a finished correction, a published one, a
     * cancelled one. Reopening is explicit and is never done here (§22).
     */
    protected function existingInstrument(CorrectionImport $import, ImportMapping $mapping): Instrument
    {
        if ($mapping->instrumentId === null) {
            throw CorrectionImportException::instrumentNotChosen();
        }

        // Locked here, at the start of the import transaction: the cotações and
        // the state read below and by RecordScores are the ones the import
        // writes against — under REPEATABLE READ a plain read taken before
        // RecordScores' own lock could be stale (R7, T7).
        $instrument = Instrument::query()->whereKey($mapping->instrumentId)->lockForUpdate()->first();

        if ($instrument === null || $instrument->class_id !== $import->class_id) {
            throw CorrectionImportException::instrumentNotInClass();
        }

        if (! in_array($instrument->status, [InstrumentStatus::Prepared, InstrumentStatus::InCorrection], true)) {
            throw CorrectionImportException::instrumentNotEligible($instrument->status->label());
        }

        return $instrument;
    }

    /**
     * Turns judged responses into grid cells.
     *
     * Only cells the source actually judged produce a mark. Everything else —
     * an unanswered question, a student who took no part — is simply not sent,
     * so it stays exactly as unassessed as it was. Omitting is the whole
     * mechanism: RecordScores would delete a row for a `pending` cell, and
     * deleting a mark the teacher had already entered is not this feature's
     * business.
     *
     * @return list<array{enrollment_id: int, instrument_item_id: int, result_state: string, points_earned: float|null, lock_version: int}>
     */
    protected function cells(CanonicalCorrectionGrid $grid, ImportMapping $mapping, Instrument $instrument): array
    {
        $this->keptStates = [];

        if ($mapping->importsOverallResult()) {
            return $this->overallCells($grid, $mapping, $instrument);
        }

        if ($mapping->importsGroupResults()) {
            return $this->groupCells($grid, $mapping, $instrument);
        }

        $itemIds = $this->itemIds($grid, $mapping, $instrument);
        $existing = $this->existingScores($instrument);

        $cells = [];

        foreach ($grid->results as $result) {
            $enrollmentId = $mapping->enrollmentFor($result->studentSourceKey);
            $itemId = $itemIds[$result->itemSourceKey] ?? null;

            if ($enrollmentId === null || $itemId === null) {
                continue; // Row ignored by the teacher, or a question left out.
            }

            $item = $grid->item($result->itemSourceKey);

            // Nothing was judged here; nothing may be written. Two ways a source
            // can judge: by saying whether the answer was right, which needs the
            // cotação to become a mark (Plickers), or by stating the mark itself
            // (Intuitivo grades in points). A cell with neither is a blank, and a
            // blank is a question about a student rather than an answer.
            if ($item === null || ($result->isCorrect === null && $result->pointsEarned === null)) {
                continue;
            }

            $points = $this->pointsForPersistence($item, $mapping, $instrument, $itemId);

            if ($points === null) {
                continue;
            }

            $earned = $result->resolvedAgainst($points)->pointsEarned;

            if ($earned === null) {
                continue;
            }

            $current = $existing[$enrollmentId.':'.$itemId] ?? null;

            if ($current !== null && $this->keeps($current, $earned, $mapping, $enrollmentId, $itemId)) {
                continue; // Already says this, or says something else the
                // teacher did not ask to replace. Silence here means keep.
            }

            $cells[] = [
                'enrollment_id' => $enrollmentId,
                'instrument_item_id' => $itemId,
                'result_state' => ResultState::Assessed->value,
                'points_earned' => (float) $earned,
                'lock_version' => $current['lock_version'] ?? 0,
            ];
        }

        return $cells;
    }

    /**
     * One mark per student: the classification the platform already worked out.
     *
     * The questions are not consulted at all. That is the point of §8 — a
     * teacher who chose «importar a classificação global» asked for the number
     * on the export, and recomputing it from twenty answers and twenty cotações
     * would produce a different number for reasons they never asked about.
     *
     * Two rows produce nothing, and both matter:
     *  - the platform reported no score («-»): there is no classification, and
     *    an absent classification is not a zero;
     *  - the student answered nothing: their 0% is arithmetic over an empty set,
     *    not a mark they earned (§3).
     *
     * @return list<array{enrollment_id: int, instrument_item_id: int, result_state: string, points_earned: float|null, lock_version: int}>
     */
    protected function overallCells(CanonicalCorrectionGrid $grid, ImportMapping $mapping, Instrument $instrument): array
    {
        $target = $this->overallTarget($mapping, $instrument);

        if ($target === null) {
            return [];
        }

        [$itemId, $pointsPossible] = $target;

        $existing = $this->existingScores($instrument);
        $scale = OverallSourceScale::of($grid, $mapping);
        $cells = [];

        foreach ($grid->students as $student) {
            $enrollmentId = $mapping->enrollmentFor($student->sourceKey);

            if ($enrollmentId === null) {
                continue; // Row the teacher chose to leave out.
            }

            $percent = $scale->percentOf($student);

            if ($percent === null || $student->answeredNothing()) {
                continue;
            }

            $earned = OverallResultItem::earned($percent, $pointsPossible);
            $current = $existing[$enrollmentId.':'.$itemId] ?? null;

            if ($current !== null && $this->keeps($current, $earned, $mapping, $enrollmentId, $itemId)) {
                continue; // The same mark, or one nobody said to replace.
            }

            $cells[] = [
                'enrollment_id' => $enrollmentId,
                'instrument_item_id' => $itemId,
                'result_state' => ResultState::Assessed->value,
                'points_earned' => (float) $earned,
                'lock_version' => $current['lock_version'] ?? 0,
            ];
        }

        return $cells;
    }

    /**
     * One mark per student per section.
     *
     * The source states marks per question and the section total is their sum —
     * arithmetic, not inference: every cotação is declared and every mark is
     * present or explicitly absent. A section where any question has no mark
     * produces NO cell at all, so a partial sum never masquerades as a complete
     * one (§14).
     *
     * @return list<array{enrollment_id: int, instrument_item_id: int, result_state: string, points_earned: float|null, lock_version: int}>
     */
    protected function groupCells(CanonicalCorrectionGrid $grid, ImportMapping $mapping, Instrument $instrument): array
    {
        $instrument->load('items');
        $created = $instrument->items->sortBy('sequence')->values();

        // Which questions belong to which section, once.
        $questionsOf = [];

        foreach ($grid->items as $item) {
            if ($item->groupSourceKey !== null) {
                $questionsOf[$item->groupSourceKey][] = $item->sourceKey;
            }
        }

        $existing = $this->existingScores($instrument);
        $cells = [];

        foreach ($grid->students as $student) {
            $enrollmentId = $mapping->enrollmentFor($student->sourceKey);

            if ($enrollmentId === null) {
                continue;
            }

            $marks = [];

            foreach ($grid->resultsForStudent($student->sourceKey) as $result) {
                $marks[$result->itemSourceKey] = $result->pointsEarned;
            }

            foreach ($grid->groups as $index => $group) {
                $item = $created[$index] ?? null;

                if ($item === null) {
                    continue;
                }

                $earned = GroupResultItem::sum($marks, $questionsOf[$group->sourceKey] ?? []);

                if ($earned === null) {
                    continue; // Something in this section is unmarked. Not a zero.
                }

                $itemId = (int) $item->id;
                $current = $existing[$enrollmentId.':'.$itemId] ?? null;

                if ($current !== null && $this->keeps($current, $earned, $mapping, $enrollmentId, $itemId)) {
                    continue;
                }

                $cells[] = [
                    'enrollment_id' => $enrollmentId,
                    'instrument_item_id' => $itemId,
                    'result_state' => ResultState::Assessed->value,
                    'points_earned' => (float) $earned,
                    'lock_version' => $current['lock_version'] ?? 0,
                ];
            }
        }

        return $cells;
    }

    /**
     * The item the global result lands on, and what it is worth there.
     *
     * Creating: the single item just built. Associating: the one the teacher
     * picked, at the cotação the instrument already declares — so a 20-point
     * question receives 85% as 17, and nothing the teacher configured is
     * rewritten on the way past (§24).
     *
     * @return array{0: int, 1: string}|null
     */
    protected function overallTarget(ImportMapping $mapping, Instrument $instrument): ?array
    {
        if ($mapping->createsInstrument()) {
            $instrument->load('items');
            $item = $instrument->items->sortBy('sequence')->first();

            return $item === null ? null : [(int) $item->id, (string) $item->points_possible];
        }

        $item = $instrument->items->firstWhere('id', $mapping->overallItemId);

        return $item === null ? null : [(int) $item->id, (string) $item->points_possible];
    }

    /**
     * In associate mode the instrument's own cotação wins: the file has none,
     * and quietly rewriting what the teacher already configured would change
     * their assessment on the way past (§24).
     */
    protected function pointsForPersistence(CanonicalItem $item, ImportMapping $mapping, Instrument $instrument, int $itemId): ?string
    {
        if ($mapping->createsInstrument()) {
            return $this->pointsFor($item, $mapping);
        }

        $existing = $instrument->items->firstWhere('id', $itemId);

        return $existing === null ? null : (string) $existing->points_possible;
    }

    /**
     * Source question => InstrumentItem id, whichever way the instrument arrived.
     *
     * @return array<string, int>
     */
    protected function itemIds(CanonicalCorrectionGrid $grid, ImportMapping $mapping, Instrument $instrument): array
    {
        if (! $mapping->createsInstrument()) {
            return array_map(intval(...), $mapping->items);
        }

        // Freshly created: the builder wrote them in the order we handed them
        // over, so sequence lines them up. Codes deliberately do not — the same
        // code may legitimately exist twice in one instrument (§23).
        $instrument->load('items');
        $bySequence = $instrument->items->sortBy('sequence')->values();

        $map = [];

        foreach ($grid->items as $index => $item) {
            $created = $bySequence[$index] ?? null;

            if ($created !== null) {
                $map[$item->sourceKey] = (int) $created->id;
            }
        }

        return $map;
    }

    /**
     * What the grid already holds, cell by cell. `points_earned` is null for
     * every state but «avaliado» — empty is not zero (§12.4) — so it stays
     * null here instead of becoming an empty string nothing can compare.
     *
     * @return array<string, array{points_earned: string|null, result_state: string, lock_version: int}>
     */
    protected function existingScores(Instrument $instrument): array
    {
        return StudentItemScore::query()
            ->where('instrument_id', $instrument->getKey())
            ->get(['enrollment_id', 'instrument_item_id', 'result_state', 'points_earned', 'lock_version'])
            ->mapWithKeys(fn (StudentItemScore $score): array => [
                $score->enrollment_id.':'.$score->instrument_item_id => [
                    'points_earned' => $score->points_earned === null ? null : (string) $score->points_earned,
                    'result_state' => $score->result_state->value,
                    'lock_version' => (int) $score->lock_version,
                ],
            ])
            ->all();
    }

    /**
     * Whether the cell stays as the grid has it.
     *
     * A «por avaliar» row says nobody has assessed this yet — exactly what the
     * file is about to do — so it is filled like an empty cell, its
     * lock_version still guarding the write. The same mark: nothing to write.
     * A different mark: kept unless the teacher chose to import it. A STATE
     * with no mark — «ausente», «dispensado», «não aplicável» and the rest — is
     * the teacher's record of why there is no mark; the file has no opinion
     * about that, so it is always kept, and counted, so the preview can say so
     * (§12.5).
     *
     * @param  array{points_earned: string|null, result_state: string, lock_version: int}  $current
     */
    protected function keeps(array $current, string $incoming, ImportMapping $mapping, int $enrollmentId, int $itemId): bool
    {
        if ($current['result_state'] === ResultState::Pending->value) {
            return false;
        }

        if ($current['points_earned'] !== null && $this->sameMark($current['points_earned'], $incoming)) {
            return true;
        }

        // «Importar» answers a MARK conflict — the only one the preview lists —
        // and only that. A state («ausente», «em revisão», «anulado»…) or a
        // level is never replaced by a choice the teacher was not offered for
        // it: a stale or forged `conflicts` entry must not overwrite it. To
        // import there, the teacher clears the state first.
        if ($current['points_earned'] !== null
            && $mapping->conflictChoice($enrollmentId, $itemId) === ImportMapping::CONFLICT_IMPORT) {
            return false;
        }

        // A STATE, not a mark. «Avaliado» with no points is a mark too — one
        // given as a level of the scale — and is kept as a mark conflict is.
        if ($current['points_earned'] === null && $current['result_state'] !== ResultState::Assessed->value) {
            $this->keptStates[] = [
                'enrollment_id' => $enrollmentId,
                'instrument_item_id' => $itemId,
                'result_state' => $current['result_state'],
            ];
        }

        return true;
    }

    /**
     * Decimal comparison through the project's own helper, not through floats
     * and not through string equality: «4» and «4.0000» are the same mark, and
     * treating them as different would turn every re-import into a conflict.
     */
    protected function sameMark(string $current, string $incoming): bool
    {
        return Bc::compare(Bc::of($current), Bc::of($incoming)) === 0;
    }

    /**
     * What survives once the file is deleted.
     *
     * Enough to audit a mark back to its origin — which question, what the key
     * was, what the student answered, whether it was judged correct — and
     * nothing beyond it. In particular the source's own names are dropped: the
     * students are mapped to enrolments by this point, and keeping a second,
     * unmanaged copy of children's names would be retaining data the import no
     * longer needs (§10).
     *
     * @return array<string, mixed>
     */
    protected function provenance(CanonicalCorrectionGrid $grid, ImportMapping $mapping): array
    {
        $items = array_map(fn (CanonicalItem $item): array => [
            'source_key' => $item->sourceKey,
            'external_id' => $item->externalId,
            'code' => $item->code,
            'question_text' => $item->questionText,
            'answer_key' => $item->answerKey,
            'points_possible' => $this->pointsFor($item, $mapping),
        ], $grid->items);

        $results = [];

        foreach ($grid->results as $result) {
            $enrollmentId = $mapping->enrollmentFor($result->studentSourceKey);

            if ($enrollmentId === null) {
                continue; // Ignored rows leave no trace beyond the counts.
            }

            $results[] = [
                'enrollment_id' => $enrollmentId,
                'item_source_key' => $result->itemSourceKey,
                'raw_response' => $result->rawResponse,
                'is_correct' => $result->isCorrect,
                'source_value' => $result->sourceValue,
            ];
        }

        return [
            'source' => $grid->source->value,
            'result_mode' => $mapping->resultMode,
            'instrument' => $grid->instrument->toArray(),
            // The sections as the source stated them, with what each was worth.
            // Kept in every mode: in the grouped one it explains where each mark
            // came from, and in the others it is what the file said (§20).
            'groups' => array_map(fn (CanonicalGroup $group): array => [
                'source_key' => $group->sourceKey,
                'sequence' => $group->sequence,
                'label' => $group->label,
                'points_possible' => $this->groupMaximum($grid, $group->sourceKey),
                'domains' => $mapping->domainsForGroup($group->sourceKey),
            ], $grid->groups),
            // Every question, even when only four grouped marks were recorded
            // academically. Discarding twenty-five questions the file DID state
            // would throw away the only trail back from a mark to its origin.
            'items' => $items,
            'results' => $results,
            // What the platform itself said each student scored. Kept whichever
            // mode was used, because «Resultado na plataforma: 85%» has to stay
            // answerable long after the file is gone — and in the simple mode it
            // is the very number the mark was derived from (§5).
            'student_results' => $this->sourceResults($grid, $mapping),
            // In the simple mode, what the source's total was out of — so a
            // mark of 80 can be traced back to «40 of 50» and not mistaken for
            // «40 %». Absent in the other modes, which never read it.
            'overall_scale' => $mapping->importsOverallResult() ? $this->overallScale($grid, $mapping) : null,
            'source_metadata' => $grid->sourceMetadata,
            // Names removed on purpose; the mapping already says who is who.
            'students_minimised' => true,
        ];
    }

    /**
     * The enrollment every mapped file row was matched to, by row key.
     *
     * @return array<string, int>
     */
    protected function matchedEnrollments(CanonicalCorrectionGrid $grid, ImportMapping $mapping): array
    {
        $matched = [];

        foreach ($grid->students as $student) {
            $enrollmentId = $mapping->enrollmentFor($student->sourceKey);

            if ($enrollmentId !== null) {
                $matched[$student->sourceKey] = $enrollmentId;
            }
        }

        return $matched;
    }

    /**
     * @return array{kind: string, maximum: string|null}
     */
    protected function overallScale(CanonicalCorrectionGrid $grid, ImportMapping $mapping): array
    {
        $scale = OverallSourceScale::of($grid, $mapping);

        return ['kind' => $scale->kind, 'maximum' => $scale->maximum];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function sourceResults(CanonicalCorrectionGrid $grid, ImportMapping $mapping): array
    {
        $rows = [];
        $scale = $mapping->importsOverallResult() ? OverallSourceScale::of($grid, $mapping) : null;

        foreach ($grid->students as $student) {
            $enrollmentId = $mapping->enrollmentFor($student->sourceKey);

            if ($enrollmentId === null) {
                continue;
            }

            $rows[] = [
                'enrollment_id' => $enrollmentId,
                'source_score' => $student->sourceScore,
                // Converted only where the conversion was used. In the other
                // modes this stays exactly what it always was.
                'source_percent' => $scale === null ? $student->scorePercent() : $scale->percentOf($student),
                'source_correct' => $student->sourceCorrect,
                'source_answered' => $student->sourceAnswered,
            ];
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>>  $cells
     * @param  list<array<string, mixed>>  $blocked
     * @return array<string, mixed>
     */
    protected function summary(CanonicalCorrectionGrid $grid, ImportMapping $mapping, array $cells, array $blocked = []): array
    {
        $ignored = 0;
        $nonParticipants = 0;

        foreach ($grid->students as $student) {
            if ($mapping->enrollmentFor($student->sourceKey) === null) {
                $ignored++;
            }

            if ($student->answeredNothing()) {
                $nonParticipants++;
            }
        }

        return [
            'students_in_file' => count($grid->students),
            'students_ignored' => $ignored,
            // Identified in the file = imported + ignored + left out.
            'students_imported' => max(0, count($grid->students) - $ignored - count($blocked)),
            'students_without_participation' => $nonParticipants,
            'questions' => count($grid->items),
            'responses' => count($grid->results),
            'marks_written' => count($cells),
            // Rows of former students left out because nothing proves the
            // instrument predates their exit (E09): a count, never a name.
            'students_left_out' => count($blocked),
            'students_left_out_no_exit_date' => count(array_filter($blocked, fn (array $row): bool => $row['reason'] === ScoreRefusal::NoExitDate->value)),
            'students_left_out_applied_after_exit' => count(array_filter($blocked, fn (array $row): bool => $row['reason'] === ScoreRefusal::AppliedAfterExit->value)),
        ];
    }
}
