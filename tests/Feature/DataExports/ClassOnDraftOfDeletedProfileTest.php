<?php

namespace Tests\Feature\DataExports;

use App\Actions\DataExports\GenerateDataExport;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Models\Domain;
use App\Models\Organization;
use App\Models\ProfileVersionStatus;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Reporting\Source\ClassReportSource;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

/**
 * A class can no longer be created on a draft version, nor a profile with such a
 * class deleted; and a database that already holds a class on the draft of a
 * deleted profile still exports and restores. Everything is fictitious.
 */
class ClassOnDraftOfDeletedProfileTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $teacher;

    private Organization $organization;

    private AcademicYear $year;

    private Subject $subject;

    private AssessmentProfileVersion $activeVersion;

    private AssessmentProfileVersion $draftVersion;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Carbon::setTestNow('2026-01-15 10:00:00');
        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
        $this->in(fn () => $this->scenario());
    }

    private function in(callable $callback, ?Organization $organization = null): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization ?? $this->organization, $callback);
    }

    private function scenario(): void
    {
        $this->year = AcademicYear::factory()->recycle($this->organization)->create(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31']);
        $period = AcademicPeriod::factory()->recycle($this->organization)->for($this->year)->create(['label' => '1.º Período', 'sequence' => 1, 'starts_on' => '2025-09-01', 'ends_on' => '2025-12-31']);
        $this->subject = Subject::factory()->recycle($this->organization)->create(['name' => 'Matemática']);
        $scale = Scale::where('name', 'Escala 1 a 5')->firstOrFail();
        $domain = Domain::factory()->recycle($this->organization)->create(['subject_id' => $this->subject->id, 'name' => 'Conhecimento', 'code' => 'CON', 'sequence' => 1]);

        $make = function (string $name) use ($scale, $domain, $period): AssessmentProfileVersion {
            $profile = AssessmentProfile::factory()->recycle($this->organization)->create(['academic_year_id' => $this->year->id, 'subject_id' => $this->subject->id, 'name' => $name]);
            $version = AssessmentProfileVersion::factory()->recycle($this->organization)->create([
                'assessment_profile_id' => $profile->id, 'scale_id' => $scale->id, 'version_number' => 1, 'domain_weight_mode' => 'must_total_100',
            ]);
            $version->domains()->create(['domain_id' => $domain->id, 'weight_percent' => 100, 'sequence' => 1]);
            $version->periods()->create(['academic_period_id' => $period->id, 'contributes_to_accumulated' => true]);

            return $version;
        };

        $this->activeVersion = app(ActivateProfileVersion::class)->activate($make('Perfil ativo')->refresh(), $this->teacher);
        $this->draftVersion = $make('Perfil só rascunho');
    }

    private function class(?int $versionId, string $label): SchoolClass
    {
        return $this->in(function () use ($versionId, $label): SchoolClass {
            $class = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $this->year->id, 'subject_id' => $this->subject->id, 'label' => $label,
                'assessment_profile_version_id' => $versionId,
            ]);
            $class->teachers()->attach($this->teacher, ['role' => 'owner']);

            return $class;
        });
    }

    #[Test]
    public function a_class_cannot_be_created_on_a_draft_version_but_can_on_an_active_one(): void
    {
        $base = ['academic_year_id' => $this->year->id, 'subject_id' => $this->subject->id];

        $this->actingAs($this->teacher)->post('/classes', [...$base, 'label' => '7.º A', 'assessment_profile_version_id' => $this->draftVersion->id])
            ->assertSessionHasErrors(['assessment_profile_version_id' => 'Só um perfil ativo pode ser associado a uma turma.']);
        $this->assertSame(0, $this->in(fn () => SchoolClass::count()));

        $this->actingAs($this->teacher)->post('/classes', [...$base, 'label' => '7.º B', 'assessment_profile_version_id' => $this->activeVersion->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->activeVersion->id, $this->in(fn () => SchoolClass::where('label', '7.º B')->firstOrFail()->assessment_profile_version_id));

        // No profile at creation stays allowed.
        $this->actingAs($this->teacher)->post('/classes', [...$base, 'label' => '7.º C'])->assertSessionHasNoErrors();
    }

    #[Test]
    public function a_profile_with_a_class_on_one_of_its_versions_cannot_be_deleted(): void
    {
        $this->class($this->draftVersion->id, '7.º D');
        $profile = $this->in(fn () => $this->draftVersion->profile()->firstOrFail());

        $this->actingAs($this->teacher)->delete("/assessment-profiles/{$profile->ulid}")->assertRedirect();

        $this->assertNull($this->in(fn () => AssessmentProfile::withTrashed()->whereKey($profile->id)->firstOrFail()->deleted_at));
    }

    #[Test]
    public function a_class_on_the_draft_of_a_deleted_profile_still_exports_and_restores_without_the_profile(): void
    {
        $class = $this->class($this->draftVersion->id, '7.º E');
        $this->class($this->activeVersion->id, '7.º F');
        // The state a crafted request could leave behind, built straight in the database.
        $this->in(fn () => $this->draftVersion->profile()->firstOrFail()->delete());

        $export = $this->in(fn (): DataExport => app(GenerateDataExport::class)->generate($this->organization, $this->teacher));
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($export->disk_path)) === true);
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true, flags: JSON_THROW_ON_ERROR);
        $zip->close();

        $this->assertSame(['Perfil ativo'], collect($json['assessment_profiles'])->pluck('name')->all());
        $this->assertCount(1, $json['assessment_profile_versions']);
        $rows = collect($json['classes'])->keyBy('label');
        $this->assertNull($rows['7.º E']['assessment_profile_version_ulid']);
        $this->assertSame($this->activeVersion->ulid, $rows['7.º F']['assessment_profile_version_ulid']);

        // The report source never breaks on that class either.
        $facts = $this->in(fn (): array => (fn (): array => $this->classFacts($class->fresh()))->call(app(ClassReportSource::class)));
        $this->assertNull($facts['profile_version']);

        // Round trip into an empty account.
        $other = User::factory()->create();
        $destination = $other->personalOrganization();
        $this->subscribeOrganizationTo($destination, 'pro');
        $this->assertTrue(app(Entitlements::class)->allowsFor($destination, 'data_backup_restore'));
        $file = new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
        $this->actingAs($other)->withSession(['organization_id' => $destination->id])
            ->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();
        $import = DataImport::withoutGlobalScope('organization')->where('organization_id', $destination->id)->latest('id')->firstOrFail();
        $this->actingAs($other)->withSession(['organization_id' => $destination->id])
            ->post("/data-imports/{$import->ulid}/confirm", [])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(DataImportStatus::Imported, $import->fresh()->status);

        $this->in(function (): void {
            $this->assertSame(2, SchoolClass::count());
            $this->assertNull(SchoolClass::where('label', '7.º E')->firstOrFail()->assessment_profile_version_id);
            $restored = SchoolClass::where('label', '7.º F')->firstOrFail();
            $this->assertSame('Perfil ativo', $restored->profileVersion->profile->name);
            $this->assertSame(ProfileVersionStatus::Active, $restored->profileVersion->status);
        }, $destination);
    }
}
