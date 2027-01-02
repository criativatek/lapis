<?php

namespace App\Services\Assessment;

use App\Models\Domain;
use App\Models\Instrument;
use App\Models\InstrumentGroup;
use App\Models\InstrumentItem;
use App\Models\InstrumentStatus;
use App\Models\ItemDomainAllocation;
use App\Models\SchoolClass;
use App\Support\Assessment\InstrumentImpactConfirmationRequired;
use App\Support\Assessment\InstrumentValidationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Creates and edits an instrument together with its items and their domain
 * allocations, in one transaction (§12.3).
 *
 * Two rules live here because they span rows and so cannot be CHECK constraints:
 *  - each item's domain allocations sum to 100% (or the item has none at all);
 *  - the items' points sum to the declared total, unless bonus is allowed.
 */
class InstrumentBuilder
{
    /**
     * What the last update() changed in the calculation, for the audit line
     * (T4): the structure before and after and how many students saw a result
     * change. Null when nothing that counts changed.
     *
     * @var array{structure_before: array<string, mixed>, structure_after: array<string, mixed>, affected_enrollment_count: int, changed_result_count: int, impact_fingerprint: string|null}|null
     */
    public ?array $lastChange = null;

    public function __construct(
        protected InstrumentStructureLock $structureLock,
        protected InstrumentChangeImpact $impact,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{code: string, label?: ?string, points_possible: ?float, domains?: list<array{domain_id: int, allocation_percent: float}>, is_bonus?: bool}>  $items
     * @param  list<array<string, mixed>>  $groups
     */
    public function create(SchoolClass $class, array $attributes, array $items, array $groups = []): Instrument
    {
        $this->guard($attributes, $items, $groups);

        $attributes = $this->applyDiagnosticDefault($attributes);

        return DB::transaction(function () use ($class, $attributes, $items, $groups): Instrument {
            $instrument = $class->instruments()->create($attributes);

            $this->syncItems($instrument, $items, $this->syncGroups($instrument, $groups));

            return $instrument;
        });
    }

    /**
     * A diagnostic instrument NEVER counts toward the classification (see
     * InstrumentEligibility). Whatever the request sent for
     * `counts_toward_classification`, an instrument whose purpose is
     * diagnostic is forced to `false` here — on create AND on update, so
     * changing purpose to diagnostic on an existing instrument also clears
     * the flag. `Instrument::booted()`'s `saving` hook is the server-side
     * guarantee that covers every other write path (import, restore); this
     * keeps the builder's own attributes consistent with that guarantee
     * before they ever reach the model.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function applyDiagnosticDefault(array $attributes, ?Instrument $instrument = null): array
    {
        $effectivePurpose = $attributes['purpose'] ?? $instrument?->purpose;

        if ($effectivePurpose === InstrumentEligibility::DIAGNOSTIC) {
            $attributes['counts_toward_classification'] = false;
        }

        return $attributes;
    }

    /**
     * Edits an instrument and diffs its items against what already exists —
     * unlike the naive delete-all-and-recreate this replaced, an existing item
     * is updated in place (its id, and any scores against it, survive). An item
     * is only ever removed when the client stops sending its `ulid` back, and
     * only when it has no score recorded — otherwise the whole update is
     * rejected. Lowering a scored item's points_possible below its highest
     * recorded points_earned, or clearing it, is rejected the same way (D3, por
     * decidir: a conversão proporcional; até lá recusa-se e diz-se a questão).
     *
     * Every check that reads scores or the state runs INSIDE the transaction,
     * after the instrument row is locked (T7): RecordScores and «Concluir» lock
     * the same row, so no score can land, and no correction can be closed,
     * between the check and the write. A rejected update rolls back whole.
     *
     * R7 — when the edit changes what enters the calculation and the element
     * already has results, the impact is computed in this same transaction,
     * student by student (InstrumentChangeImpact). With
     * `$requireImpactConfirmation` (the edit screen), an impact that changes any
     * result is only applied when `$impactFingerprint` is the one the teacher
     * was shown; otherwise InstrumentImpactConfirmationRequired is thrown and
     * the transaction undoes everything — that refused pass IS the preview.
     * Internal callers (tests, tooling) keep the old behaviour; the lock on a
     * completed, published or archived element applies to every caller.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array{ulid?: ?string, code: string, label?: ?string, points_possible: ?float, is_bonus?: bool, domains?: list<array{domain_id: int, allocation_percent: float}>}>  $items
     * @param  list<array<string, mixed>>  $groups
     *
     * @throws InstrumentValidationException
     * @throws InstrumentImpactConfirmationRequired
     */
    public function update(
        Instrument $instrument,
        array $attributes,
        array $items,
        array $groups = [],
        bool $requireImpactConfirmation = false,
        ?string $impactFingerprint = null,
    ): Instrument {
        $this->guard($attributes, $items, $groups);

        $this->lastChange = null;

        return DB::transaction(function () use ($instrument, $attributes, $items, $groups, $requireImpactConfirmation, $impactFingerprint): Instrument {
            // R7: o estado relê-se com o elemento bloqueado, que é o que
            // «Concluir» e o lançamento de notas também bloqueiam — outro
            // separador pode ter concluído, lançado ou anulado entretanto. Tudo
            // o que se segue lê e escreve a instância bloqueada (P6).
            $current = Instrument::query()->whereKey($instrument->getKey())->lockForUpdate()->firstOrFail();

            if ($current->status === InstrumentStatus::Cancelled) {
                throw InstrumentValidationException::cancelled();
            }

            $this->guardRemovedDomains($current, $items);

            $attributes = $this->applyStatusTransition($this->applyDiagnosticDefault($attributes, $current), $current);
            $lockReason = $this->structureLock->reason($current);
            $changesStructure = $this->changesStructure($current, $attributes, $items);

            if ($lockReason !== null && $changesStructure) {
                throw InstrumentValidationException::structureLocked($lockReason);
            }

            $existingItems = $current->items()->get()->keyBy('ulid');
            $this->guardScoredItems($existingItems, $items);

            $submittedUlids = collect($items)->pluck('ulid')->filter()->all();
            $toRemove = $existingItems->reject(
                fn (InstrumentItem $item) => in_array($item->ulid, $submittedUlids, true),
            );

            // Sem mudança no que entra no cálculo (fechado ou não): as colunas e
            // as alocações que contam nem sequer se reescrevem. O formulário
            // converte percentagens em pontos e de volta, e um arredondamento
            // na ida e volta não pode mexer num resultado.
            $keepWeights = ! $changesStructure;

            if ($keepWeights) {
                unset($attributes['total_points'], $attributes['allow_bonus']);
            }

            $write = function () use ($current, $attributes, $items, $groups, $toRemove, $existingItems, $keepWeights): void {
                $current->update($attributes);

                // Items leave before groups are reconciled, so a group emptied in
                // this same edit can be removed rather than reported as occupied.
                foreach ($toRemove as $item) {
                    $item->delete();
                }

                $groupsByIndex = $this->syncGroups($current, $groups);

                // Two kept/edited items can swap codes in the same update (A -> B,
                // B -> A). MySQL has no deferred unique constraints, so writing
                // either one's real final code straight away can collide with the
                // other's still-current code. Every kept/edited item is first
                // parked under a code derived from its own (always-unique) id
                // before any of them receives its real final code — that way no
                // intermediate state can ever collide with the unique constraint
                // on (instrument_id, code).
                foreach ($items as $itemData) {
                    if (! isset($itemData['ulid'])) {
                        continue;
                    }

                    $existing = $existingItems->get($itemData['ulid']);

                    if ($existing !== null) {
                        $existing->update(['code' => '__tmp_'.$existing->id]);
                    }
                }

                foreach ($items as $index => $itemData) {
                    $existing = isset($itemData['ulid']) ? $existingItems->get($itemData['ulid']) : null;

                    if ($existing !== null) {
                        $itemAttributes = $this->itemAttributes($itemData);

                        if ($keepWeights) {
                            unset($itemAttributes['points_possible'], $itemAttributes['is_bonus'], $itemAttributes['scoring_mode']);
                        }

                        $existing->update([
                            ...$itemAttributes,
                            'instrument_group_id' => $this->groupIdFor($itemData, $groupsByIndex),
                            'sequence' => $index + 1,
                        ]);

                        if (! $keepWeights) {
                            $existing->domainAllocations()->each(fn ($allocation) => $allocation->delete());
                            $this->syncAllocations($existing, $itemData['domains'] ?? []);
                        }
                    } else {
                        $created = $current->items()->create([
                            ...$this->itemAttributes($itemData),
                            'instrument_group_id' => $this->groupIdFor($itemData, $groupsByIndex),
                            'sequence' => $index + 1,
                        ]);
                        $this->syncAllocations($created, $itemData['domains'] ?? []);
                    }
                }
            };

            // Um rascunho não entra no cálculo: não há antes nem depois a
            // medir. De resto, uma mudança no que conta mede-se (e, pedida a
            // confirmação, só fica se for a do impacto mostrado).
            if ($changesStructure && $current->status !== InstrumentStatus::Draft) {
                $this->lastChange = $this->impact->measured($current, $write, $requireImpactConfirmation, $impactFingerprint);
            } else {
                $write();
            }

            // Quem chamou guarda a sua referência: fica em dia com o que se escreveu.
            $instrument->refresh();

            return $current->refresh();
        });
    }

    /**
     * O InstrumentRequest já o verificou, mas antes do bloqueio: uma
     * reassociação ou migração concorrente pode ter mudado o que então valia.
     * Sob o bloqueio do elemento só; a turma não se bloqueia (a escrita com
     * medição de impacto pararia registos, aulas e alunos dessa turma). A
     * reassociação bloqueia os elementos, e fica serializada com esta escrita;
     * a migração de perfil não, e com ela a janela vai da primeira leitura ao
     * fim da transação (aceite).
     *
     * @param  list<array<string, mixed>>  $items
     */
    protected function guardRemovedDomains(Instrument $instrument, array $items): void
    {
        $class = SchoolClass::query()->whereKey($instrument->class_id)->firstOrFail();

        if ($class->profileVersion === null) {
            return;
        }

        $violations = app(RemovedDomainAllocations::class)->violations($instrument, $class, $items);

        if ($violations !== []) {
            throw InstrumentValidationException::domainOutsideProfile($violations[0]['message']);
        }
    }

    /**
     * N1 — a edição só faz uma transição de estado: rascunho → preparado
     * (InstrumentController::attributesForSubmission). O estado que o pedido
     * calculou foi lido ANTES do bloqueio e pode estar obsoleto: um «Concluir»
     * ou uma publicação feitos entretanto não se desfazem por se ter mudado o
     * título. Por isso, fora de um rascunho, o estado nunca se escreve aqui; num
     * rascunho, só fica (ou passa a preparado).
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function applyStatusTransition(array $attributes, Instrument $current): array
    {
        if (! array_key_exists('status', $attributes)) {
            return $attributes;
        }

        $requested = $attributes['status'] instanceof InstrumentStatus
            ? $attributes['status']
            : InstrumentStatus::tryFrom((string) $attributes['status']);

        if ($current->status !== InstrumentStatus::Draft
            || ! in_array($requested, [InstrumentStatus::Draft, InstrumentStatus::Prepared], true)) {
            unset($attributes['status']);
        }

        return $attributes;
    }

    /**
     * A scored question is never removed, never left without a cotação and
     * never given one below the highest mark already recorded. Read under the
     * instrument lock (T7).
     *
     * @param  Collection<string, InstrumentItem>  $existingItems
     * @param  list<array<string, mixed>>  $items
     */
    protected function guardScoredItems(Collection $existingItems, array $items): void
    {
        $submittedUlids = collect($items)->pluck('ulid')->filter()->all();

        foreach ($existingItems as $item) {
            if (! in_array($item->ulid, $submittedUlids, true) && $item->scores()->exists()) {
                throw InstrumentValidationException::cannotRemoveScoredItem($item->code);
            }
        }

        foreach ($items as $itemData) {
            $existing = isset($itemData['ulid']) ? $existingItems->get($itemData['ulid']) : null;

            if ($existing === null) {
                continue;
            }

            $highestScore = $existing->scores()->max('points_earned');

            // Sem cotação não há denominador para os pontos já lançados: o cálculo recusaria.
            if ($highestScore !== null && $itemData['points_possible'] === null) {
                throw InstrumentValidationException::pointsPossibleRequiredForScoredItem($existing->code);
            }

            // D3 (por decidir): a conversão proporcional quando a nova cotação
            // fica abaixo dos pontos dados. Até lá recusa-se, dizendo a questão.
            if ($highestScore !== null && (float) $itemData['points_possible'] < (float) $highestScore) {
                throw InstrumentValidationException::pointsPossibleBelowExistingScore(
                    $existing->code,
                    rtrim(rtrim(number_format((float) $highestScore, 4, '.', ''), '0'), '.'),
                );
            }

            // Uma nota negativa só existe num desconto (bónus com cotação 0). Mudar a forma de uma
            // questão que tem negativas lançadas para outra que não é um desconto deixava essas notas
            // sem leitura: recusa-se, dizendo a questão. Sem mudança de forma não se recusa nada —
            // uma nota antiga fica como estava.
            $newIsBonus = (bool) ($itemData['is_bonus'] ?? $existing->is_bonus);
            $shapeChanges = $newIsBonus !== $existing->is_bonus
                || ! is_numeric($itemData['points_possible']) || $existing->points_possible === null
                || (float) $itemData['points_possible'] !== (float) $existing->points_possible;

            if ($shapeChanges && ! InstrumentItem::shapeTakesNegativeMarks($newIsBonus, $itemData['points_possible'])) {
                $lowestScore = $existing->scores()->min('points_earned');

                if ($lowestScore !== null && (float) $lowestScore < 0) {
                    throw InstrumentValidationException::negativeScoresNeedADeduction(
                        $existing->code,
                        rtrim(rtrim(number_format((float) $lowestScore, 4, '.', ''), '0'), '.'),
                    );
                }
            }
        }
    }

    /**
     * Se o que se submeteu muda o que entra no cálculo: a cotação total, o
     * bónus, as questões (acrescentadas ou retiradas) e, em cada uma, a
     * cotação, o bónus, o modo e os domínios — e, no próprio elemento, se conta
     * para a classificação, a finalidade, o período e a data (T1: a data decide
     * a que alunos o elemento se aplica e o período em que pauta entra).
     * Títulos, códigos, conteúdos, critérios de correção, tipo, grupos e ordem
     * não contam.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $items
     */
    protected function changesStructure(Instrument $instrument, array $attributes, array $items): bool
    {
        if (array_key_exists('total_points', $attributes)
            && $this->decimal($attributes['total_points']) !== $this->decimal($instrument->total_points)) {
            return true;
        }

        if (array_key_exists('allow_bonus', $attributes) && (bool) $attributes['allow_bonus'] !== $instrument->allow_bonus) {
            return true;
        }

        if ($this->changesPlacement($instrument, $attributes)) {
            return true;
        }

        $existing = $instrument->items()->with('domainAllocations')->get()->keyBy('ulid');

        if (count($items) !== $existing->count()) {
            return true;
        }

        $seen = [];

        foreach ($items as $itemData) {
            $item = isset($itemData['ulid']) ? $existing->get($itemData['ulid']) : null;

            if ($item === null || isset($seen[$item->getKey()])) {
                return true;
            }

            $seen[$item->getKey()] = true;

            if ($this->decimal($itemData['points_possible'] ?? null) !== $this->decimal($item->points_possible)
                || (bool) ($itemData['is_bonus'] ?? false) !== (bool) $item->is_bonus
                || (isset($itemData['scoring_mode']) && $itemData['scoring_mode'] !== $item->scoring_mode)
                || $this->changesAllocations($item, $itemData['domains'] ?? [])) {
                return true;
            }
        }

        return false;
    }

    /**
     * T1: se conta para a classificação (já com a regra do diagnóstico
     * aplicada), a finalidade, o período e a data.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function changesPlacement(Instrument $instrument, array $attributes): bool
    {
        if (array_key_exists('counts_toward_classification', $attributes)
            && (bool) $attributes['counts_toward_classification'] !== (bool) $instrument->counts_toward_classification) {
            return true;
        }

        if (array_key_exists('purpose', $attributes) && ($attributes['purpose'] ?? null) !== $instrument->purpose) {
            return true;
        }

        if (array_key_exists('academic_period_id', $attributes)
            && (int) $attributes['academic_period_id'] !== (int) $instrument->academic_period_id) {
            return true;
        }

        return array_key_exists('applied_on', $attributes)
            && Carbon::parse((string) $attributes['applied_on'])->toDateString() !== $instrument->applied_on->toDateString();
    }

    /**
     * Os mesmos domínios, na mesma repartição. A repartição compara-se como o
     * formulário a escreve: em pontos, com duas casas (uma percentagem guardada
     * como 33,3333 volta como 33,3).
     *
     * @param  list<array{domain_id: int, allocation_percent: float}>  $domains
     */
    protected function changesAllocations(InstrumentItem $item, array $domains): bool
    {
        $stored = $item->domainAllocations->mapWithKeys(
            fn (ItemDomainAllocation $allocation): array => [(int) $allocation->domain_id => (float) $allocation->allocation_percent],
        );

        if (count($domains) !== $stored->count()) {
            return true;
        }

        $points = (float) $item->points_possible;

        foreach ($domains as $allocation) {
            $current = $stored->get((int) $allocation['domain_id']);

            if ($current === null) {
                return true;
            }

            $submitted = (float) $allocation['allocation_percent'];

            if (abs($submitted - $current) <= 0.0001) {
                continue;
            }

            if ($points <= 0.0 || round($points * $submitted / 100, 2) !== round($points * $current / 100, 2)) {
                return true;
            }
        }

        return false;
    }

    private function decimal(mixed $value): ?string
    {
        return $value === null || $value === '' ? null : number_format((float) $value, 4, '.', '');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array<string, mixed>>  $items
     * @param  list<array<string, mixed>>  $groups
     */
    protected function guard(array $attributes, array $items, array $groups = []): void
    {
        $isDraft = ($attributes['status'] ?? null) === InstrumentStatus::Draft->value
            || ($attributes['status'] ?? null) === InstrumentStatus::Draft;

        if (! $isDraft && $items === []) {
            throw InstrumentValidationException::noItems();
        }

        // A code identifies a question WITHIN ITS GROUP, so Oralidade/Q2 and
        // Gramática/Q2 are two different questions and both are legitimate.
        // Two Q2 in the same group are not. UNIQUE(instrument_group_id, code)
        // enforces it in the database; catching it here makes it a message
        // instead of a 500, and covers every caller, not just the Form Request.
        // Case-insensitively, matching the column's collation.
        $seenPerGroup = [];

        foreach ($items as $item) {
            $code = mb_strtolower(trim((string) ($item['code'] ?? '')));

            if ($code === '') {
                continue;
            }

            $groupIndex = (int) ($item['group_index'] ?? 0);

            if (isset($seenPerGroup[$groupIndex][$code])) {
                throw InstrumentValidationException::duplicateItemCodeInGroup(
                    trim((string) $item['code']),
                    $groups[$groupIndex]['label'] ?? null,
                );
            }

            $seenPerGroup[$groupIndex][$code] = true;
        }

        if ($isDraft) {
            return;
        }

        foreach ($items as $index => $item) {
            $allocations = $item['domains'] ?? [];

            // No allocation at all is legitimate — the item then counts only
            // toward the instrument total, not toward any domain (§4.3).
            if ($allocations === []) {
                continue;
            }

            $domainIds = array_column($allocations, 'domain_id');

            if (count(array_unique($domainIds)) !== count($domainIds)) {
                throw InstrumentValidationException::duplicateDomainAllocation(
                    (string) ($item['code'] ?? $index + 1),
                );
            }

            $total = array_sum(array_column($allocations, 'allocation_percent'));

            if (abs($total - 100.0) > 0.0001) {
                throw InstrumentValidationException::allocationsMustTotal100(
                    (string) ($item['code'] ?? $index + 1),
                    rtrim(rtrim(number_format($total, 4, '.', ''), '0'), '.'),
                );
            }
        }

        $declaredTotal = $attributes['total_points'] ?? null;
        $allowBonus = (bool) ($attributes['allow_bonus'] ?? false);

        if ($declaredTotal !== null && ! $allowBonus) {
            $itemTotal = 0.0;
            foreach ($items as $item) {
                if (! ($item['is_bonus'] ?? false)) {
                    $itemTotal += (float) $item['points_possible'];
                }
            }

            if (abs($itemTotal - (float) $declaredTotal) > 0.0001) {
                throw InstrumentValidationException::pointsDoNotMatchTotal(
                    rtrim(rtrim(number_format($itemTotal, 4, '.', ''), '0'), '.'),
                    rtrim(rtrim(number_format((float) $declaredTotal, 4, '.', ''), '0'), '.'),
                );
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  non-empty-array<int, InstrumentGroup>  $groupsByIndex
     */
    protected function syncItems(Instrument $instrument, array $items, array $groupsByIndex): void
    {
        foreach ($items as $index => $item) {
            $created = $instrument->items()->create([
                ...$this->itemAttributes($item),
                'instrument_group_id' => $this->groupIdFor($item, $groupsByIndex),
                'sequence' => $index + 1,
            ]);
            $this->syncAllocations($created, $item['domains'] ?? []);
        }
    }

    /**
     * Brings an instrument's groups in line with what was submitted, and
     * returns them keyed by the index items refer to.
     *
     * An instrument with no groups submitted still gets one — the implicit,
     * unnamed group. That is what lets a simple instrument stay simple: the
     * teacher never creates a group, never sees one, and the structure exists
     * only so a question always has somewhere to belong.
     *
     * @param  list<array<string, mixed>>  $groups
     * @return non-empty-array<int, InstrumentGroup>
     */
    protected function syncGroups(Instrument $instrument, array $groups): array
    {
        $existing = $instrument->groups()->get()->keyBy('ulid');

        if ($groups === []) {
            // Reuse the instrument's own first group rather than creating a
            // second one on every save.
            $implicit = $instrument->groups()->orderBy('sequence')->first()
                ?? $instrument->groups()->create(['label' => null, 'sequence' => 1]);

            return [0 => $implicit];
        }

        // A ulid that is not this instrument's is ignored rather than adopted:
        // the group is then treated as new. The controller already strips
        // foreign ulids; this is the same rule enforced for every caller.
        $kept = [];

        foreach ($groups as $index => $group) {
            $ulid = $group['ulid'] ?? null;
            $current = $ulid === null ? null : $existing->get($ulid);

            if ($current !== null) {
                $kept[$index] = $current;
            }
        }

        // Groups the client stopped sending go FIRST, so a sequence they were
        // occupying is free before anything tries to claim it — and never with
        // questions still inside (§21). The FK is RESTRICT; this is the
        // readable error rather than a database one.
        foreach ($existing as $group) {
            if (in_array($group->getKey(), array_map(fn ($g) => $g->getKey(), $kept), true)) {
                continue;
            }

            if ($group->items()->exists()) {
                throw InstrumentValidationException::cannotRemoveGroupWithItems($group->label ?? '');
            }

            $group->delete();
        }

        // Reordering two groups (A:1,B:2 → B:1,A:2) would otherwise write A's
        // new sequence 2 while B still holds it, and UNIQUE(instrument_id,
        // sequence) refuses. MySQL has no deferred constraints, so every kept
        // group is first parked on a sequence far above any real one, and only
        // then given its final position — no intermediate state can collide.
        // Same two-phase trick already used for item codes below.
        $parkingOffset = 10000;

        foreach ($kept as $index => $group) {
            $group->update(['sequence' => $parkingOffset + $index]);
        }

        $resolved = [];

        foreach ($groups as $index => $group) {
            $current = $kept[$index] ?? null;

            if ($current !== null) {
                // Renaming a group changes its label and nothing else — its id
                // and ulid are the identity, so every question stays put.
                $current->update(['label' => $group['label'] ?? null, 'sequence' => $index + 1]);
                $resolved[$index] = $current;

                continue;
            }

            $resolved[$index] = $instrument->groups()->create([
                'label' => $group['label'] ?? null,
                'sequence' => $index + 1,
            ]);
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  non-empty-array<int, InstrumentGroup>  $groupsByIndex
     */
    protected function groupIdFor(array $item, array $groupsByIndex): int
    {
        $index = (int) ($item['group_index'] ?? 0);

        if (isset($groupsByIndex[$index])) {
            return $groupsByIndex[$index]->id;
        }

        // An item pointing at a group that was not submitted falls back to the
        // first one, which for a simple instrument is the implicit group.
        // syncGroups() always returns at least that group, so this is never
        // an empty array.
        return array_values($groupsByIndex)[0]->id;
    }

    /**
     * The plain-column attributes shared by a freshly-created item and an
     * edited existing one — kept in one place so create() and update() never
     * drift on which fields an item carries.
     *
     * source_group_label is deliberately absent: it records where an imported
     * question came from, and the edit form neither shows nor sends it. Listing
     * it here with a `?? null` default meant every manual edit silently wiped
     * the provenance of an imported instrument. It is written only on create,
     * by the caller that actually knows it.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected function itemAttributes(array $item): array
    {
        $attributes = [
            'code' => $item['code'],
            'label' => $item['label'] ?? null,
            'points_possible' => $item['points_possible'],
            'scoring_mode' => $item['scoring_mode'] ?? 'points',
            'is_bonus' => $item['is_bonus'] ?? false,
        ];

        // Only when the caller says something about it — absent means "leave
        // whatever is already there", not "clear it".
        if (array_key_exists('source_group_label', $item)) {
            $attributes['source_group_label'] = $item['source_group_label'];
        }

        // Same rule for the teacher's note on the question: `label` always
        // travels (the form owns it), the note does not — editing the element
        // without the key must never erase a comment.
        if (array_key_exists('criterion_note', $item)) {
            $note = is_string($item['criterion_note']) ? InstrumentItem::normalizeNote($item['criterion_note']) : null;
            $attributes['criterion_note'] = $note === '' ? null : $note;
        }

        return $attributes;
    }

    /**
     * @param  list<array{domain_id: int, allocation_percent: float}>  $domains
     */
    protected function syncAllocations(InstrumentItem $item, array $domains): void
    {
        foreach ($domains as $allocation) {
            $item->domainAllocations()->create([
                'domain_id' => $allocation['domain_id'],
                'allocation_percent' => $allocation['allocation_percent'],
            ]);
        }
    }

    /**
     * The domains a class's active profile version assesses — the only domains an
     * item may be allocated to.
     *
     * @return Collection<int, Domain>
     */
    public function domainsFor(SchoolClass $class): Collection
    {
        $version = $class->profileVersion;

        if ($version === null) {
            return collect();
        }

        return Domain::whereIn('id', $version->domains()->pluck('domain_id'))->orderBy('sequence')->get();
    }
}
