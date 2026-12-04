<?php

namespace Tests\Concerns;

use App\Models\Organization;
use App\Services\Assessment\CaptureEvaluationSheet;
use App\Services\Assessment\Moments\AssessmentMomentBasis;
use App\Services\Assessment\Moments\ConvertLegacyAssessmentRecords;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;

/**
 * A restore ends by integrating the loose Pautas and interim assessments it brought into the
 * consolidated history (ConvertLegacyAssessmentRecords). The tests of the backup itself keep a
 * LOOSE Pauta in their fixture on purpose, to prove it travels and restores untouched; this
 * switches the final integration off for them, so they keep asserting exactly that. The
 * integration has its own tests (ConvertLegacyAssessmentRecordsRestoreTest).
 */
trait WithoutLegacyConversionOnRestore
{
    protected function withoutLegacyConversionOnRestore(): void
    {
        $this->app->bind(ConvertLegacyAssessmentRecords::class, fn ($app) => new class($app->make(AssessmentMomentBasis::class), $app->make(CaptureEvaluationSheet::class), $app->make(AuditLog::class), $app->make(CurrentOrganization::class)) extends ConvertLegacyAssessmentRecords
        {
            public function convertOrganization(Organization $organization, ?string $classUlid = null, bool $dryRun = false): array
            {
                return $this->emptyCounts();
            }
        });
    }
}
