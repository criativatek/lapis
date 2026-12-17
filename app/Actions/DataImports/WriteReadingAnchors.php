<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\AssessmentMoment;
use App\Models\Enrollment;
use App\Models\InterventionReadingAnchor;
use Illuminate\Support\Carbon;

/**
 * Schema v53 — writes the reading anchors of measures (E17, P2) that the plan classified `new`.
 * Runs after the measures and the consolidated moments they point at. INSERT-ONLY: an anchor is
 * immutable and never touched here once it exists.
 *
 * The students' values are remapped to the enrolment ulids the destination ended up with (a restore
 * into another account may mint new ones); a student that was not restored is left out, never
 * replaced by another.
 */
class WriteReadingAnchors
{
    use ResolvesWrittenReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $measuresByUlid
     * @param  array<string, int>  $momentsByUlid  new ∪ existing, as `WriteAssessmentMoments` leaves them
     * @param  array<string, int>  $domainsByUlid
     * @param  array<string, int>  $enrollmentsByUlid
     */
    public function write(array $rows, int $organizationId, array $measuresByUlid, array $momentsByUlid, array $domainsByUlid, array $enrollmentsByUlid): int
    {
        $created = 0;
        $ulidOfId = null;

        foreach ($rows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $measureId = $this->resolveId($row['measure_ulid'], $measuresByUlid);
            $momentId = $row['moment_ulid'] === null
                ? null
                : ($this->resolveId($row['moment_ulid'], $momentsByUlid)
                    ?? AssessmentMoment::query()->where('organization_id', $organizationId)->where('ulid', $row['moment_ulid'])->value('id'));
            $domainId = $this->resolveId($row['domain_ulid'], $domainsByUlid);

            if ($measureId === null || ($row['moment_ulid'] !== null && $momentId === null) || ($row['domain_ulid'] !== null && $domainId === null)) {
                continue;
            }

            $values = null;
            if ($row['student_values'] !== null) {
                $ulidOfId ??= Enrollment::query()->whereIn('id', array_values($enrollmentsByUlid))->pluck('ulid', 'id')->all();
                $values = [];

                foreach ($row['student_values'] as $entry) {
                    $enrollmentId = $enrollmentsByUlid[$entry['enrollment_ulid']] ?? null;
                    $ulid = $enrollmentId === null ? null : ($ulidOfId[$enrollmentId] ?? null);

                    if ($ulid !== null) {
                        $values[] = [...$entry, 'enrollment_ulid' => $ulid];
                    }
                }
            }

            $anchor = new InterventionReadingAnchor;
            $anchor->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organizationId,
                'intervention_id' => $measureId,
                'source_kind' => $row['source_kind'],
                'assessment_moment_id' => $momentId === null ? null : (int) $momentId,
                'domain_id' => $domainId,
                'criterion' => $row['criterion'],
                'read_on' => $row['read_on'],
                'basis' => $row['basis'],
                'student_values' => $values,
                'created_by' => $row['created_by'],
                'created_at' => $this->databaseDateTime($row['created_at'] ?? null) ?? $this->databaseDateTime(now()),
            ])->save();
            $created++;
        }

        return $created;
    }

    private function databaseDateTime(mixed $value): ?string
    {
        return $value === null || $value === ''
            ? null
            : Carbon::parse($value)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s');
    }
}
