<?php

namespace App\Services\Import\Backup;

use App\Models\DescriptorDimension;
use App\Models\ReportLibraryEntry;
use Illuminate\Support\Str;

/**
 * Schema v61 (P8.2, D2) — valida a coleção `descriptors` (a biblioteca pessoal de descritores do
 * exportador). A lista branca é exatamente o que DescriptorBackupRows escreve; `id`,
 * `organization_id` e `user_id` caem mesmo que um ficheiro editado à mão os traga. Ausente num
 * backup ≤60 ⇒ nenhuma linha, nunca um erro. Os motivos são frases fixas — nunca o texto.
 */
final class ValidateDescriptorRows
{
    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array{ulid: string, author_email: string|null, dimension: string, text: string, shared: bool, archived: bool}>
     */
    public function validate(array $decoded, array &$rowIssues): array
    {
        $rowsIn = $decoded['descriptors'] ?? [];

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
            $text = is_string($row['text'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $row['text']) ?? '') : '';
            $dimension = $row['dimension'] ?? null;

            $ok = is_string($ulid) && Str::isUlid($ulid)
                && is_string($dimension) && DescriptorDimension::tryFrom($dimension) !== null
                && $text !== '' && mb_strlen($text) <= ReportLibraryEntry::DESCRIPTOR_TEXT_MAX
                && is_bool($row['shared'] ?? false)
                && is_bool($row['archived'] ?? false);

            if (! $ok) {
                $rowIssues[] = ['domain' => 'descriptors', 'ulid' => is_string($ulid) && Str::isUlid($ulid) ? $ulid : null, 'reason' => (string) __('Descritor com campos em falta ou inválidos.')];

                continue;
            }

            if (isset($seen[$ulid])) {
                $rowIssues[] = ['domain' => 'descriptors', 'ulid' => $ulid, 'reason' => (string) __('Descritor duplicado neste ficheiro.')];

                continue;
            }

            $seen[$ulid] = true;
            $valid[] = [
                'ulid' => $ulid,
                'author_email' => is_string($row['author_email'] ?? null) ? $row['author_email'] : null,
                'dimension' => $dimension,
                'text' => $text,
                'shared' => ($row['shared'] ?? false) === true,
                'archived' => ($row['archived'] ?? false) === true,
            ];
        }

        return $valid;
    }
}
