<?php

namespace App\Services\Import\Backup;

use App\Models\Classification;
use App\Models\ClassificationStatus;
use App\Models\Instrument;
use App\Models\InstrumentGroup;
use App\Models\InstrumentItem;
use App\Models\Organization;
use App\Models\ResultState;
use App\Models\SelfAssessment;
use App\Models\SelfAssessmentTemplate;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\InstrumentCompleteness;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use Illuminate\Support\Collection;

/**
 * The assessment DATA tier of the import plan (§14 of the import brief,
 * docs/backup-schema.md): elements/groups/items/domain allocations,
 * recorded scores, the full classification record, self-assessment
 * templates/questions/answers. Split out of `BuildImportPlan` purely to
 * keep each file small enough for PHPStan to analyse — see that class for
 * the shared new/existing/conflict/invalid vocabulary.
 *
 * Runs after classes/students/enrollments (`BuildImportPlan`) and after
 * `BuildAssessmentStructurePlan` — everything here references a class, an
 * enrollment, a period, a profile version, a domain or a scale that one of
 * those already resolved (or classified invalid).
 *
 * @phpstan-import-type ScaleResolution from ResolvesBackupReferences
 * @phpstan-import-type InstrumentTypeResolution from ResolvesBackupReferences
 * @phpstan-import-type ScaleRef from ResolvesBackupReferences
 */
class BuildAssessmentDataPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<int, array<string, mixed>>  $instrumentsIn
     * @param  array<int, array<string, mixed>>  $instrumentGroupsIn
     * @param  array<int, array<string, mixed>>  $instrumentItemsIn
     * @param  array<int, array<string, mixed>>  $itemDomainAllocationsIn
     * @param  array<int, array<string, mixed>>  $studentItemScoresIn
     * @param  array<int, array<string, mixed>>  $classificationsIn
     * @param  array<int, array<string, mixed>>  $selfAssessmentTemplatesIn
     * @param  array<int, array<string, mixed>>  $selfAssessmentQuestionsIn
     * @param  array<int, array<string, mixed>>  $selfAssessmentsIn
     * @param  array<int, array<string, mixed>>  $selfAssessmentResponsesIn
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $domainsByUlid
     * @param  Collection<string, array<string, mixed>>  $profileVersionsByUlid
     * @param  ScaleResolution  $scaleResolution
     * @param  InstrumentTypeResolution  $instrumentTypeResolution
     * @param  list<string>  $recoverInstruments  ulids of the deleted elements the teacher chose to recover
     * @param  array<int, array<string, mixed>>  $enrollmentsIn  the file's enrolments, for the student's number in the warnings
     * @return array{rows: array<string, array<int, array<string, mixed>>>}
     */
    public function build(
        array $instrumentsIn,
        array $instrumentGroupsIn,
        array $instrumentItemsIn,
        array $itemDomainAllocationsIn,
        array $studentItemScoresIn,
        array $classificationsIn,
        array $selfAssessmentTemplatesIn,
        array $selfAssessmentQuestionsIn,
        array $selfAssessmentsIn,
        array $selfAssessmentResponsesIn,
        Organization $destination,
        User $actor,
        Collection $classesByUlid,
        Collection $enrollmentsByUlid,
        Collection $periodsByUlid,
        Collection $domainsByUlid,
        Collection $profileVersionsByUlid,
        array $scaleResolution,
        array $instrumentTypeResolution,
        array $recoverInstruments = [],
        array $enrollmentsIn = [],
    ): array {
        // Um elemento não entra incompleto: se um item dele usa um domínio ou uma escala que não vai existir no
        // destino, fica de fora o elemento inteiro, com o motivo nele.
        ['instruments' => $incomplete, 'items' => $blockedItems] = $this->incompleteElements(
            $instrumentsIn, $instrumentItemsIn, $itemDomainAllocationsIn, $domainsByUlid, $scaleResolution,
        );

        $instrumentRows = $this->classifyInstruments($instrumentsIn, $destination, $classesByUlid, $periodsByUlid, $instrumentTypeResolution, $scaleResolution, $actor, $recoverInstruments);
        $instrumentRows = $this->refuseIncompleteInstruments($instrumentRows, $incomplete);
        $instrumentsByUlid = collect($instrumentRows)->keyBy('ulid');

        $instrumentGroupRows = $this->classifyInstrumentGroups($instrumentGroupsIn, $destination, $instrumentsByUlid);
        $instrumentGroupsByUlid = collect($instrumentGroupRows)->keyBy('ulid');

        $instrumentItemRows = $this->classifyInstrumentItems($instrumentItemsIn, $destination, $instrumentsByUlid, $instrumentGroupsByUlid, $scaleResolution);
        $instrumentItemRows = $this->explainBlockedItems($instrumentItemRows, $instrumentItemsIn, $instrumentsIn, $incomplete, $blockedItems);
        $instrumentItemsByUlid = collect($instrumentItemRows)->keyBy('ulid');

        $itemDomainAllocationRows = $this->classifyItemDomainAllocations($itemDomainAllocationsIn, $instrumentItemsByUlid, $domainsByUlid);

        $studentItemScoreRows = $this->classifyStudentItemScores($studentItemScoresIn, $destination, $instrumentItemsByUlid, $enrollmentsByUlid, $scaleResolution, $actor);
        $studentItemScoreRows = $this->warnAboutHistoricalNegativeMarks($studentItemScoreRows, $studentItemScoresIn, $instrumentsIn, $instrumentItemsIn, $enrollmentsIn);

        $classificationRows = $this->classifyClassifications($classificationsIn, $destination, $enrollmentsByUlid, $periodsByUlid, $profileVersionsByUlid, $scaleResolution, $actor);

        $selfAssessmentTemplateRows = $this->classifySelfAssessmentTemplates($selfAssessmentTemplatesIn, $destination, $profileVersionsByUlid, $classesByUlid);
        $selfAssessmentTemplatesByUlid = collect($selfAssessmentTemplateRows)->keyBy('ulid');

        $selfAssessmentQuestionRows = $this->classifySelfAssessmentQuestions($selfAssessmentQuestionsIn, $selfAssessmentTemplatesByUlid, $domainsByUlid, $scaleResolution);

        $selfAssessmentRows = $this->classifySelfAssessments($selfAssessmentsIn, $destination, $enrollmentsByUlid, $periodsByUlid, $selfAssessmentTemplatesByUlid, $actor);
        $selfAssessmentsByUlid = collect($selfAssessmentRows)->keyBy('ulid');

        $selfAssessmentResponseRows = $this->classifySelfAssessmentResponses($selfAssessmentResponsesIn, $selfAssessmentsByUlid, $scaleResolution);

        return [
            'rows' => [
                'instruments' => $instrumentRows,
                'instrument_groups' => $instrumentGroupRows,
                'instrument_items' => $instrumentItemRows,
                'item_domain_allocations' => $itemDomainAllocationRows,
                'student_item_scores' => $studentItemScoreRows,
                'classifications' => $classificationRows,
                'self_assessment_templates' => $selfAssessmentTemplateRows,
                'self_assessment_questions' => $selfAssessmentQuestionRows,
                'self_assessments' => $selfAssessmentRows,
                'self_assessment_responses' => $selfAssessmentResponseRows,
            ],
        ];
    }

    /**
     * Os itens que ficariam sem o seu domínio ou a sua escala, e os elementos que os têm.
     *
     * @param  array<int, array<string, mixed>>  $instrumentsIn
     * @param  array<int, array<string, mixed>>  $itemsIn
     * @param  array<int, array<string, mixed>>  $allocationsIn
     * @param  Collection<string, array<string, mixed>>  $domainsByUlid
     * @param  ScaleResolution  $scaleResolution
     * @return array{instruments: array<string, array{cause: string, item: string|null}>, items: array<string, string>}
     */
    private function incompleteElements(array $instrumentsIn, array $itemsIn, array $allocationsIn, Collection $domainsByUlid, array $scaleResolution): array
    {
        // As escalas próprias que a cópia traz: por ulid, se só o responsável as pode criar.
        $scalesInFile = [];

        foreach ($scaleResolution['rows'] as $row) {
            $scalesInFile[(string) ($row['ulid'] ?? '')] = ($row['structure_refused'] ?? false) === true;
        }

        $blockedItems = [];

        foreach ($allocationsIn as $allocation) {
            $domain = $domainsByUlid->get($allocation['domain_ulid']);

            if ($domain === null || ! in_array($domain['classification'], ['new', 'existing'], true)) {
                $blockedItems[(string) $allocation['item_ulid']] = ($domain['structure_refused'] ?? false) === true ? 'domain_owner' : 'domain';
            }
        }

        $instruments = [];

        foreach ($itemsIn as $item) {
            $cause = $this->missingScaleCause($item['scale'], $scaleResolution, $scalesInFile);

            if ($cause !== null) {
                $blockedItems[(string) $item['ulid']] = $cause;
            }

            if (isset($blockedItems[(string) $item['ulid']])) {
                $instruments[(string) $item['instrument_ulid']] ??= ['cause' => $blockedItems[(string) $item['ulid']], 'item' => (string) ($item['label'] ?? $item['code'])];
            }
        }

        foreach ($instrumentsIn as $instrument) {
            $cause = $this->missingScaleCause($instrument['scale'], $scaleResolution, $scalesInFile);

            if ($cause !== null) {
                $instruments[(string) $instrument['ulid']] ??= ['cause' => $cause, 'item' => null];
            }
        }

        return ['instruments' => $instruments, 'items' => $blockedItems];
    }

    /**
     * Porque é que a escala referida não vai existir na conta. Uma referência a uma escala que a cópia nem traz
     * (ficheiro alterado) não conta aqui: invalida só o item, como sempre.
     *
     * @param  ScaleRef|null  $ref
     * @param  ScaleResolution  $scaleResolution
     * @param  array<string, bool>  $scalesInFile  por ulid, se só o responsável a pode criar
     */
    private function missingScaleCause(?array $ref, array $scaleResolution, array $scalesInFile): ?string
    {
        $ulid = (string) ($ref['ulid'] ?? '');

        if ($this->resolveScaleRef($ref, $scaleResolution)['resolvable'] || ! isset($scalesInFile[$ulid])) {
            return null;
        }

        return $scalesInFile[$ulid] ? 'scale_owner' : 'scale';
    }

    /**
     * O que falta e o que fazer, para um item ou para o elemento.
     */
    private function missingStructure(string $cause): string
    {
        return match ($cause) {
            'scale_owner' => $this->t('usa uma escala que só o responsável pode criar. Peça ao responsável que a crie e volte a carregar a cópia.'),
            'domain_owner' => $this->t('usa um domínio que só o responsável pode criar. Peça ao responsável que o crie e volte a carregar a cópia.'),
            'scale' => $this->t('usa uma escala que não está disponível nesta conta. Acerte a escala e volte a carregar a cópia.'),
            default => $this->t('usa um domínio que não está disponível nesta conta ou é diferente do da cópia. Acerte o domínio e volte a carregar a cópia.'),
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, array{cause: string, item: string|null}>  $incomplete
     * @return array<int, array<string, mixed>>
     */
    private function refuseIncompleteInstruments(array $rows, array $incomplete): array
    {
        return array_map(function (array $row) use ($incomplete): array {
            $missing = $incomplete[(string) ($row['ulid'] ?? '')] ?? null;

            if ($missing === null || ($row['classification'] ?? null) !== 'new') {
                return $row;
            }

            $what = $missing['item'] === null
                ? $this->t('o elemento')
                : $this->t('o item «:item»', ['item' => $missing['item']]);

            return [
                // O título fica: a pré-visualização diz que elemento não entra.
                ...array_intersect_key($row, ['title' => true]),
                'ulid' => $row['ulid'], 'classification' => 'invalid',
                'reason' => $this->t('Este elemento de avaliação não é restaurado: :what :why', ['what' => $what, 'why' => $this->missingStructure($missing['cause'])]),
            ];
        }, $rows);
    }

    /**
     * Cada item que fica de fora diz qual é e porquê; os de um elemento recusado remetem para ele.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, array<string, mixed>>  $itemsIn
     * @param  array<int, array<string, mixed>>  $instrumentsIn
     * @param  array<string, array{cause: string, item: string|null}>  $incomplete
     * @param  array<string, string>  $blockedItems
     * @return array<int, array<string, mixed>>
     */
    private function explainBlockedItems(array $rows, array $itemsIn, array $instrumentsIn, array $incomplete, array $blockedItems): array
    {
        $items = collect($itemsIn)->keyBy('ulid');
        $titles = collect($instrumentsIn)->pluck('title', 'ulid');

        return array_map(function (array $row) use ($items, $titles, $incomplete, $blockedItems): array {
            $item = $items->get($row['ulid'] ?? '');
            $classification = $row['classification'] ?? null;

            if ($item === null || ! in_array($classification, ['new', 'invalid'], true)) {
                return $row;
            }

            $name = (string) ($item['label'] ?? $item['code']);
            $cause = $blockedItems[(string) $row['ulid']] ?? null;
            $elementRefused = $classification === 'invalid' && isset($incomplete[(string) $item['instrument_ulid']]);

            if ($cause === null && ! $elementRefused) {
                return $row;
            }

            return [
                'ulid' => $row['ulid'], 'classification' => 'invalid',
                'label' => $this->t('Item «:item» de «:title»', ['item' => $name, 'title' => (string) $titles->get($item['instrument_ulid'])]),
                'reason' => $cause !== null
                    ? $this->t('Este item não é restaurado: :why', ['why' => $this->missingStructure($cause)])
                    : $this->t('Não entra porque o seu elemento de avaliação não é restaurado: veja o motivo no elemento.'),
            ];
        }, $rows);
    }

    /**
     * @param  array<int, array<string, mixed>>  $instrumentsIn
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  InstrumentTypeResolution  $instrumentTypeResolution
     * @param  ScaleResolution  $scaleResolution
     * @param  array<array-key, string>  $recover  the ulids of the deleted records the teacher chose to recover
     * @return array<int, array<string, mixed>>
     */
    private function classifyInstruments(array $instrumentsIn, Organization $destination, Collection $classesByUlid, Collection $periodsByUlid, array $instrumentTypeResolution, array $scaleResolution, User $actor, array $recover): array
    {
        $ulids = collect($instrumentsIn)->pluck('ulid');
        $lookups = $this->ulidLookups(Instrument::class, $ulids, $destination);
        $deleted = $this->trashedByUlid(Instrument::class, $ulids, $destination);
        $classIds = $classesByUlid->pluck('existing_id')->filter();
        $byBusinessKey = $classIds->isEmpty() ? collect() : Instrument::withTrashed()->where('organization_id', $destination->getKey())->whereIn('class_id', $classIds)->get()
            ->sortBy(fn (Instrument $instrument): int => $instrument->trashed() ? 0 : 1)
            ->keyBy(fn (Instrument $instrument): string => "{$instrument->class_id}:".($instrument->academic_period_id ?? 'null').":{$instrument->title}:".$instrument->applied_on->toDateString());

        return collect($instrumentsIn)->map(function (array $row) use ($classesByUlid, $periodsByUlid, $instrumentTypeResolution, $scaleResolution, $lookups, $byBusinessKey, $deleted, $recover, $actor, $destination): array {
            $deletedSinceExport = $deleted->get($row['ulid']);

            if ($deletedSinceExport !== null) {
                return $this->deletedRow($deletedSinceExport, $row['ulid'], $recover, $actor, $destination, ['title' => $row['title']]);
            }

            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing !== null) {
                $diverges = $existing->title !== $row['title'] || $existing->status->value !== $row['status'];

                return [
                    'ulid' => $row['ulid'], 'title' => $row['title'],
                    'classification' => $diverges ? 'conflict' : 'existing',
                    'reason' => $diverges ? $this->conflictReason() : null,
                    'existing_id' => $existing->getKey(),
                ];
            }

            $class = $classesByUlid->get($row['class_ulid']);
            $classResolvable = $class !== null && in_array($class['classification'], ['new', 'existing'], true);
            $period = $row['academic_period_ulid'] !== null ? $periodsByUlid->get($row['academic_period_ulid']) : null;
            $periodResolvable = $row['academic_period_ulid'] === null || ($period !== null && in_array($period['classification'], ['new', 'existing'], true));
            $type = $this->resolveInstrumentTypeRef($row['instrument_type'], $instrumentTypeResolution['byRef']);
            $scale = $this->resolveScaleRef($row['scale'], $scaleResolution);

            if (! $classResolvable || ! $periodResolvable || ! $type['resolvable'] || ! $scale['resolvable']) {
                return [
                    'ulid' => $row['ulid'], 'title' => $row['title'], 'classification' => 'invalid',
                    'reason' => ! $classResolvable
                        ? $this->t('A turma deste elemento de avaliação não pode ser restaurada.')
                        : (! $periodResolvable
                            ? $this->t('O período letivo deste elemento de avaliação não pode ser restaurado.')
                            : $this->t('O tipo ou a escala deste elemento de avaliação não podem ser restaurados.')),
                ];
            }

            if ($lookups['elsewhere']->has($row['ulid']) && $class['classification'] === 'existing' && ($period === null || $period['classification'] === 'existing')) {
                $match = $byBusinessKey->get("{$class['existing_id']}:".($period['existing_id'] ?? 'null').":{$row['title']}:{$row['applied_on']}");

                if ($match !== null && $match->trashed()) {
                    return $this->deletedRow($match, $row['ulid'], $recover, $actor, $destination, ['title' => $row['title']]);
                }

                if ($match !== null) {
                    $diverges = $match->title !== $row['title'] || $match->status->value !== $row['status'];

                    return ['ulid' => $row['ulid'], 'title' => $row['title'], 'classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $match->getKey()];
                }
            }

            return [
                'ulid' => $row['ulid'], 'title' => $row['title'], 'classification' => 'new', 'reason' => null, 'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']),
                'class_ulid' => $row['class_ulid'], 'status' => $row['status'], 'applied_on' => $row['applied_on'],
                'academic_period_ulid' => $row['academic_period_ulid'],
                'instrument_type' => $row['instrument_type'], 'purpose' => $row['purpose'],
                'counts_toward_classification' => $row['counts_toward_classification'], 'total_points' => $row['total_points'],
                'scale' => $row['scale'], 'weight' => $row['weight'], 'allow_bonus' => $row['allow_bonus'],
                'internal_notes' => $row['internal_notes'] ?? null, 'cancellation_reason' => $row['cancellation_reason'] ?? null,
                'cancelled_at' => $row['cancelled_at'] ?? null, 'status_before_cancellation' => $row['status_before_cancellation'] ?? null,
                'completed_at' => $row['completed_at'] ?? null,
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $groupsIn
     * @param  Collection<string, array<string, mixed>>  $instrumentsByUlid
     * @return array<int, array<string, mixed>>
     */
    private function classifyInstrumentGroups(array $groupsIn, Organization $destination, Collection $instrumentsByUlid): array
    {
        $ulids = collect($groupsIn)->pluck('ulid');
        $lookups = $this->ulidLookups(InstrumentGroup::class, $ulids, $destination);
        $instrumentIds = $instrumentsByUlid->pluck('existing_id')->filter();
        $byBusinessKey = $instrumentIds->isEmpty() ? collect() : InstrumentGroup::query()->where('organization_id', $destination->getKey())->whereIn('instrument_id', $instrumentIds)->get()
            ->keyBy(fn (InstrumentGroup $group): string => "{$group->instrument_id}:{$group->sequence}");

        return collect($groupsIn)->map(function (array $row) use ($instrumentsByUlid, $lookups, $byBusinessKey): array {
            if ($this->isDeleted($instrumentsByUlid->get($row['instrument_ulid']))) {
                return $this->inheritedDeletedRow($row['ulid']);
            }

            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing !== null) {
                return ['ulid' => $row['ulid'], 'classification' => $existing->label === $row['label'] ? 'existing' : 'conflict', 'reason' => $existing->label === $row['label'] ? null : $this->conflictReason(), 'existing_id' => $existing->getKey()];
            }

            $instrument = $instrumentsByUlid->get($row['instrument_ulid']);
            $resolvable = $instrument !== null && in_array($instrument['classification'], ['new', 'existing'], true);

            if (! $resolvable) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('O elemento de avaliação deste grupo não pode ser restaurado.')];
            }

            if ($lookups['elsewhere']->has($row['ulid']) && $instrument['classification'] === 'existing') {
                $match = $byBusinessKey->get("{$instrument['existing_id']}:{$row['sequence']}");

                if ($match !== null) {
                    return ['ulid' => $row['ulid'], 'classification' => $match->label === $row['label'] ? 'existing' : 'conflict', 'reason' => $match->label === $row['label'] ? null : $this->conflictReason(), 'existing_id' => $match->getKey()];
                }
            }

            return [
                'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null, 'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']),
                'instrument_ulid' => $row['instrument_ulid'], 'label' => $row['label'], 'sequence' => $row['sequence'],
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $itemsIn
     * @param  Collection<string, array<string, mixed>>  $instrumentsByUlid
     * @param  Collection<string, array<string, mixed>>  $groupsByUlid
     * @param  ScaleResolution  $scaleResolution
     * @return array<int, array<string, mixed>>
     */
    private function classifyInstrumentItems(array $itemsIn, Organization $destination, Collection $instrumentsByUlid, Collection $groupsByUlid, array $scaleResolution): array
    {
        $ulids = collect($itemsIn)->pluck('ulid');
        $lookups = $this->ulidLookups(InstrumentItem::class, $ulids, $destination);
        $instrumentIds = $instrumentsByUlid->pluck('existing_id')->filter();
        $byBusinessKey = $instrumentIds->isEmpty() ? collect() : InstrumentItem::query()->where('organization_id', $destination->getKey())->whereIn('instrument_id', $instrumentIds)->get()
            ->keyBy(fn (InstrumentItem $item): string => "{$item->instrument_id}:{$item->code}");

        return collect($itemsIn)->map(function (array $row) use ($instrumentsByUlid, $groupsByUlid, $scaleResolution, $lookups, $byBusinessKey): array {
            if ($this->isDeleted($instrumentsByUlid->get($row['instrument_ulid']))) {
                return $this->inheritedDeletedRow($row['ulid']);
            }

            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing !== null) {
                $diverges = $existing->code !== $row['code'] || (string) $existing->points_possible !== (string) $row['points_possible'];

                return ['ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $existing->getKey()];
            }

            $instrument = $instrumentsByUlid->get($row['instrument_ulid']);
            $instrumentResolvable = $instrument !== null && in_array($instrument['classification'], ['new', 'existing'], true);
            $group = $row['group_ulid'] !== null ? $groupsByUlid->get($row['group_ulid']) : null;
            $groupResolvable = $group !== null && in_array($group['classification'], ['new', 'existing'], true);
            $scale = $this->resolveScaleRef($row['scale'], $scaleResolution);

            if (! $instrumentResolvable || ! $groupResolvable || ! $scale['resolvable']) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('O elemento de avaliação, o grupo ou a escala deste item não podem ser restaurados.')];
            }

            if ($lookups['elsewhere']->has($row['ulid']) && $instrument['classification'] === 'existing') {
                $match = $byBusinessKey->get("{$instrument['existing_id']}:{$row['code']}");

                if ($match !== null) {
                    $diverges = $match->code !== $row['code'] || (string) $match->points_possible !== (string) $row['points_possible'];

                    return ['ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $match->getKey()];
                }
            }

            return [
                'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null, 'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']),
                'instrument_ulid' => $row['instrument_ulid'], 'group_ulid' => $row['group_ulid'], 'code' => $row['code'], 'label' => $row['label'],
                'sequence' => $row['sequence'], 'points_possible' => $row['points_possible'], 'scoring_mode' => $row['scoring_mode'],
                'scale' => $row['scale'], 'is_bonus' => $row['is_bonus'], 'source_group_label' => $row['source_group_label'],
                'criterion_note' => $row['criterion_note'] ?? null,
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<string, array<string, mixed>>  $itemsByUlid
     * @param  Collection<string, array<string, mixed>>  $domainsByUlid
     * @return array<int, array<string, mixed>>
     */
    private function classifyItemDomainAllocations(array $rowsIn, Collection $itemsByUlid, Collection $domainsByUlid): array
    {
        return collect($rowsIn)->map(function (array $row) use ($itemsByUlid, $domainsByUlid): array {
            $item = $itemsByUlid->get($row['item_ulid']);

            if ($this->isDeleted($item)) {
                return $this->inheritedDeletedRow();
            }

            $domain = $domainsByUlid->get($row['domain_ulid']);
            $itemResolvable = $item !== null && in_array($item['classification'], ['new', 'existing'], true);
            $domainResolvable = $domain !== null && in_array($domain['classification'], ['new', 'existing'], true);

            if (! $itemResolvable || ! $domainResolvable) {
                return ['classification' => 'invalid', 'reason' => $this->t('O item ou o domínio desta alocação não podem ser restaurados.')];
            }

            if ($item['classification'] === 'existing') {
                return ['classification' => 'existing', 'reason' => null];
            }

            return ['classification' => 'new', 'reason' => null, 'item_ulid' => $row['item_ulid'], 'domain_ulid' => $row['domain_ulid'], 'allocation_percent' => $row['allocation_percent']];
        })->values()->all();
    }

    /**
     * No ulid — matched for idempotency by (item, enrollment), the same
     * pair the database itself enforces as unique.
     *
     * @param  array<int, array<string, mixed>>  $scoresIn
     * @param  Collection<string, array<string, mixed>>  $itemsByUlid
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @param  ScaleResolution  $scaleResolution
     * @return array<int, array<string, mixed>>
     */
    private function classifyStudentItemScores(array $scoresIn, Organization $destination, Collection $itemsByUlid, Collection $enrollmentsByUlid, array $scaleResolution, User $actor): array
    {
        $itemIds = $itemsByUlid->pluck('existing_id')->filter();
        $existing = $itemIds->isEmpty()
            ? collect()
            : StudentItemScore::query()->where('organization_id', $destination->getKey())->whereIn('instrument_item_id', $itemIds)->get()
                ->keyBy(fn (StudentItemScore $score): string => "{$score->instrument_item_id}:{$score->enrollment_id}");
        $existingBonusIds = $itemIds->isEmpty()
            ? collect()
            : InstrumentItem::query()->where('organization_id', $destination->getKey())->whereIn('id', $itemIds)->where('is_bonus', true)->pluck('id');
        // The deductions among them (bonus, cotação 0): the only items a negative mark is restored on.
        $existingDeductionIds = $itemIds->isEmpty()
            ? collect()
            : InstrumentItem::query()->where('organization_id', $destination->getKey())->whereIn('id', $itemIds)->where('is_bonus', true)->where('points_possible', 0)->pluck('id');

        return collect($scoresIn)->map(function (array $row) use ($itemsByUlid, $enrollmentsByUlid, $scaleResolution, $actor, $existing, $existingBonusIds, $existingDeductionIds): array {
            $item = $itemsByUlid->get($row['item_ulid']);

            if ($this->isDeleted($item)) {
                return $this->inheritedDeletedRow();
            }

            $enrollment = $enrollmentsByUlid->get($row['enrollment_ulid']);
            $itemResolvable = $item !== null && in_array($item['classification'], ['new', 'existing'], true);
            $enrollmentResolvable = $enrollment !== null && in_array($enrollment['classification'], ['new', 'existing'], true);

            if (! $itemResolvable || ! $enrollmentResolvable) {
                return ['classification' => 'invalid', 'reason' => $this->t('O item ou a inscrição deste registo de avaliação não podem ser restaurados.')];
            }

            if ($item['classification'] === 'existing' && $enrollment['classification'] === 'existing') {
                $key = "{$item['existing_id']}:{$enrollment['existing_id']}";
                $match = $existing->get($key);

                if ($match !== null) {
                    $diverges = $match->result_state->value !== $row['result_state'] || (string) $match->points_earned !== (string) $row['points_earned'];

                    return ['classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null];
                }
            }

            // A negative mark outside a deduction (InstrumentItem::takesNegativeMarks()) is refused when
            // it is typed or changed, not when it is history: the restore puts back what was there, so a
            // completed element keeps every cell and the student's result stays the same. The preview
            // says so (warnAboutHistoricalNegativeMarks).
            $negativeOutsideDeduction = false;

            if ($row['result_state'] === ResultState::Assessed->value && is_numeric($row['points_earned']) && (float) $row['points_earned'] < 0) {
                $negativeOutsideDeduction = ! ($item['classification'] === 'new'
                    ? InstrumentItem::shapeTakesNegativeMarks((bool) ($item['is_bonus'] ?? false), $item['points_possible'] ?? null)
                    : $existingDeductionIds->contains($item['existing_id']));
            }

            $scaleLevel = $this->resolveScaleLevelRef($row['scale_level'], $scaleResolution);

            if (! $scaleLevel['resolvable']) {
                return ['classification' => 'invalid', 'reason' => $this->t('O nível de escala deste registo de avaliação não pode ser restaurado.')];
            }

            // «Sem bónus atribuído» (conclusão assistida): uma cópia legítima repõe a marca tal como estava,
            // para os zeros automáticos continuarem distinguíveis dos do professor e a reabertura os devolver
            // vazios. Só se a célula for coerente — avaliada, 0 pontos, item de bónus; senão restaura-se sem a
            // marca e fica dito no plano.
            $stateReason = $row['state_reason'];
            $reason = null;
            $markerDropped = false;

            if ($stateReason === InstrumentCompleteness::BONUS_NOT_AWARDED) {
                $isBonus = $item['classification'] === 'new'
                    ? (bool) ($item['is_bonus'] ?? false)
                    : $existingBonusIds->contains($item['existing_id']);

                if (! ($isBonus && $row['result_state'] === ResultState::Assessed->value && $row['points_earned'] !== null && (float) $row['points_earned'] === 0.0)) {
                    $stateReason = null;
                    $markerDropped = true;
                    $reason = $this->t('A marca «sem bónus atribuído» não era coerente com esta célula e não foi reposta.');
                }
            }

            return [
                'classification' => 'new', 'reason' => $reason, 'item_ulid' => $row['item_ulid'], 'enrollment_ulid' => $row['enrollment_ulid'],
                'result_state' => $row['result_state'], 'points_earned' => $row['points_earned'], 'scale_level' => $row['scale_level'],
                'state_reason' => $stateReason, 'bonus_marker_dropped' => $markerDropped, 'assessed_at' => $row['assessed_at'],
                'negative_outside_deduction' => $negativeOutsideDeduction,
                'assessed_by' => $this->resolveAuthor($row['assessed_by_email'], $actor),
            ];
        })->values()->all();
    }

    /**
     * The historical negative marks outside a deduction that the restore puts back as they were: one
     * warning per cell, with neutral labels — the element, the question and the student's number,
     * never a name — so the teacher can find them. Read from the file itself, which is what carries
     * the element's title and the student's number.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, array<string, mixed>>  $scoresIn
     * @param  array<int, array<string, mixed>>  $instrumentsIn
     * @param  array<int, array<string, mixed>>  $itemsIn
     * @param  array<int, array<string, mixed>>  $enrollmentsIn
     * @return array<int, array<string, mixed>>
     */
    private function warnAboutHistoricalNegativeMarks(array $rows, array $scoresIn, array $instrumentsIn, array $itemsIn, array $enrollmentsIn): array
    {
        $titles = collect($instrumentsIn)->filter(fn (array $row): bool => is_string($row['ulid'] ?? null))->mapWithKeys(fn (array $row): array => [$row['ulid'] => (string) ($row['title'] ?? '')]);
        $items = collect($itemsIn)->filter(fn (array $row): bool => is_string($row['ulid'] ?? null))->keyBy('ulid');
        $numbers = collect($enrollmentsIn)->filter(fn (array $row): bool => is_string($row['ulid'] ?? null))->mapWithKeys(fn (array $row): array => [$row['ulid'] => $row['class_number'] ?? null]);

        foreach ($rows as $index => $row) {
            // An internal marker of this plan only: the rows keep their usual shape.
            unset($rows[$index]['negative_outside_deduction']);

            if (($row['negative_outside_deduction'] ?? false) !== true || $row['classification'] !== 'new') {
                continue;
            }

            $source = $scoresIn[$index] ?? [];
            $item = $items->get((string) ($source['item_ulid'] ?? ''));
            $number = $numbers->get((string) ($source['enrollment_ulid'] ?? ''));

            $rows[$index]['warning'] = $this->t('Nota negativa fora de um desconto, restaurada como estava: «:instrument», questão :item, aluno n.º :number.', [
                'instrument' => (string) $titles->get((string) ($item['instrument_ulid'] ?? ''), '—'),
                'item' => (string) ($item['code'] ?? '—'),
                'number' => $number === null ? '—' : (string) $number,
            ]);
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $classificationsIn
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $profileVersionsByUlid
     * @param  ScaleResolution  $scaleResolution
     * @return array<int, array<string, mixed>>
     */
    private function classifyClassifications(array $classificationsIn, Organization $destination, Collection $enrollmentsByUlid, Collection $periodsByUlid, Collection $profileVersionsByUlid, array $scaleResolution, User $actor): array
    {
        $ulids = collect($classificationsIn)->pluck('ulid');
        $lookups = $this->ulidLookups(Classification::class, $ulids, $destination);
        $byUlidForSelfRef = collect($classificationsIn)->keyBy('ulid');
        $enrollmentIds = $enrollmentsByUlid->pluck('existing_id')->filter();
        $byBusinessKey = $enrollmentIds->isEmpty() ? collect() : Classification::query()->where('organization_id', $destination->getKey())->whereIn('enrollment_id', $enrollmentIds)->whereNull('superseded_by_id')->get()
            ->keyBy(fn (Classification $classification): string => "{$classification->enrollment_id}:".($classification->academic_period_id ?? 'null').":{$classification->scope->value}");

        $planned = collect($classificationsIn)->map(function (array $row) use ($enrollmentsByUlid, $periodsByUlid, $profileVersionsByUlid, $scaleResolution, $actor, $lookups, $byUlidForSelfRef, $byBusinessKey): array {
            // THE CONFIRMER DECIDES THE STATUS THIS IMPORT MAY WRITE, and it
            // is settled here, before any comparison, because everything
            // downstream must agree on ONE status.
            //
            // `classifications_confirmed_has_author_check` refuses
            // `status = 'confirmed'` with an empty `confirmed_by`. A backup
            // confirmed by an account this installation cannot map used to
            // reach the writer as `confirmed` + `null` and take the WHOLE
            // transaction down with a constraint violation — invisible in
            // the test suite, because `addCheck()` only runs on MySQL and
            // the suite is SQLite. Now the values the teacher recorded are
            // restored in full and only the confirmation step goes back to
            // them (§3.3 — the teacher decides).
            //
            // Computed BEFORE the existing/conflict comparisons on purpose:
            // comparing the SOURCE status against a row this same importer
            // wrote as `proposed` would classify every re-run as a conflict
            // and break idempotency (§11, §44).
            $confirmedBy = $this->resolveAuthor($row['confirmed_by_email'], $actor);
            $unconfirmable = $row['status'] === ClassificationStatus::Confirmed->value && $confirmedBy === null;
            $status = $unconfirmable ? ClassificationStatus::Proposed->value : $row['status'];

            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing !== null) {
                $diverges = $existing->status->value !== $status || (string) $existing->final_value !== (string) $row['final_value'];

                return ['ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $existing->getKey()];
            }

            $enrollment = $enrollmentsByUlid->get($row['enrollment_ulid']);
            $enrollmentResolvable = $enrollment !== null && in_array($enrollment['classification'], ['new', 'existing'], true);
            $period = $row['academic_period_ulid'] !== null ? $periodsByUlid->get($row['academic_period_ulid']) : null;
            $periodResolvable = $row['academic_period_ulid'] === null || ($period !== null && in_array($period['classification'], ['new', 'existing'], true));
            $version = $row['assessment_profile_version_ulid'] !== null ? $profileVersionsByUlid->get($row['assessment_profile_version_ulid']) : null;
            $versionResolvable = $row['assessment_profile_version_ulid'] === null || ($version !== null && in_array($version['classification'], ['new', 'existing'], true));
            $proposedLevel = $this->resolveScaleLevelRef($row['proposed_scale_level'], $scaleResolution);
            $finalLevel = $this->resolveScaleLevelRef($row['final_scale_level'], $scaleResolution);

            if (! $enrollmentResolvable || ! $periodResolvable || ! $versionResolvable || ! $proposedLevel['resolvable'] || ! $finalLevel['resolvable']) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A inscrição, o período, a versão do perfil ou o nível de escala desta classificação não podem ser restaurados.')];
            }

            if ($lookups['elsewhere']->has($row['ulid']) && $enrollment['classification'] === 'existing' && ($period === null || $period['classification'] === 'existing')) {
                $match = $byBusinessKey->get("{$enrollment['existing_id']}:".($period['existing_id'] ?? 'null').":{$row['scope']}");

                if ($match !== null) {
                    $diverges = $match->status->value !== $status || (string) $match->final_value !== (string) $row['final_value'];

                    return ['ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $match->getKey()];
                }
            }

            // superseded_by_ulid only wires up if that other classification
            // is ALSO restorable in this same backup — never invented, and
            // never left dangling at a row that stayed out of this import.
            $supersededByUlid = $row['superseded_by_ulid'];
            $supersedes = $supersededByUlid !== null ? $byUlidForSelfRef->get($supersededByUlid) : null;

            // WHO rectified follows the same rule as every other author: the
            // account the backup's email maps to, or nobody. An author this
            // import cannot map stays EMPTY and the chain is restored intact —
            // it is never given to the account that restores, which did not
            // rectify anything. It is NOT `author_unresolved`: that one counts
            // classifications left to confirm, and a rectification is
            // published, not unconfirmed.
            $rectifiedBy = null;
            $rectifierUnidentified = false;

            if ($row['rectifies_ulid'] !== null) {
                $rectifiedBy = $this->resolveAuthor($row['rectified_by_email'], $actor);
                $rectifierUnidentified = $rectifiedBy === null;
            }

            return [
                'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null, 'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']),
                'enrollment_ulid' => $row['enrollment_ulid'], 'academic_period_ulid' => $row['academic_period_ulid'],
                'assessment_profile_version_ulid' => $row['assessment_profile_version_ulid'], 'scope' => $row['scope'], 'status' => $status,
                'proposed_normalized_value' => $row['proposed_normalized_value'], 'proposed_value' => $row['proposed_value'],
                'proposed_scale_level' => $row['proposed_scale_level'], 'final_value' => $row['final_value'],
                'final_scale_level' => $row['final_scale_level'], 'override_reason' => $row['override_reason'],
                'overridden_by' => $this->resolveAuthor($row['overridden_by_email'], $actor), 'overridden_at' => $row['overridden_at'],
                'confirmed_by' => $confirmedBy, 'confirmed_at' => $unconfirmable ? null : $row['confirmed_at'],
                'published_at' => $row['published_at'], 'superseded_by_ulid' => $supersedes !== null ? $supersededByUlid : null,
                'rectifies_ulid' => $row['rectifies_ulid'], 'rectification_reason' => $row['rectification_reason'],
                'rectification_note' => $row['rectification_note'], 'rectified_by' => $rectifiedBy, 'rectified_at' => $row['rectified_at'],
                'author_unresolved' => $unconfirmable,
                'rectifier_unidentified' => $rectifierUnidentified,
                'rectifier_notice' => $rectifierUnidentified ? $this->unidentifiedRectifierNotice() : null,
                'notice' => $unconfirmable ? $this->unconfirmableDecisionNotice() : null,
            ];
        })->values()->all();

        return $this->keepChainsWhole($planned, $classificationsIn, $enrollmentsByUlid, $periodsByUlid, $byBusinessKey);
    }

    /**
     * A chain of rectifications is restored whole or not at all.
     *
     * Its rows can only be written together (the live one of a cell goes in
     * after the one it replaces, in one sequence), so a chain only has a place
     * when every row of it is new AND the destination has no live row of its own
     * in that cell — it would be a second one, which the table refuses. Anything
     * else (a row already there, a row that cannot be restored, a cell the
     * destination already decided) leaves the rows that WERE new as conflicts:
     * the ones already there stay as they are, and nothing is half-written.
     *
     * @param  array<int, array<string, mixed>>  $planned
     * @param  array<int, array<string, mixed>>  $classificationsIn
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, Classification>  $byBusinessKey
     * @return array<int, array<string, mixed>>
     */
    private function keepChainsWhole(array $planned, array $classificationsIn, Collection $enrollmentsByUlid, Collection $periodsByUlid, Collection $byBusinessKey): array
    {
        /** @var array<string, list<array<string, mixed>>> $chains */
        $chains = [];

        foreach ($classificationsIn as $row) {
            if ($row['superseded_by_ulid'] !== null || $row['rectifies_ulid'] !== null) {
                $chains[$row['enrollment_ulid'].'|'.($row['academic_period_ulid'] ?? '').'|'.$row['scope']][] = $row;
            }
        }

        if ($chains === []) {
            return $planned;
        }

        $verdicts = collect($planned)->keyBy('ulid');

        foreach ($chains as $members) {
            $states = collect($members)->map(fn (array $member): string => (string) ($verdicts->get($member['ulid'])['classification'] ?? 'invalid'));
            $head = $members[0];

            if ($states->every(fn (string $state): bool => $state === 'new')) {
                $enrollment = $enrollmentsByUlid->get($head['enrollment_ulid']);
                $period = $head['academic_period_ulid'] !== null ? $periodsByUlid->get($head['academic_period_ulid']) : null;
                $taken = $enrollment !== null && isset($enrollment['existing_id'])
                    && $byBusinessKey->has("{$enrollment['existing_id']}:".($period['existing_id'] ?? 'null').":{$head['scope']}");

                if (! $taken) {
                    continue;
                }
            } elseif ($states->every(fn (string $state): bool => $state === 'existing')) {
                continue;
            }

            foreach ($members as $member) {
                if ($verdicts->get($member['ulid'])['classification'] === 'new') {
                    $verdicts->put($member['ulid'], [
                        'ulid' => $member['ulid'], 'classification' => 'conflict',
                        'reason' => $this->t('A cadeia de retificações desta classificação não cabe no que a conta já tem para o mesmo aluno e período.'),
                    ]);
                }
            }
        }

        return $verdicts->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $templatesIn
     * @param  Collection<string, array<string, mixed>>  $profileVersionsByUlid
     * @param  Collection<string, array<string, mixed>>  $classesByUlid
     * @return array<int, array<string, mixed>>
     */
    private function classifySelfAssessmentTemplates(array $templatesIn, Organization $destination, Collection $profileVersionsByUlid, Collection $classesByUlid): array
    {
        $ulids = collect($templatesIn)->pluck('ulid');
        $lookups = $this->ulidLookups(SelfAssessmentTemplate::class, $ulids, $destination);
        $byBusinessKey = SelfAssessmentTemplate::query()->where('organization_id', $destination->getKey())->whereIn('name', collect($templatesIn)->pluck('name'))->get()
            ->keyBy(fn (SelfAssessmentTemplate $template): string => ($template->assessment_profile_version_id ?? 'null').':'.($template->class_id ?? 'null').":{$template->name}");

        return collect($templatesIn)->map(function (array $row) use ($profileVersionsByUlid, $classesByUlid, $lookups, $byBusinessKey): array {
            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing !== null) {
                return ['ulid' => $row['ulid'], 'classification' => $existing->name === $row['name'] ? 'existing' : 'conflict', 'reason' => $existing->name === $row['name'] ? null : $this->conflictReason(), 'existing_id' => $existing->getKey()];
            }

            $version = $row['assessment_profile_version_ulid'] !== null ? $profileVersionsByUlid->get($row['assessment_profile_version_ulid']) : null;
            $versionResolvable = $row['assessment_profile_version_ulid'] === null || ($version !== null && in_array($version['classification'], ['new', 'existing'], true));
            $class = $row['class_ulid'] !== null ? $classesByUlid->get($row['class_ulid']) : null;
            $classResolvable = $row['class_ulid'] === null || ($class !== null && in_array($class['classification'], ['new', 'existing'], true));

            if (! $versionResolvable || ! $classResolvable) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A versão de perfil ou a turma deste modelo de autoavaliação não podem ser restauradas.')];
            }

            if ($lookups['elsewhere']->has($row['ulid']) && ($version === null || $version['classification'] === 'existing') && ($class === null || $class['classification'] === 'existing')) {
                $match = $byBusinessKey->get(($version['existing_id'] ?? 'null').':'.($class['existing_id'] ?? 'null').":{$row['name']}");

                if ($match !== null) {
                    return ['ulid' => $row['ulid'], 'classification' => $match->name === $row['name'] ? 'existing' : 'conflict', 'reason' => $match->name === $row['name'] ? null : $this->conflictReason(), 'existing_id' => $match->getKey()];
                }
            }

            return [
                'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null, 'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']), 'name' => $row['name'], 'is_active' => $row['is_active'],
                'assessment_profile_version_ulid' => $row['assessment_profile_version_ulid'], 'class_ulid' => $row['class_ulid'],
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $questionsIn
     * @param  Collection<string, array<string, mixed>>  $templatesByUlid
     * @param  Collection<string, array<string, mixed>>  $domainsByUlid
     * @param  ScaleResolution  $scaleResolution
     * @return array<int, array<string, mixed>>
     */
    private function classifySelfAssessmentQuestions(array $questionsIn, Collection $templatesByUlid, Collection $domainsByUlid, array $scaleResolution): array
    {
        return collect($questionsIn)->map(function (array $row) use ($templatesByUlid, $domainsByUlid, $scaleResolution): array {
            $template = $templatesByUlid->get($row['template_ulid']);
            $templateResolvable = $template !== null && in_array($template['classification'], ['new', 'existing'], true);
            $domain = $row['domain_ulid'] !== null ? $domainsByUlid->get($row['domain_ulid']) : null;
            $domainResolvable = $row['domain_ulid'] === null || ($domain !== null && in_array($domain['classification'], ['new', 'existing'], true));
            $scale = $this->resolveScaleRef($row['scale'], $scaleResolution);

            if (! $templateResolvable || ! $domainResolvable || ! $scale['resolvable']) {
                return ['classification' => 'invalid', 'reason' => $this->t('O modelo, o domínio ou a escala desta pergunta não podem ser restaurados.')];
            }

            if ($template['classification'] === 'existing') {
                return ['classification' => 'existing', 'reason' => null, 'template_ulid' => $row['template_ulid']];
            }

            return [
                'classification' => 'new', 'reason' => null, 'template_ulid' => $row['template_ulid'], 'role' => $row['role'],
                'prompt' => $row['prompt'], 'answer_kind' => $row['answer_kind'], 'domain_ulid' => $row['domain_ulid'],
                'scale' => $row['scale'], 'sequence' => $row['sequence'],
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $assessmentsIn
     * @param  Collection<string, array<string, mixed>>  $enrollmentsByUlid
     * @param  Collection<string, array<string, mixed>>  $periodsByUlid
     * @param  Collection<string, array<string, mixed>>  $templatesByUlid
     * @return array<int, array<string, mixed>>
     */
    private function classifySelfAssessments(array $assessmentsIn, Organization $destination, Collection $enrollmentsByUlid, Collection $periodsByUlid, Collection $templatesByUlid, User $actor): array
    {
        $ulids = collect($assessmentsIn)->pluck('ulid');
        $lookups = $this->ulidLookups(SelfAssessment::class, $ulids, $destination);
        $enrollmentIds = $enrollmentsByUlid->pluck('existing_id')->filter();
        $byBusinessKey = $enrollmentIds->isEmpty() ? collect() : SelfAssessment::query()->where('organization_id', $destination->getKey())->whereIn('enrollment_id', $enrollmentIds)->get()
            ->keyBy(fn (SelfAssessment $assessment): string => "{$assessment->enrollment_id}:{$assessment->academic_period_id}:{$assessment->self_assessment_template_id}");

        return collect($assessmentsIn)->map(function (array $row) use ($enrollmentsByUlid, $periodsByUlid, $templatesByUlid, $actor, $lookups, $byBusinessKey): array {
            $existing = $lookups['existing']->get($row['ulid']);

            if ($existing !== null) {
                $diverges = $existing->status->value !== $row['status'] || $existing->reflection !== $row['reflection'];

                return ['ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $existing->getKey()];
            }

            $enrollment = $enrollmentsByUlid->get($row['enrollment_ulid']);
            $enrollmentResolvable = $enrollment !== null && in_array($enrollment['classification'], ['new', 'existing'], true);
            $period = $periodsByUlid->get($row['academic_period_ulid']);
            $periodResolvable = $period !== null && in_array($period['classification'], ['new', 'existing'], true);
            $template = $templatesByUlid->get($row['template_ulid']);
            $templateResolvable = $template !== null && in_array($template['classification'], ['new', 'existing'], true);

            if (! $enrollmentResolvable || ! $periodResolvable || ! $templateResolvable) {
                return ['ulid' => $row['ulid'], 'classification' => 'invalid', 'reason' => $this->t('A inscrição, o período ou o modelo desta autoavaliação não podem ser restaurados.')];
            }

            if ($lookups['elsewhere']->has($row['ulid']) && $enrollment['classification'] === 'existing' && $period['classification'] === 'existing' && $template['classification'] === 'existing') {
                $match = $byBusinessKey->get("{$enrollment['existing_id']}:{$period['existing_id']}:{$template['existing_id']}");

                if ($match !== null) {
                    $diverges = $match->status->value !== $row['status'] || $match->reflection !== $row['reflection'];

                    return ['ulid' => $row['ulid'], 'classification' => $diverges ? 'conflict' : 'existing', 'reason' => $diverges ? $this->conflictReason() : null, 'existing_id' => $match->getKey()];
                }
            }

            return [
                'ulid' => $row['ulid'], 'classification' => 'new', 'reason' => null, 'preserve_ulid' => ! $lookups['elsewhere']->has($row['ulid']), 'enrollment_ulid' => $row['enrollment_ulid'],
                'academic_period_ulid' => $row['academic_period_ulid'], 'template_ulid' => $row['template_ulid'],
                'status' => $row['status'], 'filled_by' => $row['filled_by'], 'reflection' => $row['reflection'],
                'submitted_at' => $row['submitted_at'], 'reviewed_at' => $row['reviewed_at'],
                'reviewed_by' => $this->resolveAuthor($row['reviewed_by_email'], $actor),
            ];
        })->values()->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $responsesIn
     * @param  Collection<string, array<string, mixed>>  $selfAssessmentsByUlid
     * @param  ScaleResolution  $scaleResolution
     * @return array<int, array<string, mixed>>
     */
    private function classifySelfAssessmentResponses(array $responsesIn, Collection $selfAssessmentsByUlid, array $scaleResolution): array
    {
        return collect($responsesIn)->map(function (array $row) use ($selfAssessmentsByUlid, $scaleResolution): array {
            $selfAssessment = $selfAssessmentsByUlid->get($row['self_assessment_ulid']);
            $resolvable = $selfAssessment !== null && in_array($selfAssessment['classification'], ['new', 'existing'], true);
            $scaleLevel = $this->resolveScaleLevelRef($row['scale_level'], $scaleResolution);

            if (! $resolvable || ! $scaleLevel['resolvable']) {
                return ['classification' => 'invalid', 'reason' => $this->t('A autoavaliação ou o nível de escala desta resposta não podem ser restaurados.')];
            }

            if ($selfAssessment['classification'] === 'existing') {
                return ['classification' => 'existing', 'reason' => null];
            }

            return [
                'classification' => 'new', 'reason' => null, 'self_assessment_ulid' => $row['self_assessment_ulid'],
                'question_role' => $row['question_role'], 'question_sequence' => $row['question_sequence'],
                'scale_level' => $row['scale_level'], 'numeric_value' => $row['numeric_value'] ?? null,
                'text_value' => $row['text_value'], 'boolean_value' => $row['boolean_value'],
            ];
        })->values()->all();
    }
}
