<?php

namespace Tests\Concerns;

use App\Models\AssessmentMoment;
use App\Models\AssessmentMomentOrigin;
use App\Models\ClassificationScope;
use App\Models\EvaluationSheetExport;
use App\Models\Organization;
use App\Models\SheetMomentKind;
use App\Models\User;
use App\Services\Assessment\Moments\ConsolidateAssessmentMoment;
use App\Services\Assessment\Moments\RectifyAssessmentMoment;
use App\Support\Hashing\CanonicalPayload;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A teacher's class with a CHAIN OF TWO consolidation moments (the first rectified) and a loose
 * saved Pauta whose payload carries decimals, and the round trip over it — shared by the SQLite
 * test (the suite) and the MySQL one (the only place the JSON column reorders keys and
 * re-reads numbers, where the hashes are really put to the test).
 *
 * Built on `chainWorld()` of BuildsRectificationChainBackups, through the same services the
 * application uses: the moment is consolidated, a published decision changes, and the moment is
 * rectified.
 */
trait BuildsAssessmentMomentBackups
{
    use BuildsRectificationChainBackups;

    protected function momentWorld(User $teacher): void
    {
        ['class' => $class, 'period' => $period, 'enrollments' => $enrollments] = $this->chainWorld($teacher);

        $this->inTenant($teacher->personalOrganization(), function () use ($teacher, $class, $period, $enrollments): void {
            // The factory leaves the profile's rounding mode empty; the sheet needs one.
            DB::table('assessment_profile_versions')->where('id', $class->assessment_profile_version_id)
                ->update(['rounding_mode' => 'half_up', 'absence_mode' => 'exclude_all']);

            [, $moment] = app(ConsolidateAssessmentMoment::class)->captureAndConsolidate(
                $class, $period, ClassificationScope::Period, '1.º Período — final', Carbon::parse('2025-12-15'),
                $teacher, SheetMomentKind::Final, AssessmentMomentOrigin::EvaluationSheet,
            );

            // A published decision changes afterwards: the moment is rectified, with a reason.
            DB::table('classifications')->where('enrollment_id', $enrollments['Carla']->id)->update(['final_value' => 3]);
            app(RectifyAssessmentMoment::class)->rectify($moment, $teacher, 'Corrigi a nota da Carla.');

            // A loose Pauta (kept before the moments existed) whose payload has decimals: after a
            // round trip through a JSON column its hash has to hold.
            $payload = [
                'version' => 3, 'scope' => 'period', 'class' => ['label' => '7.º A'],
                'moment' => ['label' => 'Pauta antiga', 'effective_at' => '2025-12-01'],
                'students' => [['name' => 'Ana', 'overall' => ['value' => 12.5, 'raw' => 17.0, 'tenth' => 0.1, 'long' => 1.23456789012345, 'third' => 3.333]]],
                'warnings' => [],
            ];
            EvaluationSheetExport::create([
                'class_id' => $class->id, 'academic_period_id' => $period->id, 'scope' => 'period', 'adapter' => 'snapshot',
                'moment_label' => 'Pauta antiga', 'effective_at' => '2025-12-01', 'payload' => $payload,
                'payload_hash' => CanonicalPayload::hash($payload), 'warning_count' => 0, 'exported_with_warnings' => false,
                'file_disk' => 'local', 'exported_by' => $teacher->id, 'exported_at' => Carbon::parse('2025-12-01 09:00:00'),
            ]);
        });
    }

    /**
     * What an organization holds of moments and Pautas, as a person reads it — never an id.
     *
     * @return array{moments: list<array<string, mixed>>, sheets: list<string>, intact: bool, authors: list<int|null>}
     */
    protected function momentsOf(Organization $organization): array
    {
        return $this->inTenant($organization, function (): array {
            $moments = AssessmentMoment::query()->orderBy('version')->get();
            $sheets = EvaluationSheetExport::query()->get();

            return [
                'moments' => $moments->map(fn (AssessmentMoment $moment): array => [
                    'version' => $moment->version, 'status' => $moment->status->value, 'kind' => $moment->kind->value,
                    'label' => $moment->label, 'reason' => $moment->rectification_reason, 'annulment_reason' => $moment->annulment_reason, 'basis_hash' => $moment->basis_hash,
                    'synthesis_hash' => $moment->synthesis_hash, 'synthesis_intact' => $moment->synthesis === null ? null : $moment->synthesisIsIntact(),
                    'reference_date' => $moment->reference_date->toDateString(),
                    'rectifies_version' => $moment->rectifies_id === null ? null : $moments->firstWhere('id', $moment->rectifies_id)?->version,
                ])->all(),
                'sheets' => $sheets->pluck('payload_hash')->sort()->values()->all(),
                'intact' => $sheets->every(fn (EvaluationSheetExport $sheet): bool => $sheet->isIntact()),
                'authors' => $moments->pluck('confirmed_by')->merge($sheets->pluck('exported_by'))->unique()->values()->all(),
            ];
        });
    }
}
