<?php

namespace App\Services\Import\Backup;

use App\Models\DiaryTag;
use App\Models\GoalArea;
use Illuminate\Support\Str;

/**
 * Schema v37 (E13, contributo 1, decisão 4) — valida as coleções `diary_tags` (as etiquetas
 * pessoais do exportador) e `diary_tag_preferences` (as marcas dele nas do sistema). A lista
 * branca é exatamente o que DiaryTagBackupRows escreve; `id`, `organization_id` e `user_id`
 * caem mesmo que um ficheiro editado à mão os traga. Ausentes num backup ≤36 ⇒ nenhuma linha,
 * nunca um erro. Os motivos são frases fixas — nunca o texto da etiqueta.
 */
final class ValidateDiaryTagRows
{
    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return array{diary_tags: list<array<string, mixed>>, diary_tag_preferences: list<array<string, mixed>>}
     */
    public function validate(array $decoded, array &$rowIssues): array
    {
        return [
            'diary_tags' => $this->tags($decoded['diary_tags'] ?? [], $rowIssues),
            'diary_tag_preferences' => $this->preferences($decoded['diary_tag_preferences'] ?? []),
        ];
    }

    /**
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    private function tags(mixed $rowsIn, array &$rowIssues): array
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
            $area = $row['area'] ?? null;
            $sentence = $row['default_sentence'] ?? null;

            $ok = is_string($ulid) && Str::isUlid($ulid)
                && $label !== '' && mb_strlen($label) <= DiaryTag::LABEL_MAX
                && ($area === null || (is_string($area) && GoalArea::tryFrom($area) !== null))
                && ($sentence === null || (is_string($sentence) && mb_strlen($sentence) <= DiaryTag::SENTENCE_MAX))
                && is_bool($row['archived'] ?? false)
                && is_bool($row['favourite'] ?? false)
                && is_bool($row['hidden'] ?? false);

            if (! $ok) {
                $rowIssues[] = ['domain' => 'diary_tags', 'ulid' => is_string($ulid) && Str::isUlid($ulid) ? $ulid : null, 'reason' => (string) __('Etiqueta do diário com campos em falta ou inválidos.')];

                continue;
            }

            if (isset($seen[$ulid])) {
                $rowIssues[] = ['domain' => 'diary_tags', 'ulid' => $ulid, 'reason' => (string) __('Etiqueta duplicada neste ficheiro.')];

                continue;
            }

            $seen[$ulid] = true;
            $valid[] = [
                'ulid' => $ulid,
                'author_email' => is_string($row['author_email'] ?? null) ? $row['author_email'] : null,
                'label' => $label,
                'area' => $area,
                'default_sentence' => is_string($sentence) && trim($sentence) !== '' ? trim($sentence) : null,
                'archived' => ($row['archived'] ?? false) === true,
                'favourite' => ($row['favourite'] ?? false) === true,
                'hidden' => ($row['hidden'] ?? false) === true,
            ];
        }

        return $valid;
    }

    /**
     * Uma marca inválida cai sozinha, em silêncio: é uma preferência de apresentação.
     *
     * @return list<array{system_code: string, favourite: bool, hidden: bool}>
     */
    private function preferences(mixed $rowsIn): array
    {
        if (! is_array($rowsIn)) {
            return [];
        }

        $valid = [];

        foreach ($rowsIn as $row) {
            $code = is_array($row) ? ($row['system_code'] ?? null) : null;

            if (! is_string($code) || preg_match('/^[a-z_]{1,60}$/', $code) !== 1 || isset($valid[$code])
                || ! is_bool($row['favourite'] ?? false) || ! is_bool($row['hidden'] ?? false)) {
                continue;
            }

            $valid[$code] = [
                'system_code' => $code,
                'favourite' => ($row['favourite'] ?? false) === true,
                'hidden' => ($row['hidden'] ?? false) === true,
            ];
        }

        return array_values($valid);
    }
}
