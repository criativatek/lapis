<?php

namespace App\Services\Import\Backup;

use App\Http\Requests\StudentNotebook\StoreStudentNotebookEntryRequest;
use App\Models\StudentNotebookContext;
use App\Models\StudentNotebookEntry;
use App\Models\StudentNotebookEntryKind;
use App\Models\StudentNotebookScope;
use Illuminate\Support\Str;

/**
 * Schema v41 (docs/domain-model.md §10.21) — valida a coleção `student_notebook_entries` de um
 * backup: a lista branca é exatamente o que StudentNotebookBackupRows escreve. Ausente num
 * backup ≤40 ⇒ nenhuma linha, nunca um erro.
 *
 * O que o formulário recusa o restauro também recusa: tipo e âmbito das listas fechadas, texto
 * não vazio e até ao limite, data válida, contexto coerente com a referência que leva. Os
 * motivos nunca levam o texto nem o nome do aluno.
 */
final class ValidateStudentNotebookRows
{
    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    public function validate(array $decoded, array &$rowIssues): array
    {
        $rowsIn = $decoded['student_notebook_entries'] ?? [];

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
            $body = is_string($row['body'] ?? null) ? trim($row['body']) : null;
            $context = StudentNotebookContext::tryFrom((string) ($row['context'] ?? ''));
            $classUlid = $row['class_ulid'] ?? null;
            $accompanimentUlid = $row['accompaniment_ulid'] ?? null;

            if (! $this->isUlid($ulid)
                || ! $this->isUlid($row['student_ulid'] ?? null)
                || ! is_string($row['author_email'] ?? null)
                || StudentNotebookEntryKind::tryFrom((string) ($row['kind'] ?? '')) === null
                || StudentNotebookScope::tryFrom((string) ($row['scope'] ?? '')) === null
                || $body === null || StoreStudentNotebookEntryRequest::isBlank($body) || mb_strlen($body) > StudentNotebookEntry::BODY_MAX_LENGTH
                || ! $this->isDate($row['occurred_on'] ?? null)
                || $context === null
                || ($classUlid !== null && ! $this->isUlid($classUlid))
                || ($accompanimentUlid !== null && ! $this->isUlid($accompanimentUlid))
                || ($context === StudentNotebookContext::SchoolClass) !== ($classUlid !== null)
                || ($context === StudentNotebookContext::Accompaniment) !== ($accompanimentUlid !== null)
                || ! $this->optionalInstant($row['created_at'] ?? null)
                || ! $this->optionalInstant($row['edited_at'] ?? null)
            ) {
                $rowIssues[] = ['domain' => 'student_notebook_entries', 'ulid' => is_string($ulid) && Str::isUlid($ulid) ? $ulid : null, 'reason' => (string) __('Registo da caderneta pedagógica com campos em falta ou inválidos.')];

                continue;
            }

            if (isset($seen[$ulid])) {
                $rowIssues[] = ['domain' => 'student_notebook_entries', 'ulid' => $ulid, 'reason' => (string) __('Registo da caderneta pedagógica duplicado neste ficheiro.')];

                continue;
            }

            $seen[$ulid] = true;
            $valid[] = [
                'ulid' => $ulid,
                'student_ulid' => $row['student_ulid'],
                'author_email' => $row['author_email'],
                'kind' => (string) $row['kind'],
                'body' => $body,
                'occurred_on' => (string) $row['occurred_on'],
                'context' => $context->value,
                'class_ulid' => $classUlid,
                'accompaniment_ulid' => $accompanimentUlid,
                'scope' => (string) $row['scope'],
                'created_at' => $row['created_at'] ?? null,
                'edited_at' => $row['edited_at'] ?? null,
            ];
        }

        return $valid;
    }

    private function isDate(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            && checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4));
    }

    private function optionalInstant(mixed $value): bool
    {
        return $value === null || (is_string($value) && strtotime($value) !== false);
    }

    /** @phpstan-assert-if-true string $value */
    private function isUlid(mixed $value): bool
    {
        return is_string($value) && Str::isUlid($value);
    }
}
