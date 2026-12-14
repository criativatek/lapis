<?php

namespace App\Services\Import\Backup;

use App\Models\AdaptationExceptionOutcome;
use App\Models\AssessmentAdaptationException;
use Illuminate\Support\Str;

/**
 * Schema v51 — the shape of `assessment_adaptation_exceptions` in a backup. A malformed or
 * repeated row is set aside with a fixed sentence that NEVER repeats the note: it is writing
 * about a child. Absent in a backup ≤50 ⇒ nothing.
 */
final class ValidateAdaptationExceptionRows
{
    private const DOMAIN = 'assessment_adaptation_exceptions';

    /**
     * @param  array<string, mixed>  $decoded
     * @param  list<array{domain: string, ulid: string|null, reason: string}>  $rowIssues
     * @return list<array<string, mixed>>
     */
    public function validate(array $decoded, array &$rowIssues): array
    {
        $rows = [];
        $seen = [];

        foreach (is_array($decoded[self::DOMAIN] ?? null) ? $decoded[self::DOMAIN] : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $valid = $this->row($row);
            $ulid = is_string($row['ulid'] ?? null) && Str::isUlid($row['ulid']) ? $row['ulid'] : null;

            if ($valid === null) {
                $rowIssues[] = ['domain' => self::DOMAIN, 'ulid' => $ulid, 'reason' => (string) __('Exceção à aplicação de uma adaptação com campos em falta ou inválidos.')];

                continue;
            }

            $about = implode(':', [$valid['instrument_ulid'], $valid['enrollment_ulid'], $valid['measure_ulid'], $valid['adaptation_code']]);

            if (isset($seen[$ulid]) || isset($seen[$about])) {
                $rowIssues[] = ['domain' => self::DOMAIN, 'ulid' => $ulid, 'reason' => (string) __('Exceção à aplicação de uma adaptação duplicada neste ficheiro.')];

                continue;
            }

            $seen[$ulid] = $seen[$about] = true;
            $rows[] = $valid;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function row(array $row): ?array
    {
        foreach (['ulid', 'instrument_ulid', 'enrollment_ulid', 'measure_ulid'] as $key) {
            if (! is_string($row[$key] ?? null) || ! Str::isUlid($row[$key])) {
                return null;
            }
        }

        $code = $row['adaptation_code'] ?? null;
        $outcome = $row['outcome'] ?? null;
        $note = $row['note'] ?? null;

        if (! is_string($code) || ! AssessmentAdaptationException::isAdaptationCode($code)
            || ! is_string($outcome) || AdaptationExceptionOutcome::tryFrom($outcome) === null
            || ($note !== null && (! is_string($note) || mb_strlen($note) > AssessmentAdaptationException::NOTE_MAX_LENGTH))) {
            return null;
        }

        $optional = fn (string $key): ?string => is_string($row[$key] ?? null) && $row[$key] !== '' ? $row[$key] : null;
        $moment = fn (string $key): ?string => $optional($key) !== null && strtotime((string) $optional($key)) !== false ? $optional($key) : null;

        return [
            'ulid' => $row['ulid'], 'instrument_ulid' => $row['instrument_ulid'], 'enrollment_ulid' => $row['enrollment_ulid'], 'measure_ulid' => $row['measure_ulid'],
            'adaptation_code' => $code, 'outcome' => $outcome, 'note' => $note === null || trim($note) === '' ? null : trim($note),
            'created_at' => $moment('created_at'), 'updated_at' => $moment('updated_at'),
            'created_by_email' => $optional('created_by_email'), 'updated_by_email' => $optional('updated_by_email'),
        ];
    }
}
