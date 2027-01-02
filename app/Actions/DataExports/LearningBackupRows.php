<?php

namespace App\Actions\DataExports;

use App\Models\Domain;
use App\Models\Instrument;
use App\Models\InstrumentGroup;
use App\Models\InstrumentItem;
use App\Models\LearningKind;
use App\Models\LearningLink;
use App\Models\ReportLibraryEntry;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Schema v63 — AS APRENDIZAGENS COM IDENTIDADE:
 *
 *  - `learning_entries`: a biblioteca pessoal de aprendizagens DO EXPORTADOR na organização exportada
 *    (também as arquivadas), com as outras designações dentro de cada linha (`aliases`). As de colegas
 *    e as do sistema não viajam (as do sistema existem em qualquer instalação, pelo ulid).
 *  - `learning_links`: as associações das questões (ou grupos, ou elementos) dos elementos de
 *    avaliação que o ficheiro já leva, também as desassociadas (`removed_at`): a história da questão.
 *    A aprendizagem vai pelo ulid; a designação do dia da associação vai sempre
 *    (`entry_label_snapshot`), para a associação continuar legível mesmo sem a entrada.
 *
 * Nunca leva `id`, `organization_id` nem ids de utilizador: as referências são ulids e os autores são
 * emails. Sem dados de alunos: as associações são da questão, não de um aluno.
 */
class LearningBackupRows
{
    /**
     * @param  Collection<int, Instrument>  $instruments
     * @param  Collection<int, InstrumentGroup>  $groups
     * @param  Collection<int, InstrumentItem>  $items
     * @return array{learning_entries: list<array<string, mixed>>, learning_links: list<array<string, mixed>>}
     */
    public function for(User $user, Collection $instruments, Collection $groups, Collection $items): array
    {
        $entries = ReportLibraryEntry::query()
            ->whereIn('kind', LearningKind::kinds())
            ->where('user_id', $user->getKey())
            ->whereNotNull('organization_id')
            ->with('aliases:id,entry_id,text')
            ->orderBy('id')
            ->get();

        $entryUlids = ReportLibraryEntry::query()
            ->whereIn('kind', LearningKind::kinds())
            ->pluck('ulid', 'id');
        $subjectUlids = Subject::query()->whereIn('id', $entries->pluck('subject_id')->filter()->unique())->pluck('ulid', 'id');
        $domainUlids = Domain::query()->whereIn('id', $entries->pluck('domain_id')->filter()->unique())->pluck('ulid', 'id');
        $ownUlids = $entries->pluck('ulid', 'id');

        $entryRows = $entries->map(fn (ReportLibraryEntry $entry): array => [
            'ulid' => (string) $entry->ulid,
            'author_email' => (string) $user->email,
            'kind' => $entry->kind,
            'label' => $entry->label,
            'body' => $entry->body,
            'subject_ulid' => $entry->subject_id === null ? null : ($subjectUlids->get($entry->subject_id) === null ? null : (string) $subjectUlids->get($entry->subject_id)),
            'domain_ulid' => $entry->domain_id === null ? null : ($domainUlids->get($entry->domain_id) === null ? null : (string) $domainUlids->get($entry->domain_id)),
            'grade_level' => $entry->grade_level,
            // Só entre as do próprio, que viajam com ela.
            'parent_ulid' => $entry->parent_id === null ? null : ($ownUlids->get($entry->parent_id) === null ? null : (string) $ownUlids->get($entry->parent_id)),
            'merged_into_ulid' => $entry->merged_into_id === null ? null : ($ownUlids->get($entry->merged_into_id) === null ? null : (string) $ownUlids->get($entry->merged_into_id)),
            'archived' => $entry->isArchived(),
            'revision' => (int) $entry->revision,
            'aliases' => $entry->aliases->pluck('text')->map(fn ($text): string => (string) $text)->values()->all(),
        ])->values()->all();

        $instrumentUlids = $instruments->pluck('ulid', 'id');
        $groupUlids = $groups->pluck('ulid', 'id');
        $itemUlids = $items->pluck('ulid', 'id');

        $emails = [];
        $emailOf = function (?int $userId) use (&$emails): ?string {
            if ($userId === null) {
                return null;
            }

            if (! array_key_exists($userId, $emails)) {
                $emails[$userId] = User::query()->withoutGlobalScopes()->whereKey($userId)->value('email');
            }

            return $emails[$userId] === null ? null : (string) $emails[$userId];
        };

        $links = $instrumentUlids->isEmpty()
            ? collect()
            : LearningLink::query()->whereIn('instrument_id', $instrumentUlids->keys())->orderBy('id')->get();

        $linkRows = $links
            // Só o que o ficheiro consegue apontar: a questão e o grupo têm de viajar também.
            ->filter(fn (LearningLink $link): bool => ($link->instrument_item_id === null || $itemUlids->has($link->instrument_item_id))
                && ($link->instrument_group_id === null || $groupUlids->has($link->instrument_group_id)))
            ->map(fn (LearningLink $link): array => [
                'ulid' => (string) $link->ulid,
                'instrument_ulid' => (string) $instrumentUlids->get($link->instrument_id),
                'group_ulid' => $link->instrument_group_id === null ? null : (string) $groupUlids->get($link->instrument_group_id),
                'item_ulid' => $link->instrument_item_id === null ? null : (string) $itemUlids->get($link->instrument_item_id),
                'entry_ulid' => $link->entry_id === null ? null : ($entryUlids->get($link->entry_id) === null ? null : (string) $entryUlids->get($link->entry_id)),
                'entry_label_snapshot' => $link->entry_label_snapshot,
                'entry_revision' => (int) $link->entry_revision,
                'source_version_label' => $link->source_version_label,
                'role' => $link->role,
                'share_percent' => $link->share_percent === null ? null : (string) $link->share_percent,
                'complexity' => $link->complexity,
                'origin' => $link->origin,
                'created_by_email' => $emailOf($link->created_by === null ? null : (int) $link->created_by),
                'removed_by_email' => $emailOf($link->removed_by === null ? null : (int) $link->removed_by),
                'created_at' => $link->created_at->toIso8601String(),
                'removed_at' => $link->removed_at?->toIso8601String(),
            ])->values()->all();

        return ['learning_entries' => array_values($entryRows), 'learning_links' => array_values($linkRows)];
    }
}
