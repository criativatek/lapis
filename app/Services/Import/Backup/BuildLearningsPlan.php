<?php

namespace App\Services\Import\Backup;

use App\Models\LearningKind;
use App\Models\LearningLink;
use App\Models\Organization;
use App\Models\ReportLibraryEntry;
use App\Models\User;
use App\Services\Assessment\Descriptors\DescriptorTextGuard;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Schema v63 — o plano das aprendizagens com identidade: `learning_entries` (a biblioteca pessoal do
 * exportador) e `learning_links` (as associações das questões). Corre DEPOIS do plano dos elementos de
 * avaliação, das questões e dos grupos, porque cada associação aponta para um deles.
 *
 * AS APRENDIZAGENS voltam SÓ PARA A MESMA CONTA (o autor primeiro), na organização de destino, PRIVADAS.
 * A IDENTIDADE É O ULID, NUNCA O NOME: o mesmo ulid desta conta é `existing` (ou a que um restauro anterior
 * recriou a partir dele, `restored_from_ulid`); uma designação igual a outra que a conta já tem não junta
 * nada (são duas aprendizagens). Depois, a mesma guarda de nomes da
 * biblioteca e o máximo de aprendizagens ativas (verificado outra vez na escrita, debaixo do bloqueio).
 *
 * AS ASSOCIAÇÕES seguem o seu elemento: restauram-se quando o elemento e a questão (ou o grupo) se
 * restauram ou já existem. A aprendizagem resolve-se pelo ulid — a do ficheiro, ou uma que o destino
 * já tenha (da mesma organização ou do sistema); se não resolver, a associação fica só com a designação
 * do dia em que foi feita, e a pré-visualização di-lo. A associação é facultativa: nunca torna um
 * elemento incompleto. Uma associação já ativa à mesma aprendizagem na mesma questão é `existing`.
 */
class BuildLearningsPlan
{
    use ResolvesBackupReferences;

    public function __construct(private readonly DescriptorTextGuard $guard) {}

    /**
     * @param  array<int, array<string, mixed>>  $entriesIn
     * @param  array<int, array<string, mixed>>  $linksIn
     * @param  Collection<string, array<string, mixed>>  $instrumentsByUlid
     * @param  Collection<string, array<string, mixed>>  $groupsByUlid
     * @param  Collection<string, array<string, mixed>>  $itemsByUlid
     * @param  array<string, string>  $instrumentOf  the file's question and group ulids → the ulid of their element
     * @return array{rows: array{learning_entries: array<int, array<string, mixed>>, learning_links: array<int, array<string, mixed>>}}
     */
    public function build(array $entriesIn, array $linksIn, Organization $destination, User $actor, Collection $instrumentsByUlid, Collection $groupsByUlid, Collection $itemsByUlid, array $instrumentOf = []): array
    {
        $entryRows = $this->entries($entriesIn, $destination, $actor);
        $linkRows = $this->links($linksIn, $destination, $actor, collect($entryRows)->keyBy('ulid'), $instrumentsByUlid, $groupsByUlid, $itemsByUlid, $instrumentOf);

        return ['rows' => ['learning_entries' => $entryRows, 'learning_links' => $linkRows]];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @return list<array<string, mixed>>
     */
    private function entries(array $rowsIn, Organization $destination, User $actor): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $taken = ReportLibraryEntry::query()->withoutGlobalScopes()->whereIn('ulid', collect($rowsIn)->pluck('ulid'))->get()->keyBy('ulid');
        $active = ReportLibraryEntry::query()->withoutGlobalScopes()
            ->where('organization_id', $destination->getKey())
            ->where('user_id', $actor->getKey())
            ->whereIn('kind', LearningKind::kinds())
            ->whereNull('archived_at')
            ->count();
        $room = ReportLibraryEntry::LEARNINGS_PERSONAL_MAX - $active;
        // Uma cópia restaurada noutra organização recria as aprendizagens com ulids novos e guarda o do ficheiro
        // (`restored_from_ulid`): um segundo restauro reconhece-as por ele — nunca pelo nome.
        $restoredFrom = ReportLibraryEntry::query()->withoutGlobalScopes()
            ->where('organization_id', $destination->getKey())
            ->where('user_id', $actor->getKey())
            ->whereIn('kind', LearningKind::kinds())
            ->whereIn('restored_from_ulid', collect($rowsIn)->pluck('ulid'))
            ->pluck('id', 'restored_from_ulid');
        $guard = $this->guard->remembering($actor);
        $rows = [];

        foreach ($rowsIn as $row) {
            $ulid = (string) $row['ulid'];

            // 1. O autor primeiro — antes de qualquer coisa do destino.
            if ($this->resolveAuthor($row['author_email'] ?? null, $actor) === null) {
                $rows[] = ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Esta aprendizagem foi criada por outra conta e não é restaurada: cada professor tem a sua biblioteca.')];

                continue;
            }

            // 2. O mesmo ulid neste destino: é esta aprendizagem (o que já cá está não se recusa nem se reescreve).
            $existing = $taken->get($ulid);

            if ($existing instanceof ReportLibraryEntry && (int) $existing->organization_id === (int) $destination->getKey()) {
                $rows[] = $existing->isLearning() && (int) $existing->user_id === (int) $actor->getKey()
                    ? ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $existing->getKey()]
                    : ['ulid' => $ulid, 'classification' => 'conflict', 'reason' => $this->t('Já existe nesta organização outra entrada da biblioteca com esta identidade.'), 'existing_id' => (int) $existing->getKey()];

                continue;
            }

            // 2-A. Já recriada neste destino por um restauro anterior deste ficheiro.
            if ($restoredFrom->has($ulid)) {
                $rows[] = ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $restoredFrom->get($ulid)];

                continue;
            }

            // 3. Nunca com o nome de um aluno. O motivo identifica a aprendizagem com o nome tapado.
            $texts = [(string) $row['label'], (string) ($row['body'] ?? ''), ...array_map('strval', (array) ($row['aliases'] ?? []))];
            $strong = null;

            foreach ($texts as $text) {
                $match = $text === '' ? null : $guard->inspect($text, $actor);

                if ($match?->strong === true) {
                    $strong = $match;

                    break;
                }
            }

            if ($strong !== null) {
                $rows[] = ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('A aprendizagem «:label» tem o nome de um aluno e não é restaurada: uma aprendizagem serve para vários alunos.', [
                    'label' => $strong->masked((string) $row['label']),
                ])];

                continue;
            }

            // 4. O máximo de aprendizagens ativas por pessoa.
            if (($row['archived'] ?? false) !== true) {
                if ($room <= 0) {
                    $rows[] = ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('A biblioteca já tem :max aprendizagens ativas: esta fica por restaurar.', ['max' => (string) ReportLibraryEntry::LEARNINGS_PERSONAL_MAX])];

                    continue;
                }

                $room--;
            }

            $rows[] = [
                'ulid' => $ulid,
                'classification' => 'new',
                'reason' => null,
                // O ulid está noutra organização (ou é de outra coisa): a aprendizagem nasce com um novo.
                'preserve_ulid' => ! $existing instanceof ReportLibraryEntry,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<string, array<string, mixed>>  $entriesByUlid  the plan rows of the learnings of the file
     * @param  Collection<string, array<string, mixed>>  $instrumentsByUlid
     * @param  Collection<string, array<string, mixed>>  $groupsByUlid
     * @param  Collection<string, array<string, mixed>>  $itemsByUlid
     * @param  array<string, string>  $instrumentOf
     * @return list<array<string, mixed>>
     */
    private function links(array $rowsIn, Organization $destination, User $actor, Collection $entriesByUlid, Collection $instrumentsByUlid, Collection $groupsByUlid, Collection $itemsByUlid, array $instrumentOf): array
    {
        if ($rowsIn === []) {
            return [];
        }

        $lookups = $this->ulidLookups(LearningLink::class, collect($rowsIn)->pluck('ulid'), $destination);

        // As aprendizagens que o destino já tem, pelo ulid (da mesma organização, de qualquer dono, ou do sistema).
        $destinationEntries = ReportLibraryEntry::query()->withoutGlobalScopes()
            ->whereIn('ulid', collect($rowsIn)->pluck('entry_ulid')->filter()->unique())
            ->whereIn('kind', LearningKind::kinds())
            ->where(fn ($query) => $query->where('organization_id', $destination->getKey())->orWhereNull('organization_id'))
            ->pluck('id', 'ulid');

        // As associações ativas das questões que já existem: a mesma aprendizagem na mesma questão não se repete.
        $existingItemIds = $itemsByUlid->filter(fn (array $item): bool => ($item['classification'] ?? null) === 'existing' && isset($item['existing_id']))
            ->map(fn (array $item): int => (int) $item['existing_id']);
        $itemLinks = $existingItemIds->isEmpty()
            ? collect()
            : LearningLink::query()->where('organization_id', $destination->getKey())
                ->whereIn('instrument_item_id', $existingItemIds->values())
                ->get();
        $activeByItem = $itemLinks->filter(fn (LearningLink $link): bool => $link->removed_at === null && $link->entry_id !== null)
            ->keyBy(fn (LearningLink $link): string => $link->instrument_item_id.':'.$link->entry_id);
        // Uma associação recriada por um restauro anterior desta cópia (ulid de outra organização): a mesma
        // questão, a mesma designação e o mesmo instante em que foi feita.
        $byMoment = $itemLinks->keyBy(fn (LearningLink $link): string => $link->instrument_item_id.':'.$link->entry_label_snapshot.':'.$link->created_at->format('Y-m-d H:i:s'));

        $rows = [];

        foreach ($rowsIn as $row) {
            $ulid = (string) $row['ulid'];
            $instrument = $instrumentsByUlid->get($row['instrument_ulid']);

            if ($this->isDeleted($instrument)) {
                $rows[] = $this->inheritedDeletedRow($ulid);

                continue;
            }

            $item = $row['item_ulid'] === null ? null : $itemsByUlid->get($row['item_ulid']);
            $group = $row['group_ulid'] === null ? null : $groupsByUlid->get($row['group_ulid']);

            $existing = $lookups['existing']->get($ulid);

            if ($existing instanceof LearningLink) {
                $sameTarget = (int) $existing->instrument_id === $this->destinationId($instrument)
                    && ($existing->instrument_item_id === null ? null : (int) $existing->instrument_item_id) === ($row['item_ulid'] === null ? null : $this->destinationId($item))
                    && ($existing->instrument_group_id === null ? null : (int) $existing->instrument_group_id) === ($row['group_ulid'] === null ? null : $this->destinationId($group));

                $rows[] = $sameTarget
                    ? ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $existing->getKey()]
                    : ['ulid' => $ulid, 'classification' => 'conflict', 'reason' => $this->t('Já existe uma associação com esta identidade, numa outra questão ou noutro elemento de avaliação.'), 'existing_id' => (int) $existing->getKey()];

                continue;
            }

            // A questão (ou o grupo) tem de ser do elemento da associação, como o ficheiro o diz.
            $target = $row['item_ulid'] ?? $row['group_ulid'];

            if ($target !== null && ($instrumentOf[$target] ?? null) !== $row['instrument_ulid']) {
                $rows[] = ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('A questão desta associação a uma aprendizagem não é do elemento de avaliação indicado.')];

                continue;
            }

            if (! $this->resolvable($instrument) || ($row['item_ulid'] !== null && ! $this->resolvable($item)) || ($row['group_ulid'] !== null && ! $this->resolvable($group))) {
                $rows[] = ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('O elemento de avaliação ou a questão desta associação a uma aprendizagem não pode ser restaurado.')];

                continue;
            }

            // A aprendizagem: a do ficheiro (nova ou que já existe), senão uma que o destino tenha; senão, só a designação.
            $entryUlid = $row['entry_ulid'];
            $fileEntry = $entryUlid === null ? null : $entriesByUlid->get($entryUlid);
            $entryResolved = $fileEntry !== null && in_array($fileEntry['classification'], ['new', 'existing'], true);
            $entryExistingId = $entryResolved
                ? (isset($fileEntry['existing_id']) ? (int) $fileEntry['existing_id'] : null)
                : ($entryUlid === null ? null : ($destinationEntries->has($entryUlid) ? (int) $destinationEntries->get($entryUlid) : null));
            $snapshotOnly = $entryUlid !== null && ! $entryResolved && $entryExistingId === null;

            $itemRealId = $row['item_ulid'] === null ? null : $this->destinationId($item);

            if ($itemRealId !== null && $lookups['elsewhere']->has($ulid)) {
                $moment = Carbon::parse((string) $row['created_at'])->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
                $twin = $byMoment->get("{$itemRealId}:{$row['entry_label_snapshot']}:{$moment}");

                if ($twin instanceof LearningLink) {
                    $rows[] = ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $twin->getKey()];

                    continue;
                }
            }

            if (($row['removed_at'] ?? null) === null && $itemRealId !== null && $entryExistingId !== null && $activeByItem->has("{$itemRealId}:{$entryExistingId}")) {
                $rows[] = ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $activeByItem->get("{$itemRealId}:{$entryExistingId}")->getKey()];

                continue;
            }

            $rows[] = [
                'ulid' => $ulid,
                'classification' => 'new',
                'reason' => null,
                'preserve_ulid' => ! $lookups['elsewhere']->has($ulid),
                'entry_existing_id' => $entryResolved ? null : $entryExistingId,
                'entry_from_file' => $entryResolved,
                'created_by' => $this->resolveAuthor($row['created_by_email'] ?? null, $actor),
                'removed_by' => $this->resolveAuthor($row['removed_by_email'] ?? null, $actor),
                'notice' => $snapshotOnly ? $this->t('A aprendizagem desta associação não está nesta conta: a associação é restaurada só com a designação do dia em que foi feita.') : null,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>|null  $row
     */
    private function resolvable(?array $row): bool
    {
        return $row !== null && in_array($row['classification'] ?? null, ['new', 'existing'], true);
    }

    /**
     * The destination id of a row the plan classified `existing` or `conflict` (null for a new one).
     *
     * @param  array<string, mixed>|null  $row
     */
    private function destinationId(?array $row): ?int
    {
        return $row !== null && in_array($row['classification'] ?? null, ['existing', 'conflict'], true) && isset($row['existing_id'])
            ? (int) $row['existing_id']
            : null;
    }
}
