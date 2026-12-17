<?php

namespace App\Services\Import\Backup;

use App\Models\ReadingAnchorCriterion;
use App\Models\ReadingAnchorSource;
use Illuminate\Support\Str;

/**
 * Schema v53 — the shape of `intervention_reading_anchors` in a backup (E17, P2): the observation
 * that grounded a measure. A malformed or repeated row is set aside with a fixed sentence that
 * NEVER repeats a value: the file's rows are results of children. Absent in a backup ≤52 ⇒ nothing.
 */
final class ValidateReadingAnchorRows
{
    private const DOMAIN = 'intervention_reading_anchors';

    /** The most students one anchor may name: a class never has more, and nothing here is unbounded. */
    private const MAX_STUDENTS = 500;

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
                $rowIssues[] = ['domain' => self::DOMAIN, 'ulid' => $ulid, 'reason' => (string) __('Âncora de leitura de uma medida com campos em falta ou inválidos.')];

                continue;
            }

            // Uma âncora por medida.
            if (isset($seen[$ulid]) || isset($seen[$valid['measure_ulid']])) {
                $rowIssues[] = ['domain' => self::DOMAIN, 'ulid' => $ulid, 'reason' => (string) __('Âncora de leitura duplicada neste ficheiro.')];

                continue;
            }

            $seen[$ulid] = $seen[$valid['measure_ulid']] = true;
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
        foreach (['ulid', 'measure_ulid'] as $key) {
            if (! is_string($row[$key] ?? null) || ! Str::isUlid($row[$key])) {
                return null;
            }
        }

        $source = ReadingAnchorSource::tryFrom((string) ($row['source_kind'] ?? ''));
        $criterion = ReadingAnchorCriterion::tryFrom((string) ($row['criterion'] ?? ''));
        $readOn = $row['read_on'] ?? null;

        if ($source === null || $criterion === null
            || ! is_string($readOn) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $readOn) !== 1 || strtotime($readOn) === false) {
            return null;
        }

        foreach (['moment_ulid', 'domain_ulid'] as $key) {
            if (($row[$key] ?? null) !== null && (! is_string($row[$key]) || ! Str::isUlid($row[$key]))) {
                return null;
            }
        }

        $momentUlid = $row['moment_ulid'] ?? null;
        $basis = $row['basis'] ?? null;
        $values = $row['student_values'] ?? null;

        // A moment points at its frozen content and never copies values; a live reading has no moment.
        if (($source === ReadingAnchorSource::Moment) !== ($momentUlid !== null)
            || ($source === ReadingAnchorSource::Moment && $values !== null)
            || ($basis !== null && ! is_array($basis))) {
            return null;
        }

        if ($values !== null && ($values = $this->values($values)) === null) {
            return null;
        }

        $optional = fn (string $key): ?string => is_string($row[$key] ?? null) && $row[$key] !== '' ? $row[$key] : null;
        $moment = fn (string $key): ?string => $optional($key) !== null && strtotime((string) $optional($key)) !== false ? $optional($key) : null;

        return [
            'ulid' => $row['ulid'], 'measure_ulid' => $row['measure_ulid'], 'source_kind' => $source->value,
            'moment_ulid' => $momentUlid, 'domain_ulid' => $row['domain_ulid'] ?? null,
            'criterion' => $criterion->value, 'read_on' => $readOn,
            'basis' => $basis, 'student_values' => $values,
            'created_at' => $moment('created_at'), 'created_by_email' => $optional('created_by_email'),
        ];
    }

    /**
     * @return list<array{enrollment_ulid: string, value: string|null, band_code: string|null, band_label: string|null}>|null
     */
    private function values(mixed $values): ?array
    {
        if (! is_array($values) || count($values) > self::MAX_STUDENTS) {
            return null;
        }

        $clean = [];

        foreach ($values as $entry) {
            if (! is_array($entry) || ! is_string($entry['enrollment_ulid'] ?? null) || ! Str::isUlid($entry['enrollment_ulid'])) {
                return null;
            }

            $value = $entry['value'] ?? null;

            if ($value !== null && (! (is_string($value) || is_int($value) || is_float($value)) || ! is_numeric($value))) {
                return null;
            }

            foreach (['band_code', 'band_label'] as $key) {
                if (($entry[$key] ?? null) !== null && (! is_string($entry[$key]) || mb_strlen($entry[$key]) > 120)) {
                    return null;
                }
            }

            $clean[] = [
                'enrollment_ulid' => $entry['enrollment_ulid'],
                'value' => $value === null ? null : (string) $value,
                'band_code' => $entry['band_code'] ?? null,
                'band_label' => $entry['band_label'] ?? null,
            ];
        }

        return $clean;
    }
}
