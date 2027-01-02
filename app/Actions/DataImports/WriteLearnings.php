<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\Domain;
use App\Models\LearningKind;
use App\Models\LearningLink;
use App\Models\LibraryEntryAlias;
use App\Models\Organization;
use App\Models\ReportLibraryEntry;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Escreve o que o plano classificou como `new` no esquema v63: as aprendizagens do exportador (sempre em
 * nome da conta que confirma, na organização de destino, PRIVADAS, com as outras designações) e as
 * associações das questões, DEPOIS dos elementos, grupos e questões (os mapas que WriteAssessmentData
 * acabou de construir).
 *
 * A disciplina e o domínio de uma aprendizagem são só sugestão: resolvem-se pelo que o restauro escreveu
 * ou pelo que o destino já tem com o mesmo ulid; senão ficam vazios (a aprendizagem continua a mesma).
 *
 * Depois do bloqueio por utilizador, o máximo de aprendizagens ativas volta a verificar-se, e uma
 * associação ativa que entretanto apareceu na mesma questão para a mesma aprendizagem não se repete: fica
 * de fora só essa linha, em `$skipped`.
 */
class WriteLearnings
{
    use ResolvesWrittenReferences;

    /** @var array<string, int> the file's learning ulid → the destination id (new ∪ existing) */
    public array $entryIdsByUlid = [];

    /**
     * As linhas `new` que não se escreveram, com o motivo (frases fixas, nunca o texto).
     *
     * @var list<array{ulid: string, reason: string}>
     */
    public array $skipped = [];

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $rows  the plan rows
     * @param  array<string, mixed>  $canonical  the snapshot
     * @param  array<string, int>  $instrumentsByUlid
     * @param  array<string, int>  $groupsByUlid
     * @param  array<string, int>  $itemsByUlid
     * @param  array<string, int>  $subjectsByUlid
     * @param  array<string, int>  $domainsByUlid
     * @return array{entries: int, links: int}
     */
    public function write(
        array $rows,
        array $canonical,
        Organization $organization,
        User $actor,
        array $instrumentsByUlid,
        array $groupsByUlid,
        array $itemsByUlid,
        array $subjectsByUlid,
        array $domainsByUlid,
    ): array {
        $entries = $this->writeEntries($rows['learning_entries'] ?? [], $canonical['learning_entries'] ?? [], $organization, $actor, $subjectsByUlid, $domainsByUlid);
        $links = $this->writeLinks($rows['learning_links'] ?? [], $canonical['learning_links'] ?? [], $organization, $instrumentsByUlid, $groupsByUlid, $itemsByUlid);

        return ['entries' => $entries, 'links' => $links];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, array<string, mixed>>  $canonical
     * @param  array<string, int>  $subjectsByUlid
     * @param  array<string, int>  $domainsByUlid
     */
    private function writeEntries(array $rows, array $canonical, Organization $organization, User $actor, array $subjectsByUlid, array $domainsByUlid): int
    {
        foreach ($rows as $row) {
            if ($row['classification'] === 'existing' && isset($row['existing_id'])) {
                $this->entryIdsByUlid[(string) $row['ulid']] = (int) $row['existing_id'];
            }
        }

        $new = array_values(array_filter($rows, fn (array $row): bool => $row['classification'] === 'new'));

        if ($new === []) {
            return 0;
        }

        $details = collect($canonical)->keyBy('ulid');

        // O mesmo bloqueio por utilizador das escritas da biblioteca (dentro da transação do restauro).
        User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
        $active = ReportLibraryEntry::query()->withoutGlobalScopes()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $actor->getKey())
            ->whereIn('kind', LearningKind::kinds())
            ->whereNull('archived_at')
            ->lockForUpdate()
            ->count();

        $created = 0;
        $written = [];

        foreach ($new as $row) {
            $detail = $details->get($row['ulid']);

            if ($detail === null) {
                continue;
            }

            if (! $detail['archived'] && $active >= ReportLibraryEntry::LEARNINGS_PERSONAL_MAX) {
                $this->skipped[] = ['ulid' => (string) $row['ulid'], 'reason' => (string) __('A biblioteca já tem :max aprendizagens ativas: esta fica por restaurar.', ['max' => (string) ReportLibraryEntry::LEARNINGS_PERSONAL_MAX])];

                continue;
            }

            $entry = new ReportLibraryEntry;
            $entry->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organization->getKey(),
                'user_id' => $actor->getKey(),
                'created_by' => $actor->getKey(),
                'kind' => $detail['kind'],
                'label' => $detail['label'],
                'body' => $detail['body'],
                'subject_id' => $this->referenced($detail['subject_ulid'], $subjectsByUlid, Subject::class, $organization),
                'domain_id' => $this->referenced($detail['domain_ulid'], $domainsByUlid, Domain::class, $organization),
                'grade_level' => $detail['grade_level'],
                'revision' => $detail['revision'],
                // Recriada com um ulid novo (o do ficheiro é de outra organização): guarda-se de onde veio.
                'restored_from_ulid' => ($row['preserve_ulid'] ?? true) === false ? (string) $row['ulid'] : null,
                'active' => true,
                'shared_at' => null,
                'archived_at' => $detail['archived'] ? now() : null,
            ])->save();

            foreach ($detail['aliases'] as $text) {
                (new LibraryEntryAlias)->forceFill([
                    'organization_id' => $organization->getKey(),
                    'entry_id' => $entry->getKey(),
                    'text' => $text,
                    'created_by' => $actor->getKey(),
                ])->save();
            }

            $this->entryIdsByUlid[(string) $row['ulid']] = (int) $entry->getKey();
            $written[(string) $row['ulid']] = $entry;
            $created++;
            $active += $detail['archived'] ? 0 : 1;
        }

        // A hierarquia e a junção, só entre as que este restauro escreveu ou que a conta já tinha.
        foreach ($written as $ulid => $entry) {
            $detail = $details->get($ulid);
            $parent = $detail['parent_ulid'] === null ? null : ($this->entryIdsByUlid[$detail['parent_ulid']] ?? null);
            $merged = $detail['merged_into_ulid'] === null ? null : ($this->entryIdsByUlid[$detail['merged_into_ulid']] ?? null);

            if ($parent !== null || $merged !== null) {
                $entry->forceFill(['parent_id' => $parent, 'merged_into_id' => $merged])->save();
            }
        }

        return $created;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, array<string, mixed>>  $canonical
     * @param  array<string, int>  $instrumentsByUlid
     * @param  array<string, int>  $groupsByUlid
     * @param  array<string, int>  $itemsByUlid
     */
    private function writeLinks(array $rows, array $canonical, Organization $organization, array $instrumentsByUlid, array $groupsByUlid, array $itemsByUlid): int
    {
        $details = collect($canonical)->keyBy('ulid');
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $detail = $details->get($row['ulid']);

            if ($detail === null) {
                continue;
            }

            $instrumentId = $this->resolveId($detail['instrument_ulid'], $instrumentsByUlid);
            $itemId = $this->resolveId($detail['item_ulid'], $itemsByUlid);
            $groupId = $this->resolveId($detail['group_ulid'], $groupsByUlid);

            if ($instrumentId === null || ($detail['item_ulid'] !== null && $itemId === null) || ($detail['group_ulid'] !== null && $groupId === null)) {
                continue;
            }

            $entryId = ($row['entry_from_file'] ?? false) === true
                ? ($this->entryIdsByUlid[(string) $detail['entry_ulid']] ?? null)
                : (isset($row['entry_existing_id']) ? (int) $row['entry_existing_id'] : null);

            // Entre o plano e a escrita, a mesma aprendizagem pode ter sido associada à mesma questão.
            if ($detail['removed_at'] === null && $itemId !== null && $entryId !== null && LearningLink::query()
                ->where('instrument_item_id', $itemId)->where('entry_id', $entryId)->whereNull('removed_at')->exists()) {
                $this->skipped[] = ['ulid' => (string) $row['ulid'], 'reason' => (string) __('Esta aprendizagem já está associada a esta questão: não foi restaurada outra vez.')];

                continue;
            }

            $link = new LearningLink;
            $link->timestamps = false;
            $createdAt = $this->instant($detail['created_at']) ?? now()->format('Y-m-d H:i:s');
            $link->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organization->getKey(),
                'instrument_id' => $instrumentId,
                'instrument_group_id' => $groupId,
                'instrument_item_id' => $itemId,
                'entry_id' => $entryId,
                'role' => $detail['role'],
                'share_percent' => $detail['share_percent'],
                'complexity' => $detail['complexity'],
                'entry_label_snapshot' => $detail['entry_label_snapshot'],
                'entry_revision' => $detail['entry_revision'],
                'source_version_label' => $detail['source_version_label'],
                'origin' => $detail['origin'],
                'created_by' => $row['created_by'] ?? null,
                'removed_by' => $detail['removed_at'] === null ? null : ($row['removed_by'] ?? null),
                'removed_at' => $this->instant($detail['removed_at']),
                'created_at' => $createdAt,
                'updated_at' => $this->instant($detail['removed_at']) ?? $createdAt,
            ])->save();
            $created++;
        }

        return $created;
    }

    /**
     * The id of a subject or a domain: the one this restore wrote, or the destination's own with the same
     * ulid; otherwise none (a suggestion, never required).
     *
     * @param  array<string, int>  $byUlid
     * @param  class-string<Subject|Domain>  $model
     */
    private function referenced(?string $ulid, array $byUlid, string $model, Organization $organization): ?int
    {
        if ($ulid === null) {
            return null;
        }

        if (isset($byUlid[$ulid])) {
            return $byUlid[$ulid];
        }

        $id = $model::query()->withoutGlobalScopes()->where('organization_id', $organization->getKey())->where('ulid', $ulid)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** A wall-clock time in the app's time zone, as Eloquent writes every other timestamp. */
    private function instant(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse((string) $value)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
