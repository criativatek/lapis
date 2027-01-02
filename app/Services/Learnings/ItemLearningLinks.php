<?php

namespace App\Services\Learnings;

use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\LearningLink;
use App\Models\ReportLibraryEntry;
use App\Models\User;
use App\Services\Audit\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * AS APRENDIZAGENS DE CADA QUESTÃO: ler para a grelha e gravar o que o professor escolheu.
 *
 * O MOTOR DE CÁLCULO NÃO ENTRA AQUI. Nada disto altera pontuações, cotações, domínios, classificações
 * ou propostas; é metadado pedagógico, como o «Conteúdo» da questão.
 *
 * DESASSOCIAR NUNCA APAGA: a linha fica, com `removed_at`/`removed_by`. Voltar a associar a mesma
 * aprendizagem cria uma associação nova (a história mostra os dois períodos).
 *
 * VÁRIAS APRENDIZAGENS SEM DISTRIBUIÇÃO: associações simples (`role` e `share_percent` NULL). A questão
 * é evidência partilhada de todas; a cotação não se reparte.
 *
 * NUNCA POR NOME: só se associa uma entrada escolhida pelo ulid, visível a quem grava
 * (`learningsVisibleTo()`: as suas e as do sistema). Nenhuma associação nasce do `label` da questão.
 */
class ItemLearningLinks
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * As associações ativas de cada questão do elemento, pela ordem em que foram feitas: questão (ulid)
     * → lista. `mine` diz se a aprendizagem está na biblioteca de quem vê (as outras mostram-se, mas
     * só se tiram de propósito).
     *
     * @return array<string, list<array{ulid: string, entry_ulid: string|null, label: string, kind_label: string, mine: bool}>>
     */
    public function forInstrument(Instrument $instrument, User $viewer): array
    {
        $items = $instrument->items()->pluck('ulid', 'id');
        $visible = $this->visibleEntryIds($viewer);

        $links = LearningLink::query()
            ->where('instrument_id', $instrument->getKey())
            ->whereNotNull('instrument_item_id')
            ->active()
            ->with('entry')
            ->orderBy('id')
            ->get();

        $byItem = [];

        foreach ($links as $link) {
            $itemUlid = $items->get($link->instrument_item_id);

            if ($itemUlid === null) {
                continue;
            }

            $byItem[(string) $itemUlid][] = $this->present($link, $visible);
        }

        return $byItem;
    }

    /**
     * Grava as aprendizagens de uma questão: as `entries` pedidas (ulids de aprendizagens visíveis) ficam
     * associadas; das associações que a pessoa tinha no ecrã (`seenLinks`), as de aprendizagens visíveis
     * que já não estão em `entries` saem; as de `removeLinks` (associações a entradas que a pessoa não vê)
     * também. Tudo o resto — incluindo o que outro separador ou um colega acrescentou depois de a pessoa
     * abrir a grelha — fica como estava.
     *
     * @param  list<string>  $entryUlids
     * @param  list<string>  $seenLinkUlids
     * @param  list<string>  $removeLinkUlids
     * @return list<array{ulid: string, entry_ulid: string|null, label: string, kind_label: string, mine: bool}>
     */
    public function sync(Instrument $instrument, InstrumentItem $item, array $entryUlids, array $seenLinkUlids, array $removeLinkUlids, User $actor): array
    {
        $result = DB::transaction(function () use ($instrument, $item, $entryUlids, $seenLinkUlids, $removeLinkUlids, $actor): array {
            // Uma gravação de cada vez por questão: dois separadores não criam a mesma associação duas vezes.
            InstrumentItem::query()->whereKey($item->getKey())->lockForUpdate()->first();

            $active = LearningLink::query()
                ->where('instrument_item_id', $item->getKey())
                ->active()
                ->lockForUpdate()
                ->get();

            $visible = $this->visibleEntryIds($actor);
            $wanted = ReportLibraryEntry::query()
                ->learningsVisibleTo($actor)
                ->whereIn('ulid', $entryUlids)
                ->get()
                ->keyBy('ulid');

            $alreadyLinked = $active->pluck('entry_id')->filter()->map(fn ($id): int => (int) $id)->all();

            foreach ($entryUlids as $ulid) {
                $entry = $wanted->get($ulid);

                // Uma aprendizagem arquivada só fica se já estava associada; nunca se associa de novo.
                if ($entry === null || ($entry->isArchived() && ! in_array((int) $entry->getKey(), $alreadyLinked, true))) {
                    throw ValidationException::withMessages(['entries' => __('Uma das aprendizagens escolhidas já não está disponível. Volte a abrir a lista.')]);
                }
            }

            $wantedIds = $wanted->map(fn (ReportLibraryEntry $entry): int => (int) $entry->getKey())->values()->all();
            $removed = 0;
            $added = 0;

            foreach ($active as $link) {
                $entryId = $link->entry_id === null ? null : (int) $link->entry_id;
                $isVisible = $entryId !== null && isset($visible[$entryId]);
                $leaves = $isVisible
                    ? ! in_array($entryId, $wantedIds, true) && in_array($link->ulid, $seenLinkUlids, true)
                    : in_array($link->ulid, $removeLinkUlids, true);

                if ($leaves) {
                    $link->forceFill(['removed_at' => now(), 'removed_by' => $actor->getKey()])->save();
                    $removed++;
                }
            }

            $stillActive = $active->filter(fn (LearningLink $link): bool => $link->removed_at === null);

            if ($stillActive->count() + count(array_diff($wantedIds, $alreadyLinked)) > LearningLink::PER_ITEM_MAX) {
                throw ValidationException::withMessages(['entries' => __('Uma questão tem no máximo :max aprendizagens.', ['max' => LearningLink::PER_ITEM_MAX])]);
            }

            foreach ($entryUlids as $ulid) {
                /** @var ReportLibraryEntry $entry */
                $entry = $wanted->get($ulid);

                if (in_array((int) $entry->getKey(), $alreadyLinked, true)) {
                    continue;
                }

                (new LearningLink)->forceFill([
                    'organization_id' => $instrument->organization_id,
                    'instrument_id' => $instrument->getKey(),
                    'instrument_group_id' => null,
                    'instrument_item_id' => $item->getKey(),
                    'entry_id' => $entry->getKey(),
                    'role' => null,
                    'share_percent' => null,
                    'entry_label_snapshot' => $entry->label,
                    'entry_revision' => (int) ($entry->revision ?? 1),
                    'source_version_label' => $entry->curriculumSource?->version_label,
                    'origin' => LearningLink::ORIGIN_TEACHER,
                    'created_by' => $actor->getKey(),
                ])->save();
                $added++;
            }

            return ['added' => $added, 'removed' => $removed];
        });

        if ($result['added'] + $result['removed'] > 0) {
            $this->audit->record(
                'instrument.item_learnings_updated',
                $instrument,
                $actor,
                "Aprendizagens da questão {$item->code} de «{$instrument->title}» atualizadas.",
                ['instrument_id' => $instrument->getKey(), 'item_id' => $item->getKey(), 'added' => $result['added'], 'removed' => $result['removed']],
            );
        }

        return $this->forInstrument($instrument, $actor)[(string) $item->ulid] ?? [];
    }

    /**
     * @return array<int, true> the ids of the learnings the person sees
     */
    private function visibleEntryIds(User $user): array
    {
        $ids = ReportLibraryEntry::query()
            ->learningsVisibleTo($user)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_fill_keys($ids, true);
    }

    /**
     * @param  array<int, true>  $visible
     * @return array{ulid: string, entry_ulid: string|null, label: string, kind_label: string, mine: bool}
     */
    private function present(LearningLink $link, array $visible): array
    {
        $entry = $link->entry;
        $mine = $entry instanceof ReportLibraryEntry && isset($visible[(int) $entry->getKey()]);

        return [
            'ulid' => (string) $link->ulid,
            'entry_ulid' => $mine ? (string) $entry->ulid : null,
            // Na biblioteca de quem vê, a designação atual; senão, a do dia da associação.
            'label' => $mine ? $entry->label : $link->entry_label_snapshot,
            'kind_label' => $mine ? ($entry->learningKind()?->label() ?? '') : '',
            'mine' => $mine,
        ];
    }
}
