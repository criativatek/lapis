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
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\ProfileVersionStatus;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Import\Backup\BuildImportPlan;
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
 * Issue #190 (E10): the backup of the organization's responsible carries every
 * live assessment profile, used or not, with all its versions; anyone else keeps
 * the profiles in use by what is theirs. A restore carries them as facts and
 * never applies a version to a class. Everything is fictitious.
 */
class UnusedProfilesBackupTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $teacher;

    private Organization $organization;

    private SchoolClass $class;

    private AssessmentProfile $usedProfile;

    private AssessmentProfileVersion $usedVersion;

    private AssessmentProfile $activeUnused;

    private AssessmentProfileVersion $activeUnusedV1;

    private AssessmentProfileVersion $activeUnusedV2Draft;

    private AssessmentProfile $draftUnused;

    private AssessmentProfile $deletedUnused;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        // Fixed clock BEFORE any data is created: nothing here depends on «today».
        Carbon::setTestNow('2026-01-15 10:00:00');
        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
        $this->inTenant(fn () => $this->scenario($this->organization, $this->teacher));
    }

    private function inTenant(callable $callback, ?Organization $organization = null): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization ?? $this->organization, $callback);
    }

    /**
     * One profile in use by a class, plus three that no class ever touched: an
     * active one with a draft of its next version, a draft-only one in a year no
     * class belongs to, and one the owner deleted.
     */
    private function scenario(Organization $organization, User $teacher): void
    {
        $year = AcademicYear::factory()->recycle($organization)->create(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31']);
        $period = AcademicPeriod::factory()->recycle($organization)->for($year)->create(['label' => '1.º Período', 'sequence' => 1, 'starts_on' => '2025-09-01', 'ends_on' => '2025-12-31']);
        $otherYear = AcademicYear::factory()->recycle($organization)->create(['label' => '2024/2025', 'starts_on' => '2024-09-01', 'ends_on' => '2025-08-31']);
        $otherPeriod = AcademicPeriod::factory()->recycle($organization)->for($otherYear)->create(['label' => '1.º Período', 'sequence' => 1, 'starts_on' => '2024-09-01', 'ends_on' => '2024-12-31']);
        $subject = Subject::factory()->recycle($organization)->create(['name' => 'Matemática']);
        $scale = Scale::where('name', 'Escala 1 a 5')->with('levels')->firstOrFail();
        $domains = collect([
            Domain::factory()->recycle($organization)->create(['subject_id' => $subject->id, 'name' => 'Conhecimento', 'code' => 'CON', 'sequence' => 1]),
            Domain::factory()->recycle($organization)->create(['subject_id' => $subject->id, 'name' => 'Raciocínio', 'code' => 'RAC', 'sequence' => 2]),
        ]);

        $make = function (string $name, AcademicYear $profileYear, AcademicPeriod $profilePeriod, int $number = 1, ?AssessmentProfile $profile = null) use ($organization, $subject, $scale, $domains): array {
            $profile ??= AssessmentProfile::factory()->recycle($organization)->create(['academic_year_id' => $profileYear->id, 'subject_id' => $subject->id, 'name' => $name]);
            $version = AssessmentProfileVersion::factory()->recycle($organization)->create([
                'assessment_profile_id' => $profile->id, 'scale_id' => $scale->id, 'version_number' => $number, 'domain_weight_mode' => 'must_total_100',
            ]);
            foreach ($domains as $index => $domain) {
                $version->domains()->create(['domain_id' => $domain->id, 'weight_percent' => 50, 'sequence' => $index + 1]);
            }
            $version->periods()->create(['academic_period_id' => $profilePeriod->id, 'contributes_to_accumulated' => true]);

            return [$profile, $version];
        };

        [$this->usedProfile, $version] = $make('Perfil em uso', $year, $period);
        $this->usedVersion = app(ActivateProfileVersion::class)->activate($version->refresh(), $teacher);
        $this->class = SchoolClass::factory()->recycle($organization)->create([
            'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '7.º A Perfis',
            'assessment_profile_version_id' => $this->usedVersion->id,
        ]);
        $this->class->teachers()->attach($teacher, ['role' => 'owner']);

        [$this->activeUnused, $v1] = $make('Perfil ativo sem turma', $year, $period);
        $this->activeUnusedV1 = app(ActivateProfileVersion::class)->activate($v1->refresh(), $teacher);
        [, $this->activeUnusedV2Draft] = $make('Perfil ativo sem turma', $year, $period, 2, $this->activeUnused);

        [$this->draftUnused] = $make('Perfil rascunho de outro ano', $otherYear, $otherPeriod);

        [$this->deletedUnused] = $make('Perfil deitado fora', $year, $period);
        $this->deletedUnused->delete();
    }

    /**
     * @return array<string, mixed>
     */
    private function exportJson(User $user, ?Organization $organization = null): array
    {
        $organization ??= $this->organization;
        $export = $this->inTenant(fn (): DataExport => app(GenerateDataExport::class)->generate($organization, $user), $organization);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($export->disk_path)) === true);
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true, flags: JSON_THROW_ON_ERROR);
        $zip->close();

        return $json;
    }

    private function exportZip(User $user): UploadedFile
    {
        $export = $this->inTenant(fn (): DataExport => app(GenerateDataExport::class)->generate($this->organization, $user));

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /**
     * @param  array<string, mixed>  $json
     * @return list<string>
     */
    private function profileUlids(array $json): array
    {
        return collect($json['assessment_profiles'])->pluck('ulid')->sort()->values()->all();
    }

    private function uploadInto(Organization $organization, User $actor, UploadedFile $file): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])
            ->post('/data-imports', ['file' => new UploadedFile($file->getPathname(), 'backup.zip', 'application/zip', null, true)])
            ->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)->where('requested_by', $actor->id)->latest('id')->firstOrFail();
    }

    private function confirm(DataImport $import, User $actor, Organization $organization, array $payload = []): DataImport
    {
        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])
            ->post("/data-imports/{$import->ulid}/confirm", $payload)->assertRedirect()->assertSessionHasNoErrors();

        return $import->fresh();
    }

    /**
     * @return array{rows: array<string, array<int, array<string, mixed>>>, fingerprint: string}
     */
    private function planFor(DataImport $import, User $actor, Organization $organization): array
    {
        return $this->inTenant(fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $organization, $actor, []), $organization);
    }

    /**
     * @return array{Organization, User, User}
     */
    private function institutionWithMember(): array
    {
        $owner = User::factory()->withoutOrganization()->create();
        $organization = Organization::factory()->institutional()->create(['owner_id' => $owner->id]);
        $organization->members()->attach($owner, ['joined_at' => now()]);
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->id,
            'plan_id' => Plan::where('key', 'institutional')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::now(),
        ]);
        $member = User::factory()->create();
        $organization->members()->attach($member, ['joined_at' => now()]);

        return [$organization, $owner, $member];
    }

    #[Test]
    public function the_responsible_exports_every_live_profile_with_all_its_versions_and_dependencies(): void
    {
        $json = $this->exportJson($this->teacher);

        $this->assertSame(
            collect([$this->usedProfile, $this->activeUnused, $this->draftUnused])->pluck('ulid')->sort()->values()->all(),
            $this->profileUlids($json),
            'Os perfis em uso e os nunca atribuídos viajam; o eliminado não.',
        );

        $versions = collect($json['assessment_profile_versions'])->keyBy('ulid');
        $this->assertCount(4, $versions);
        $this->assertSame('active', $versions[$this->activeUnusedV1->ulid]['status']);
        $this->assertTrue($versions[$this->activeUnusedV1->ulid]['is_current']);
        $this->assertSame('draft', $versions[$this->activeUnusedV2Draft->ulid]['status']);
        $this->assertFalse($versions[$this->activeUnusedV2Draft->ulid]['is_current']);
        $draftOnly = $this->inTenant(fn () => $this->draftUnused->versions()->firstOrFail());
        $this->assertSame('draft', $versions[$draftOnly->ulid]['status']);

        // Weights, periods, domains, scale, year and subject travel with them.
        $this->assertCount(8, $json['profile_version_domains']);
        $this->assertCount(4, $json['profile_version_periods']);
        $periodUlids = collect($json['academic_periods'])->pluck('ulid');
        foreach ($json['profile_version_periods'] as $row) {
            $this->assertContains($row['academic_period_ulid'], $periodUlids->all());
        }
        $this->assertContains('2024/2025', collect($json['academic_years'])->pluck('label')->all());
        $this->assertCount(2, $json['domains']);
        $this->assertNotEmpty($json['scales']);
    }

    #[Test]
    public function a_member_who_is_not_the_responsible_keeps_only_the_profiles_in_use_by_what_is_theirs(): void
    {
        [$organization, $owner, $member] = $this->institutionWithMember();
        $this->inTenant(function () use ($organization, $member): void {
            $this->scenario($organization, $member);
        }, $organization);
        $usedUlid = $this->inTenant(fn () => AssessmentProfile::where('name', 'Perfil em uso')->firstOrFail()->ulid, $organization);
        $unusedUlid = $this->inTenant(fn () => AssessmentProfile::where('name', 'Perfil ativo sem turma')->firstOrFail()->ulid, $organization);

        $memberJson = $this->exportJson($member, $organization);
        $this->assertSame([$usedUlid], $this->profileUlids($memberJson));
        $this->assertCount(1, $memberJson['assessment_profile_versions']);

        $ownerJson = $this->exportJson($owner, $organization);
        $this->assertContains($unusedUlid, $this->profileUlids($ownerJson));
        $this->assertCount(3, $this->profileUlids($ownerJson));
    }

    #[Test]
    public function another_organizations_profiles_never_enter_the_export(): void
    {
        $stranger = User::factory()->create();
        $strangerOrganization = $stranger->personalOrganization();
        $this->inTenant(fn () => $this->scenario($strangerOrganization, $stranger), $strangerOrganization);
        $foreign = $this->inTenant(fn () => AssessmentProfile::withTrashed()->pluck('ulid')->all(), $strangerOrganization);

        $json = $this->exportJson($this->teacher);

        $this->assertSame([], array_intersect($foreign, $this->profileUlids($json)));
        $this->assertCount(3, $json['assessment_profiles']);
    }

    #[Test]
    public function the_round_trip_into_an_empty_account_restores_the_unused_profiles_once_and_changes_no_class(): void
    {
        $file = $this->exportZip($this->teacher);

        $other = User::factory()->create();
        $destination = $other->personalOrganization();
        $import = $this->uploadInto($destination, $other, $file);
        $done = $this->confirm($import, $other, $destination);
        $this->assertSame(DataImportStatus::Imported, $done->status);

        $snapshot = function () use ($destination): array {
            return $this->inTenant(fn (): array => [
                'profiles' => AssessmentProfile::withTrashed()->count(),
                'versions' => AssessmentProfileVersion::count(),
                'classes' => SchoolClass::pluck('assessment_profile_version_id', 'ulid')->all(),
            ], $destination);
        };
        $first = $snapshot();
        $this->assertSame(3, $first['profiles']);
        $this->assertSame(4, $first['versions']);

        $this->inTenant(function (): void {
            // Another organization's ulids are never reused: the profile is found by what it is.
            $unused = AssessmentProfile::where('name', 'Perfil ativo sem turma')->firstOrFail();
            $versions = $unused->versions()->get();
            $this->assertSame([1, 2], $versions->pluck('version_number')->all());
            $this->assertSame([ProfileVersionStatus::Active, ProfileVersionStatus::Draft], $versions->pluck('status')->all());
            $this->assertSame(1, $unused->currentVersion?->version_number);
            $this->assertSame(2, $versions[0]->domains()->count());
            $this->assertSame(1, $versions[0]->periods()->count());

            $draft = AssessmentProfile::where('name', 'Perfil rascunho de outro ano')->firstOrFail();
            $this->assertSame([ProfileVersionStatus::Draft], $draft->versions()->get()->pluck('status')->all());
            $this->assertNull($draft->current_version_id);
            $this->assertSame('2024/2025', $draft->academicYear->label);
            $this->assertSame(1, $draft->versions()->firstOrFail()->periods()->count());

            // No class points at any version of the unused profiles: a restore applies nothing.
            $used = AssessmentProfileVersion::whereIn('assessment_profile_id', [$unused->id, $draft->id])->pluck('id');
            $this->assertSame(0, SchoolClass::whereIn('assessment_profile_version_id', $used)->count());
            $class = SchoolClass::where('label', '7.º A Perfis')->firstOrFail();
            $this->assertSame('Perfil em uso', $class->profileVersion->profile->name);
        }, $destination);

        // Restoring the same file again duplicates nothing.
        $again = $this->uploadInto($destination, $other, $file);
        $this->confirm($again, $other, $destination);
        $this->assertSame($first, $snapshot());
    }

    #[Test]
    public function restoring_never_moves_an_existing_class_to_another_version(): void
    {
        $file = $this->exportZip($this->teacher);

        // After the export the teacher applies a newer version of the profile in use.
        $newer = $this->inTenant(function (): AssessmentProfileVersion {
            $version = AssessmentProfileVersion::factory()->recycle($this->organization)->create([
                'assessment_profile_id' => $this->usedProfile->id, 'scale_id' => $this->usedVersion->scale_id, 'version_number' => 2,
            ]);
            foreach ($this->usedVersion->domains as $row) {
                $version->domains()->create(['domain_id' => $row->domain_id, 'weight_percent' => $row->weight_percent, 'sequence' => $row->sequence]);
            }
            $version->periods()->create(['academic_period_id' => $this->usedVersion->periods()->firstOrFail()->academic_period_id, 'contributes_to_accumulated' => true]);
            $version = app(ActivateProfileVersion::class)->activate($version->refresh(), $this->teacher);
            $this->class->forceFill(['assessment_profile_version_id' => $version->id])->save();

            return $version;
        });
        $import = $this->uploadInto($this->organization, $this->teacher, $file);
        $this->confirm($import, $this->teacher, $this->organization);

        $this->inTenant(function () use ($newer): void {
            $this->assertSame($newer->id, $this->class->fresh()->assessment_profile_version_id);
            $this->assertSame($newer->id, $this->usedProfile->fresh()->current_version_id);
            $this->assertSame($this->activeUnusedV1->id, $this->activeUnused->fresh()->current_version_id);
            $this->assertSame(0, SchoolClass::whereIn('assessment_profile_version_id', AssessmentProfileVersion::whereIn('assessment_profile_id', [$this->activeUnused->id])->pluck('id'))->count());
            $this->assertSame(3, AssessmentProfile::count(), 'Nada se duplica na mesma conta.');
        });
    }

    #[Test]
    public function an_unused_profile_deleted_after_the_export_appears_as_deleted_and_is_recovered_only_by_express_choice(): void
    {
        $file = $this->exportZip($this->teacher);
        $this->inTenant(fn () => $this->activeUnused->fresh()->delete());

        $import = $this->uploadInto($this->organization, $this->teacher, $file);
        $plan = $this->planFor($import, $this->teacher, $this->organization);
        $row = collect($plan['rows']['assessment_profiles'])->firstWhere('ulid', $this->activeUnused->ulid);
        $this->assertSame('deleted', $row['classification']);
        $this->assertTrue($row['recoverable']);

        // Without a choice it stays deleted.
        $this->confirm($import, $this->teacher, $this->organization);
        $this->assertTrue($this->inTenant(fn () => AssessmentProfile::withTrashed()->where('ulid', $this->activeUnused->ulid)->firstOrFail()->trashed()));

        $again = $this->uploadInto($this->organization, $this->teacher, $file);
        $plan = $this->planFor($again, $this->teacher, $this->organization);
        $this->confirm($again, $this->teacher, $this->organization, ['plan_fingerprint' => $plan['fingerprint'], 'recover' => ['assessment_profiles' => [$this->activeUnused->ulid]]]);

        $this->inTenant(function (): void {
            $profile = AssessmentProfile::where('ulid', $this->activeUnused->ulid)->firstOrFail();
            $this->assertSame(2, $profile->versions()->count());
            $this->assertSame($this->activeUnusedV1->id, $profile->current_version_id);
            $this->assertSame(1, AssessmentProfile::withTrashed()->where('ulid', $this->activeUnused->ulid)->count());
        });
    }

    #[Test]
    public function a_backup_without_the_unused_profiles_still_imports_as_before(): void
    {
        $file = $this->exportZip($this->teacher);
        $copy = tempnam(sys_get_temp_dir(), 'lapis-old-profiles-').'.zip';
        copy($file->getPathname(), $copy);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = json_decode((string) $zip->getFromName('backup-lapis.json'), true, flags: JSON_THROW_ON_ERROR);

        // What an earlier file looked like: only the profile a class uses.
        $keep = $this->usedProfile->ulid;
        $versions = collect($json['assessment_profile_versions'])->where('profile_ulid', $keep)->values();
        $json['assessment_profiles'] = collect($json['assessment_profiles'])->where('ulid', $keep)->values()->all();
        $json['assessment_profile_versions'] = $versions->all();
        $json['profile_version_domains'] = collect($json['profile_version_domains'])->whereIn('version_ulid', $versions->pluck('ulid'))->values()->all();
        $json['profile_version_periods'] = collect($json['profile_version_periods'])->whereIn('version_ulid', $versions->pluck('ulid'))->values()->all();
        $zip->addFromString('backup-lapis.json', json_encode($json, JSON_THROW_ON_ERROR));
        $zip->close();

        $other = User::factory()->create();
        $destination = $other->personalOrganization();
        $import = $this->uploadInto($destination, $other, new UploadedFile($copy, 'backup.zip', 'application/zip', null, true));
        $done = $this->confirm($import, $other, $destination);

        $this->assertSame(DataImportStatus::Imported, $done->status);
        $this->assertSame(1, $this->inTenant(fn (): int => AssessmentProfile::count(), $destination));
    }
}
