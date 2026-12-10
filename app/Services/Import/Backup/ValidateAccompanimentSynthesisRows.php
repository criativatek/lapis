<?php

namespace App\Services\Import\Backup;

use App\Domain\Reporting\SectionKey;
use App\Models\Report;
use App\Models\ReportStatus;
use App\Services\Accompaniment\SynthesisIntervals;
use DateTimeImmutable;
use Illuminate\Support\Str;

/**
 * Schema v38 (E13, contributo 1, decisão 1) — valida a coleção `accompaniment_syntheses`
 * de um backup: a lista branca é exatamente o que AccompanimentSynthesisBackupRows
 * escreve. Ausente num backup ≤37 ⇒ nenhuma linha, nunca um erro.
 *
 * UM DOCUMENTO CONGELADO NÃO SE ACEITA ALTERADO: o hash tem de ser o do documento (a
 * mesma forma canónica de Report::hashFor). Um ficheiro editado à mão, que mudou uma
 * palavra de uma síntese finalizada, perde a linha com uma frase fixa — nunca se restaura
 * como se fosse o que foi assinado. Os motivos nunca levam o texto nem o nome do aluno.
 *
 * Schema v40 — `status`: ausente ou `finalized` é a linha de sempre; `draft` é um rascunho
 * do exportador, com as `sections` tal como estavam (chaves `synthesis_*` conhecidas, sem
 * repetição, textos dentro dos limites do editor) e sem documento nem hash. Um rascunho
 * nunca se aceita com um documento congelado: restaura-se sempre como rascunho.
 */
final class ValidateAccompanimentSynthesisRows
{
    /**
     * Um teto largo para o texto de uma secção: o editor aceita 20 000 caracteres, mas o
     * texto composto (que também é o `body` de uma secção por editar) não tem esse limite.
     */
    private const SECTION_TEXT_MAX = 200000;

    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    public function validate(array $decoded, array &$rowIssues): array
    {
        $rowsIn = $decoded['accompaniment_syntheses'] ?? [];

        if (! is_array($rowsIn)) {
            return [];
        }

        $seen = [];
        $valid = [];

        foreach ($rowsIn as $row) {
            if (! is_array($row)) {
                continue;
            }

            $ulid = $row['ulid'] ?? null;

            if (($row['status'] ?? ReportStatus::Finalized->value) === ReportStatus::Draft->value) {
                $draft = $this->draft($row);
                $draftUlid = $this->isUlid($ulid) ? $ulid : null;

                if ($draft === null || $draftUlid === null) {
                    $rowIssues[] = ['domain' => 'accompaniment_syntheses', 'ulid' => $draftUlid, 'reason' => (string) __('Rascunho de síntese com campos em falta ou inválidos.')];

                    continue;
                }

                if (isset($seen[$draftUlid])) {
                    $rowIssues[] = ['domain' => 'accompaniment_syntheses', 'ulid' => $draftUlid, 'reason' => (string) __('Síntese duplicada neste ficheiro.')];

                    continue;
                }

                $seen[$draftUlid] = true;
                $valid[] = $draft;

                continue;
            }

            $document = $row['document'] ?? null;
            $hash = $row['document_hash'] ?? null;

            if (($row['status'] ?? ReportStatus::Finalized->value) !== ReportStatus::Finalized->value
                || ! $this->isUlid($ulid)
                || ! $this->isUlid($row['accompaniment_ulid'] ?? null)
                || ! is_string($row['author_email'] ?? null)
                || ! $this->text($row['title'] ?? null, 200)
                || ! $this->text($row['scope_label'] ?? null, 200)
                || $this->date($row['starts_on'] ?? null) === null
                || $this->date($row['ends_on'] ?? null) === null
                || $this->date($row['starts_on']) > $this->date($row['ends_on'])
                || ! is_string($row['finalized_at'] ?? null) || strtotime($row['finalized_at']) === false
                || ! is_array($document) || ! is_array($document['sections'] ?? null)
                || ! is_string($hash) || preg_match('/^[0-9a-f]{64}$/', $hash) !== 1
            ) {
                $rowIssues[] = ['domain' => 'accompaniment_syntheses', 'ulid' => is_string($ulid) ? $ulid : null, 'reason' => (string) __('Campos obrigatórios em falta ou inválidos.')];

                continue;
            }

            if (! hash_equals(Report::hashFor($document), $hash)) {
                $rowIssues[] = ['domain' => 'accompaniment_syntheses', 'ulid' => $ulid, 'reason' => (string) __('O documento desta síntese não corresponde ao que foi finalizado: não se restaura.')];

                continue;
            }

            if (isset($seen[$ulid])) {
                $rowIssues[] = ['domain' => 'accompaniment_syntheses', 'ulid' => $ulid, 'reason' => (string) __('Síntese duplicada neste ficheiro.')];

                continue;
            }

            $seen[$ulid] = true;
            $valid[] = [
                'ulid' => $ulid,
                'status' => ReportStatus::Finalized->value,
                'accompaniment_ulid' => $row['accompaniment_ulid'],
                'author_email' => $row['author_email'],
                'title' => trim((string) $row['title']),
                'scope_label' => trim((string) $row['scope_label']),
                'starts_on' => $row['starts_on'],
                'ends_on' => $row['ends_on'],
                'created_at' => is_string($row['created_at'] ?? null) && strtotime($row['created_at']) !== false ? $row['created_at'] : null,
                'finalized_at' => $row['finalized_at'],
                'document_version' => is_int($row['document_version'] ?? null) ? $row['document_version'] : Report::CURRENT_DOCUMENT_VERSION,
                'document' => $document,
                'document_hash' => $hash,
                'based_on_ulid' => $this->isUlid($row['based_on_ulid'] ?? null) ? $row['based_on_ulid'] : null,
            ];
        }

        return $valid;
    }

    /**
     * Um rascunho do exportador (schema v40), ou null se alguma coisa não serve.
     *
     * @param  array<array-key, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function draft(array $row): ?array
    {
        $ulid = $row['ulid'] ?? null;
        $sections = $row['sections'] ?? null;
        $preset = $row['preset'] ?? null;

        if (! $this->isUlid($ulid)
            || ! $this->isUlid($row['accompaniment_ulid'] ?? null)
            || ! is_string($row['author_email'] ?? null)
            || ! $this->text($row['title'] ?? null, 200)
            || ! $this->text($row['scope_label'] ?? null, 200)
            || $this->date($row['starts_on'] ?? null) === null
            || $this->date($row['ends_on'] ?? null) === null
            || $this->date($row['starts_on']) > $this->date($row['ends_on'])
            || ($preset !== null && ! in_array($preset, SynthesisIntervals::PRESETS, true))
            || array_key_exists('document', $row) || array_key_exists('document_hash', $row)
            || ! is_array($sections) || $sections === [] || count($sections) > count(SectionKey::cases())
        ) {
            return null;
        }

        $keys = [];
        $clean = [];

        foreach ($sections as $section) {
            $key = is_array($section) ? ($section['key'] ?? null) : null;

            if (! is_array($section)
                || ! is_string($key) || ! str_starts_with($key, 'synthesis_') || SectionKey::tryFrom($key) === null || isset($keys[$key])
                || ! $this->text($section['heading'] ?? null, 200)
                || ! is_int($section['position'] ?? null) || $section['position'] < 0 || $section['position'] > 65535
                || ! is_bool($section['included'] ?? null)
                || ! is_bool($section['edited'] ?? null)
                || ! $this->optionalText($section['body'] ?? null)
                || ! $this->optionalText($section['generated_body'] ?? null)
                || (($section['data'] ?? null) !== null && ! is_array($section['data']))
                || ! $this->sources($section['sources'] ?? null)
            ) {
                return null;
            }

            $keys[$key] = true;
            $clean[] = [
                'key' => $key,
                'heading' => trim((string) $section['heading']),
                'position' => $section['position'],
                'included' => $section['included'],
                'body' => $section['body'] ?? null,
                'generated_body' => $section['generated_body'] ?? null,
                'edited' => $section['edited'],
                'sources' => $section['sources'] ?? null,
                'data' => ($section['data'] ?? null) === [] ? null : ($section['data'] ?? null),
            ];
        }

        return [
            'ulid' => $ulid,
            'status' => ReportStatus::Draft->value,
            'accompaniment_ulid' => $row['accompaniment_ulid'],
            'author_email' => $row['author_email'],
            'title' => trim((string) $row['title']),
            'scope_label' => trim((string) $row['scope_label']),
            'starts_on' => $row['starts_on'],
            'ends_on' => $row['ends_on'],
            'created_at' => is_string($row['created_at'] ?? null) && strtotime($row['created_at']) !== false ? $row['created_at'] : null,
            'preset' => $preset,
            'based_on_ulid' => $this->isUlid($row['based_on_ulid'] ?? null) ? $row['based_on_ulid'] : null,
            'sections' => $clean,
        ];
    }

    /** O texto de uma secção: nulo, ou até ao teto. */
    private function optionalText(mixed $value): bool
    {
        return $value === null || (is_string($value) && mb_strlen($value) <= self::SECTION_TEXT_MAX);
    }

    /** As fontes de uma secção: nulo, ou uma lista curta de códigos. */
    private function sources(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (! is_array($value) || ! array_is_list($value) || count($value) > 20) {
            return false;
        }

        foreach ($value as $source) {
            if (! is_string($source) || mb_strlen($source) > 64) {
                return false;
            }
        }

        return true;
    }

    private function text(mixed $value, int $max): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= $max;
    }

    private function date(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed !== false && $parsed->format('Y-m-d') === $value ? $value : null;
    }

    /** @phpstan-assert-if-true string $value */
    private function isUlid(mixed $value): bool
    {
        return is_string($value) && Str::isUlid($value);
    }
}
