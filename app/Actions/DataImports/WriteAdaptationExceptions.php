<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\AssessmentAdaptationException;
use Illuminate\Support\Carbon;

/**
 * Schema v51 — writes the exceptions to the application of an adaptation that the plan
 * classified `new`. Runs after the instruments, the enrolments and the measures (of the class
 * and of the accompaniment) they point at. `lock_version` restarts at 1.
 */
class WriteAdaptationExceptions
{
    use ResolvesWrittenReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $instrumentsByUlid
     * @param  array<string, int>  $enrollmentsByUlid
     * @param  array<string, int>  $measuresByUlid
     */
    public function write(array $rows, array $instrumentsByUlid, array $enrollmentsByUlid, array $measuresByUlid): int
    {
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $instrumentId = $this->resolveId($row['instrument_ulid'], $instrumentsByUlid);
            $enrollmentId = $this->resolveId($row['enrollment_ulid'], $enrollmentsByUlid);
            $measureId = $this->resolveId($row['measure_ulid'], $measuresByUlid);

            if ($instrumentId === null || $enrollmentId === null || $measureId === null) {
                continue;
            }

            $exception = new AssessmentAdaptationException;
            $exception->timestamps = false;
            $createdAt = $this->databaseDateTime($row['created_at'] ?? null) ?? $this->databaseDateTime(now());
            $exception->forceFill([
                'ulid' => $this->writableUlid($row),
                'instrument_id' => $instrumentId, 'enrollment_id' => $enrollmentId, 'intervention_id' => $measureId,
                'adaptation_code' => $row['adaptation_code'], 'outcome' => $row['outcome'], 'note' => $row['note'],
                'lock_version' => 1, 'created_by' => $row['created_by'], 'updated_by' => $row['updated_by'],
                'created_at' => $createdAt, 'updated_at' => $this->databaseDateTime($row['updated_at'] ?? null) ?? $createdAt,
            ])->save();
            $created++;
        }

        return $created;
    }

    /** Wall-clock in the app's time zone, as `WriteInstrumentStudentComments` hands it over. */
    private function databaseDateTime(mixed $value): ?string
    {
        return $value === null || $value === ''
            ? null
            : Carbon::parse($value)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
