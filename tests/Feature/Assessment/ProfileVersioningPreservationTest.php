<?php

namespace Tests\Feature\Assessment;

use App\Models\AssessmentProfileVersion;
use App\Models\Domain;
use App\Models\ItemDomainAllocation;
use App\Models\ProfileVersionStatus;
use App\Models\SchoolClass;
use App\Models\StudentItemScore;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\BuildResultsProgression;
use App\Services\Assessment\ProfileBuilder;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Issue #190 / product-direction §5.1 (points 2, 3 and 5): a new version never
 * moves a class, and dropping a domain from the rule never touches the marks or
 * the results a class already has. Regression guard for the E10 verification.
 */
class ProfileVersioningPreservationTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_new_active_version_without_a_domain_leaves_the_class_its_marks_and_its_results_untouched(): void
    {
        $teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        app(CurrentOrganization::class)->runFor($teacher->personalOrganization(), function () use ($teacher): void {
            $class = SchoolClass::where('label', '7.º A')->firstOrFail();
            $version1 = $class->profileVersion;
            $weightsBefore = $version1->domains()->orderBy('sequence')->get(['domain_id', 'weight_percent', 'sequence'])->toArray();
            $domainsBefore = Domain::count();
            $scoresBefore = StudentItemScore::count();
            $allocationsBefore = ItemDomainAllocation::count();
            $progressionBefore = app(BuildResultsProgression::class)->for($class);

            // The teacher drops a domain and reweighs the rest: a new draft, then an express activation.
            $profile = $version1->profile;
            app(ProfileBuilder::class)->update(
                $profile,
                ['subject_id' => $profile->subject_id, 'name' => $profile->name, 'description' => $profile->description],
                $version1->scale_id,
                [['name' => 'Oralidade', 'weight' => 50], ['name' => 'Leitura', 'weight' => 50]],
                $profile->gradeLevels->pluck('grade_level')->all(),
            );
            $this->assertSame($version1->id, $class->refresh()->assessment_profile_version_id, 'Criar a versão nova não toca na turma.');

            $version2 = app(ActivateProfileVersion::class)->activate($profile->refresh()->draftVersion(), $teacher);

            // Applying a version is an express act: activating it moves no class.
            $class->refresh();
            $this->assertSame($version1->id, $class->assessment_profile_version_id);
            $this->assertNotSame($version2->id, $class->assessment_profile_version_id);
            $this->assertSame(ProfileVersionStatus::Superseded, $version1->refresh()->status);

            // The old rule keeps every weight; no domain, mark or allocation disappeared.
            $this->assertSame($weightsBefore, $version1->domains()->orderBy('sequence')->get(['domain_id', 'weight_percent', 'sequence'])->toArray());
            $this->assertSame($domainsBefore, Domain::count());
            $this->assertSame($scoresBefore, StudentItemScore::count());
            $this->assertSame($allocationsBefore, ItemDomainAllocation::count());
            $this->assertLessThan(AssessmentProfileVersion::find($version1->id)->domains()->count(), $version2->domains()->count());

            // And the class's results read exactly as before.
            $this->assertEquals($progressionBefore, app(BuildResultsProgression::class)->for($class));
        });
    }
}
