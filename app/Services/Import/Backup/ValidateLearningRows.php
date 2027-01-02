<?php

namespace App\Services\Import\Backup;

use App\Models\LearningKind;
use App\Models\LearningLink;
use App\Models\LibraryEntryAlias;
use App\Models\ReportLibraryEntry;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Schema v63 — valida `learning_entries` (a biblioteca pessoal de aprendizagens do exportador) e
 * `learning_links` (as associações das questões dos elementos que o ficheiro leva). A lista branca é
 * exatamente o que LearningBackupRows escreve; `id`, `organization_id`, `user_id`, a fonte curricular e a
 * referência oficial caem mesmo que um ficheiro editado à mão os traga (uma entrada pessoal nunca os
 * tem). Ausentes num backup ≤62 ⇒ nenhuma linha, nunca um erro. Os motivos são frases fixas — nunca o
 * texto.
 */
final class ValidateLearningRows
{
    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array{learning_entries: list<array<string, mixed>>, learning_links: list<array<string, mixed>>}
     */
    public function validate(array $decoded, array &$rowIssues): array
    {
        return [
            'learning_entries' => $this->entries($decoded['learning_entries'] ?? [], $rowIssues),
            'learning_links' => $this->links($decoded['learning_links'] ?? [], $rowIssues),
        ];
    }

    /**
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     *
     * @param-out list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     *
     * @return list<array<string, mixed>>
     */
    private function entries(mixed $rowsIn, array &$rowIssues): array
    {
        if (! is_array($rowsIn)) {
            return [];
        }

        $valid = [];
        $seen = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $ulid = $row['ulid'] ?? null;
            $label = is_string($row['label'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $row['label']) ?? '') : '';
            $body = $row['body'] ?? null;
            $grade = $row['grade_level'] ?? null;
            $aliases = $row['aliases'] ?? [];

            $ok = $this->isUlid($ulid)
                && is_string($row['kind'] ?? null) && LearningKind::tryFrom($row['kind']) !== null
                && $label !== '' && mb_strlen($label) <= ReportLibraryEntry::LEARNING_LABEL_MAX
                && ($body === null || (is_string($body) && mb_strlen($body) <= ReportLibraryEntry::LEARNING_BODY_MAX))
                && ($grade === null || (is_string($grade) && mb_strlen($grade) <= ReportLibraryEntry::LEARNING_GRADE_MAX))
                && $this->optionalUlid($row['subject_ulid'] ?? null)
                && $this->optionalUlid($row['domain_ulid'] ?? null)
                && $this->optionalUlid($row['parent_ulid'] ?? null)
                && $this->optionalUlid($row['merged_into_ulid'] ?? null)
                && is_bool($row['archived'] ?? false)
                && $this->positiveInt($row['revision'] ?? 1)
                && is_array($aliases) && count($aliases) <= LibraryEntryAlias::PER_ENTRY_MAX;

            $cleanAliases = [];

            if ($ok) {
                foreach ($aliases as $alias) {
                    $text = is_string($alias) ? trim(preg_replace('/\s+/u', ' ', $alias) ?? '') : '';

                    if ($text === '' || mb_strlen($text) > LibraryEntryAlias::TEXT_MAX) {
                        $ok = false;

                        break;
                    }

                    $cleanAliases[ReportLibraryEntry::aliasKey($text)] ??= $text;
                }
            }

            if (! $ok) {
                $rowIssues[] = ['domain' => 'learning_entries', 'ulid' => $this->isUlid($ulid) ? (string) $ulid : null, 'reason' => (string) __('Aprendizagem com campos em falta ou inválidos.')];

                continue;
            }

            if (isset($seen[$ulid])) {
                $rowIssues[] = ['domain' => 'learning_entries', 'ulid' => (string) $ulid, 'reason' => (string) __('Aprendizagem duplicada neste ficheiro.')];

                continue;
            }

            $seen[$ulid] = true;
            $valid[] = [
                'ulid' => $ulid,
                'author_email' => is_string($row['author_email'] ?? null) ? $row['author_email'] : null,
                'kind' => $row['kind'],
                'label' => $label,
                'body' => is_string($body) && trim($body) !== '' ? $body : null,
                'subject_ulid' => $row['subject_ulid'] ?? null,
                'domain_ulid' => $row['domain_ulid'] ?? null,
                'grade_level' => is_string($grade) && trim($grade) !== '' ? trim($grade) : null,
                'parent_ulid' => $row['parent_ulid'] ?? null,
                'merged_into_ulid' => $row['merged_into_ulid'] ?? null,
                'archived' => ($row['archived'] ?? false) === true,
                'revision' => (int) ($row['revision'] ?? 1),
                'aliases' => array_values($cleanAliases),
            ];
        }

        return $valid;
    }

    /**
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     *
     * @param-out list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     *
     * @return list<array<string, mixed>>
     */
    private function links(mixed $rowsIn, array &$rowIssues): array
    {
        if (! is_array($rowsIn)) {
            return [];
        }

        $valid = [];
        $seen = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $ulid = $row['ulid'] ?? null;
            $snapshot = is_string($row['entry_label_snapshot'] ?? null) ? trim($row['entry_label_snapshot']) : '';
            $role = $row['role'] ?? null;
            $share = $row['share_percent'] ?? null;
            $origin = $row['origin'] ?? LearningLink::ORIGIN_TEACHER;

            $ok = $this->isUlid($ulid)
                && $this->isUlid($row['instrument_ulid'] ?? null)
                && $this->optionalUlid($row['group_ulid'] ?? null)
                && $this->optionalUlid($row['item_ulid'] ?? null)
                // O alvo é a questão, senão o grupo, senão o elemento: nunca os dois.
                && (($row['group_ulid'] ?? null) === null || ($row['item_ulid'] ?? null) === null)
                && $this->optionalUlid($row['entry_ulid'] ?? null)
                && $snapshot !== '' && mb_strlen($snapshot) <= ReportLibraryEntry::LEARNING_LABEL_MAX
                && ($role === null || in_array($role, LearningLink::ROLES, true))
                && $this->validShare($share, $role)
                && is_string($origin) && in_array($origin, LearningLink::ORIGINS, true)
                && (($row['complexity'] ?? null) === null || (is_string($row['complexity']) && mb_strlen($row['complexity']) <= 16));

            $ok = $ok
                && (($row['source_version_label'] ?? null) === null || (is_string($row['source_version_label']) && mb_strlen($row['source_version_label']) <= 64))
                && $this->positiveInt($row['entry_revision'] ?? 1)
                && $this->validInstant($row['created_at'] ?? null, false)
                && $this->validInstant($row['removed_at'] ?? null, true);

            if (! $ok) {
                $rowIssues[] = ['domain' => 'learning_links', 'ulid' => $this->isUlid($ulid) ? (string) $ulid : null, 'reason' => (string) __('Associação a uma aprendizagem com campos em falta ou inválidos.')];

                continue;
            }

            if (isset($seen[$ulid])) {
                $rowIssues[] = ['domain' => 'learning_links', 'ulid' => (string) $ulid, 'reason' => (string) __('Associação a uma aprendizagem duplicada neste ficheiro.')];

                continue;
            }

            $seen[$ulid] = true;
            $valid[] = [
                'ulid' => $ulid,
                'instrument_ulid' => $row['instrument_ulid'],
                'group_ulid' => $row['group_ulid'] ?? null,
                'item_ulid' => $row['item_ulid'] ?? null,
                'entry_ulid' => $row['entry_ulid'] ?? null,
                'entry_label_snapshot' => $snapshot,
                'entry_revision' => (int) ($row['entry_revision'] ?? 1),
                'source_version_label' => $row['source_version_label'] ?? null,
                'role' => $role,
                'share_percent' => $share === null ? null : (string) $share,
                'complexity' => $row['complexity'] ?? null,
                'origin' => $origin,
                'created_by_email' => is_string($row['created_by_email'] ?? null) ? $row['created_by_email'] : null,
                'removed_by_email' => is_string($row['removed_by_email'] ?? null) ? $row['removed_by_email'] : null,
                'created_at' => $row['created_at'],
                'removed_at' => $row['removed_at'] ?? null,
            ];
        }

        return $valid;
    }

    private function positiveInt(mixed $value): bool
    {
        return is_int($value) && $value >= 1 && $value <= 4294967295;
    }

    private function isUlid(mixed $value): bool
    {
        return is_string($value) && Str::isUlid($value);
    }

    private function optionalUlid(mixed $value): bool
    {
        return $value === null || $this->isUlid($value);
    }

    /** Só num `component`, entre 0 (exclusivo) e 100, com no máximo duas casas decimais. */
    private function validShare(mixed $share, mixed $role): bool
    {
        if ($share === null) {
            return true;
        }

        if ($role !== 'component' || ! (is_string($share) || is_int($share)) || preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', (string) $share, $parts) !== 1) {
            return false;
        }

        // Em centésimos, sem vírgula flutuante.
        $hundredths = ((int) $parts[1]) * 100 + (int) str_pad($parts[2] ?? '', 2, '0');

        return $hundredths > 0 && $hundredths <= 10000;
    }

    private function validInstant(mixed $value, bool $nullable): bool
    {
        if ($value === null) {
            return $nullable;
        }

        if (! is_string($value) || $value === '') {
            return false;
        }

        try {
            Carbon::parse($value);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
