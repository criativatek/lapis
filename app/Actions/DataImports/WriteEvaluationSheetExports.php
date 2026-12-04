<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\EvaluationSheetExport;
use App\Support\Import\Backup\UnresolvedRestoreReferenceException;
use Illuminate\Support\Carbon;

/**
 * Writes the `evaluation_sheet_exports` tier (the saved Pautas, schema v25, E08) a
 * validated backup's plan already classified. Only rows classified `new` are ever
 * written; the payload and its hash are copied exactly as the file carried them (the
 * validator already proved they agree) — a restore never rebuilds a Pauta.
 *
 * The Excel of an export is not part of the backup: a restored record has no file
 * (`file_path` null), like any Pauta kept without one.
 *
 * `exported_by` was fixed by the plan: the account that imports when the email is
 * theirs, otherwise null — never attributed to whoever imports.
 *
 * Runs after the interim assessments (a Pauta may point at one) and before the moments.
 */
class WriteEvaluationSheetExports
{
    use ResolvesWrittenReferences;

    /**
     * Source ulid → id of every Pauta of the file the destination now has
     * (`new` ∪ `existing`) — the map the moments resolve their content against.
     *
     * @var array<string, int>
     */
    public array $idsByUlid = [];

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $periodsByUlid
     * @param  array<string, int>  $interimByUlid
     */
    public function write(array $rows, array $classesByUlid, array $periodsByUlid, array $interimByUlid, int $organizationId): int
    {
        $this->idsByUlid = [];
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] === 'existing' && isset($row['existing_id'])) {
                $this->idsByUlid[$row['ulid']] = (int) $row['existing_id'];

                continue;
            }

            if ($row['classification'] !== 'new') {
                continue;
            }

            $sheet = new EvaluationSheetExport;
            $sheet->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organizationId,
                'class_id' => $this->resolveRequiredId($row['class_ulid'], $classesByUlid, 'class') ?? throw UnresolvedRestoreReferenceException::for('class'),
                'academic_period_id' => $this->resolveRequiredId($row['academic_period_ulid'], $periodsByUlid, 'academic_period') ?? throw UnresolvedRestoreReferenceException::for('academic_period'),
                'scope' => $row['scope'],
                'interim_assessment_id' => $this->resolveRequiredId($row['interim_assessment_ulid'], $interimByUlid, 'interim_assessment'),
                'adapter' => $row['adapter'],
                'moment_label' => $row['moment_label'],
                'effective_at' => $row['effective_at'],
                'interval_starts_on' => $row['interval_starts_on'] ?? null,
                'interval_ends_on' => $row['interval_ends_on'] ?? null,
                'payload' => $row['payload'],
                'payload_hash' => $row['payload_hash'],
                'file_disk' => 'local',
                'file_path' => null,
                'file_checksum' => null,
                'original_extension' => null,
                'exported_with_warnings' => $row['exported_with_warnings'],
                'warning_count' => $row['warning_count'],
                'exported_by' => $row['exported_by'],
                'exported_at' => $this->databaseDateTime($row['exported_at']),
            ]);
            $sheet->save();

            $this->idsByUlid[$row['ulid']] = (int) $sheet->getKey();
            $created++;
        }

        return $created;
    }

    /**
     * Handed over as a plain wall-clock time in the app's time zone — what Eloquent writes
     * for every other timestamp — so an ISO 8601 offset never reaches the database as-is.
     */
    private function databaseDateTime(string $value): string
    {
        return Carbon::parse($value)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
