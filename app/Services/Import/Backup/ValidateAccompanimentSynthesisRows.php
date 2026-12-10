<?php

namespace App\Services\Import\Backup;

use App\Models\Report;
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
 */
final class ValidateAccompanimentSynthesisRows
{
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
            $document = $row['document'] ?? null;
            $hash = $row['document_hash'] ?? null;

            if (! $this->isUlid($ulid)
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
