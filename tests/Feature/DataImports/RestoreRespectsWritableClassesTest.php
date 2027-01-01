<?php

namespace Tests\Feature\DataImports;

use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\DataImportStatus;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\ItemDomainAllocation;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;

/**
 * O restauro respeita as turmas que o utilizador pode escrever, também no que delas depende.
 *
 * Uma turma que já existe e que quem restaura não pode escrever (não a leciona numa instituição, responsável
 * incluído, só a observa, ou está arquivada) já ficava `invalid`. O que se prende às suas inscrições e aos
 * seus elementos — pontuações, classificações e o resto — também não entra: cada linha fica `invalid` com o
 * motivo da turma, e nada é escrito. Quem a leciona continua a restaurar.
 *
 * Só dados fictícios.
 */
class RestoreRespectsWritableClassesTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function membersWhoMayNotWrite(): array
    {
        return [
            'não leciona a turma' => ['stranger', 'Não leciona esta turma: não pode restaurar dados para ela.'],
            'só observa a turma' => ['observer', 'Só observa esta turma: não pode restaurar dados para ela.'],
            'turma arquivada' => ['archived', 'Turma arquivada: reative-a antes de restaurar dados para ela.'],
        ];
    }

    #[Test]
    #[DataProvider('membersWhoMayNotWrite')]
    public function a_member_who_may_not_write_the_class_restores_no_score_or_classification_into_it(string $role, string $reason): void
    {
        [$institution, $head] = $this->institution();
        $teacher = $this->member($institution);
        $member = $this->member($institution);
        $class = $this->assessedClass($institution, $teacher);

        if ($role === 'observer') {
            $this->inTenant($institution, fn () => $class->teachers()->attach($member, ['role' => 'observer']));
        }

        if ($role === 'archived') {
            $this->inTenant($institution, function () use ($class, $member): void {
                $class->teachers()->attach($member, ['role' => 'owner']);
                $class->forceFill(['archived_at' => now()])->save();
            });
        }

        // The teacher's own copy, and then the scores and the classification are no longer in the account.
        $file = $this->exportOf($teacher, $institution);
        $this->dropAssessment($class);

        $import = $this->upload($file, $member, $institution);
        $plan = $this->planFor($import, $member, $institution);

        foreach (['student_item_scores', 'classifications'] as $domain) {
            $this->assertNotEmpty($plan['rows'][$domain], $domain);
            $this->assertSame([], collect($plan['rows'][$domain])->where('classification', 'new')->values()->all(), "Nada de novo em {$domain}.");
            $this->assertSame([['invalid', $reason]], collect($plan['rows'][$domain])->map(fn (array $row): array => [$row['classification'], $row['reason'] ?? null])->unique()->values()->all(), $domain);
        }

        $this->confirm($import, $member, $institution);
        $this->assertSame([0, 0], $this->assessmentIn($class), 'Nada se escreve na turma.');
    }

    #[Test]
    public function an_element_that_already_exists_in_a_class_the_member_does_not_teach_receives_no_item(): void
    {
        [$institution] = $this->institution();
        $teacher = $this->member($institution);
        $member = $this->member($institution);
        $class = $this->assessedClass($institution, $teacher);
        $file = $this->exportOf($teacher, $institution);

        // The second item (and its score) no longer exists in the account; the element does.
        $item = $this->inTenant($institution, fn (): InstrumentItem => InstrumentItem::query()->where('code', 'Q2')->firstOrFail());
        DB::table('student_item_scores')->where('instrument_item_id', $item->id)->delete();
        DB::table('item_domain_allocations')->where('instrument_item_id', $item->id)->delete();
        DB::table('instrument_items')->where('id', $item->id)->delete();

        $import = $this->upload($file, $member, $institution);
        $plan = $this->planFor($import, $member, $institution);
        $reason = 'Não leciona esta turma: não pode restaurar dados para ela.';

        // What is already there stays `existing`; only what would be written is refused, with the reason.
        $this->assertSame(['existing'], collect($plan['rows']['instruments'])->pluck('classification')->unique()->values()->all());
        $this->assertSame([], collect($plan['rows']['instrument_items'])->where('classification', 'new')->values()->all());
        $this->assertSame([$reason], collect($plan['rows']['instrument_items'])->where('classification', 'invalid')->pluck('reason')->unique()->values()->all());

        $this->confirm($import, $member, $institution);
        $this->assertSame(1, $this->inTenant($institution, fn (): int => InstrumentItem::query()->count()), 'O item não volta pela mão de quem não leciona a turma.');
        $this->assertSame([1, 1], $this->assessmentIn($class));
    }

    #[Test]
    public function a_score_pointing_at_an_item_of_a_class_the_member_does_not_teach_is_not_written(): void
    {
        [$institution] = $this->institution();
        $teacher = $this->member($institution);
        $member = $this->member($institution);
        $theirs = $this->assessedClass($institution, $teacher);
        $mine = $this->assessedClass($institution, $member, '8.º Y fictício');

        // The member's own copy, with one more score: on an item of the colleague's class, for a student of their own.
        $json = $this->jsonOf($this->exportOf($member, $institution));
        $foreignItem = $this->inTenant($institution, fn (): string => (string) InstrumentItem::query()->whereHas('instrument', fn ($query) => $query->where('class_id', $theirs->id))->where('code', 'Q1')->value('ulid'));
        // The item travels too, with the colleague's identity: here it is `existing` by that identity.
        $json['instrument_items'][] = ['ulid' => $foreignItem] + $json['instrument_items'][0];
        $json['student_item_scores'][] = ['item_ulid' => $foreignItem] + $json['student_item_scores'][0];
        $this->dropAssessment($theirs);

        $import = $this->upload($this->jsonUpload($json), $member, $institution);
        $plan = $this->planFor($import, $member, $institution);
        $injected = collect($plan['rows']['student_item_scores'])->last();
        $this->assertSame(['invalid', 'Não leciona esta turma: não pode restaurar dados para ela.'], [$injected['classification'], $injected['reason']]);

        $this->confirm($import, $member, $institution);
        $this->assertSame([0, 0], $this->assessmentIn($theirs), 'Nada entra no elemento da turma do colega.');
        $this->assertSame([2, 1], $this->assessmentIn($mine));
    }

    #[Test]
    public function a_score_whose_item_and_student_are_of_two_different_classes_is_not_written(): void
    {
        [$institution] = $this->institution();
        $teacher = $this->member($institution);
        $first = $this->assessedClass($institution, $teacher);
        $second = $this->assessedClass($institution, $teacher, '8.º Y fictício');
        $json = $this->jsonOf($this->exportOf($teacher, $institution));
        $this->dropAssessment($second);

        $secondEnrollment = $this->inTenant($institution, fn (): string => (string) Enrollment::query()->where('class_id', $second->id)->value('ulid'));
        $firstItem = $this->inTenant($institution, fn (): string => (string) InstrumentItem::query()->whereHas('instrument', fn ($query) => $query->where('class_id', $first->id))->where('code', 'Q1')->value('ulid'));
        $json['student_item_scores'] = [['item_ulid' => $firstItem, 'enrollment_ulid' => $secondEnrollment] + $json['student_item_scores'][0]];

        $import = $this->upload($this->jsonUpload($json), $teacher, $institution);
        $plan = $this->planFor($import, $teacher, $institution);
        $this->assertSame('invalid', $plan['rows']['student_item_scores'][0]['classification']);
        $this->assertSame('O item e o aluno desta pontuação são de turmas diferentes: a pontuação não é restaurada.', $plan['rows']['student_item_scores'][0]['reason']);
    }

    #[Test]
    public function restoring_ones_own_copy_with_an_archived_class_refuses_nothing_that_is_already_there(): void
    {
        [$institution] = $this->institution();
        $teacher = $this->member($institution);
        $class = $this->assessedClass($institution, $teacher);
        $file = $this->exportOf($teacher, $institution);
        $this->inTenant($institution, fn () => $class->forceFill(['archived_at' => now()])->save());

        $import = $this->upload($file, $teacher, $institution);
        $plan = $this->planFor($import, $teacher, $institution);

        foreach (['instruments', 'instrument_items', 'student_item_scores', 'classifications'] as $domain) {
            $this->assertSame(['existing'], collect($plan['rows'][$domain])->pluck('classification')->unique()->values()->all(), $domain);
        }
    }

    #[Test]
    public function the_teacher_of_the_class_restores_the_scores_and_the_classification(): void
    {
        [$institution] = $this->institution();
        $teacher = $this->member($institution);
        $class = $this->assessedClass($institution, $teacher);
        $before = $this->assessmentIn($class);

        $file = $this->exportOf($teacher, $institution);
        $this->dropAssessment($class);
        $import = $this->upload($file, $teacher, $institution);
        $this->confirm($import, $teacher, $institution);

        $this->assertSame($before, $this->assessmentIn($class));
        $this->assertSame([2, 1], $before);
    }

    #[Test]
    public function the_head_of_the_institution_restores_no_score_into_a_class_they_do_not_teach(): void
    {
        // The head writes nothing in a colleague's class in the application, and restoring gives no more.
        [$institution, $head] = $this->institution();
        $teacher = $this->member($institution);
        $class = $this->assessedClass($institution, $teacher);
        $before = $this->assessmentIn($class);

        $file = $this->exportOf($teacher, $institution);
        $this->dropAssessment($class);
        $import = $this->upload($file, $head, $institution);
        $this->confirm($import, $head, $institution);

        $this->assertSame([2, 1], $before);
        $this->assertSame([0, 0], $this->assessmentIn($class));
    }

    #[Test]
    public function a_copy_restored_into_another_organization_never_touches_the_original_class(): void
    {
        [$institution] = $this->institution();
        $teacher = $this->member($institution);
        $class = $this->assessedClass($institution, $teacher);
        $file = $this->exportOf($teacher, $institution);
        $this->dropAssessment($class);

        // Another institution, where the same person restores: everything is a clone there.
        [$other] = $this->institution();
        $other->members()->attach($teacher, ['joined_at' => now()]);
        // Numa instituição só o responsável cria a estrutura que o ficheiro leva.
        $other->forceFill(['owner_id' => $teacher->id])->save();
        $import = $this->upload($file, $teacher, $other);
        $this->confirm($import, $teacher, $other);

        $this->assertSame([0, 0], $this->assessmentIn($class), 'A turma original fica como estava.');
        $this->assertSame(1, $this->inTenant($other, fn (): int => Classification::query()->count()));
        $this->assertSame(2, $this->inTenant($other, fn (): int => StudentItemScore::query()->count()));
    }

    // ------------------------------------------------------------------ scenario

    /** @return array{Organization, User} */
    private function institution(): array
    {
        $owner = User::factory()->withoutOrganization()->create();
        $organization = Organization::factory()->institutional()->create(['owner_id' => $owner->id]);
        $organization->members()->attach($owner, ['joined_at' => now()]);
        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->id,
            'plan_id' => Plan::where('key', 'institutional')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => now(),
        ]);

        return [$organization, $owner];
    }

    private function member(Organization $organization): User
    {
        $user = User::factory()->create();
        $organization->members()->attach($user, ['joined_at' => now()]);

        return $user;
    }

    private function inTenant(Organization $organization, callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization, $callback);
    }

    /** A class with one student, one element with two items (one per domain), both scored, and a confirmed classification. */
    private function assessedClass(Organization $organization, User $teacher, string $label = '7.º Z fictício'): SchoolClass
    {
        return $this->inTenant($organization, function () use ($organization, $teacher, $label): SchoolClass {
            $year = AcademicYear::query()->where('label', '2025/2026')->first()
                ?? AcademicYear::factory()->recycle($organization)->create(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31']);
            $period = AcademicPeriod::query()->where('academic_year_id', $year->id)->first()
                ?? AcademicPeriod::factory()->recycle($organization)->for($year)->create(['label' => '1.º Período', 'sequence' => 1, 'starts_on' => '2025-09-01', 'ends_on' => '2025-12-31']);
            $subject = Subject::factory()->recycle($organization)->create(['name' => 'Matemática Fictícia '.$label]);
            $scale = Scale::where('name', 'Escala 1 a 5')->with('levels')->firstOrFail();
            $profile = AssessmentProfile::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil fictício '.$label]);
            $version = AssessmentProfileVersion::factory()->recycle($organization)->create(['assessment_profile_id' => $profile->id, 'scale_id' => $scale->id, 'domain_weight_mode' => 'must_total_100']);
            $domains = collect([
                Domain::factory()->recycle($organization)->create(['subject_id' => $subject->id, 'name' => 'Conhecimento', 'code' => 'CON', 'sequence' => 1]),
                Domain::factory()->recycle($organization)->create(['subject_id' => $subject->id, 'name' => 'Raciocínio', 'code' => 'RAC', 'sequence' => 2]),
            ]);

            foreach ($domains as $index => $domain) {
                $version->domains()->create(['domain_id' => $domain->id, 'weight_percent' => 50, 'sequence' => $index + 1]);
            }

            $version->periods()->create(['academic_period_id' => $period->id, 'contributes_to_accumulated' => true]);
            $version = app(ActivateProfileVersion::class)->activate($version->refresh(), $teacher);

            $class = SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => $label, 'assessment_profile_version_id' => $version->id]);
            $class->teachers()->attach($teacher, ['role' => 'owner']);

            $student = Student::factory()->recycle($organization)->create();
            StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $organization->id, 'display_name' => 'Aluna Fictícia']);
            $enrollment = Enrollment::factory()->recycle($organization)->create(['class_id' => $class->id, 'student_id' => $student->id, 'class_number' => 1, 'enrolled_on' => '2025-09-01']);

            $instrument = Instrument::factory()->recycle($organization)->create([
                'class_id' => $class->id, 'academic_period_id' => $period->id, 'title' => 'Ficha fictícia', 'applied_on' => '2025-10-15',
                'status' => 'completed', 'counts_toward_classification' => true, 'total_points' => 20,
            ]);

            foreach ($domains as $index => $domain) {
                $item = InstrumentItem::factory()->recycle($organization)->create(['instrument_id' => $instrument->id, 'code' => 'Q'.($index + 1), 'sequence' => $index + 1, 'points_possible' => 10]);
                ItemDomainAllocation::create(['instrument_item_id' => $item->id, 'domain_id' => $domain->id, 'allocation_percent' => 100]);
                StudentItemScore::create([
                    'instrument_id' => $instrument->id, 'instrument_item_id' => $item->id, 'enrollment_id' => $enrollment->id,
                    'result_state' => ResultState::Assessed, 'points_earned' => 7 + $index, 'assessed_at' => '2025-10-20 12:00:00', 'assessed_by' => $teacher->id,
                ]);
            }

            $level = $scale->levels->firstWhere('code', '4');
            Classification::create([
                'enrollment_id' => $enrollment->id, 'academic_period_id' => $period->id, 'scope' => ClassificationScope::Period,
                'assessment_profile_version_id' => $version->id, 'status' => ClassificationStatus::Confirmed,
                'proposed_normalized_value' => 75, 'proposed_value' => 4, 'proposed_scale_level_id' => $level->id,
                'final_value' => 4, 'final_scale_level_id' => $level->id, 'confirmed_by' => $teacher->id, 'confirmed_at' => '2025-12-15 12:00:00',
            ]);

            return $class->fresh();
        });
    }

    private function dropAssessment(SchoolClass $class): void
    {
        $enrollmentIds = DB::table('enrollments')->where('class_id', $class->id)->pluck('id');
        DB::table('student_item_scores')->whereIn('enrollment_id', $enrollmentIds)->delete();
        DB::table('classifications')->whereIn('enrollment_id', $enrollmentIds)->delete();
        $this->assertSame([0, 0], $this->assessmentIn($class));
    }

    /** @return array{int, int} the scores and the classifications of the class */
    private function assessmentIn(SchoolClass $class): array
    {
        $enrollmentIds = DB::table('enrollments')->where('class_id', $class->id)->pluck('id');

        return [
            DB::table('student_item_scores')->whereIn('enrollment_id', $enrollmentIds)->count(),
            DB::table('classifications')->whereIn('enrollment_id', $enrollmentIds)->count(),
        ];
    }

    private function exportOf(User $user, Organization $organization): UploadedFile
    {
        $this->actingAs($user)->withSession(['organization_id' => $organization->id])->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $user->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path((string) $export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    private function upload(UploadedFile $file, User $actor, Organization $organization): DataImport
    {
        if (! app(Entitlements::class)->allowsFor($organization, 'data_backup_restore')) {
            $this->subscribeOrganizationTo($organization, 'pro');
        }

        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])->post('/data-imports', ['file' => $file])->assertSessionHasNoErrors();

        return DataImport::withoutGlobalScope('organization')->where('organization_id', $organization->id)->where('requested_by', $actor->id)->latest('id')->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function planFor(DataImport $import, User $actor, Organization $organization): array
    {
        return $this->inTenant($organization, fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $organization, $actor, []));
    }

    private function confirm(DataImport $import, User $actor, Organization $organization): void
    {
        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])->post("/data-imports/{$import->ulid}/confirm")
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(DataImportStatus::Imported, $import->fresh()?->status, 'O restauro foi confirmado (nada foi revertido).');
    }

    /** @return array<string, mixed> */
    private function jsonOf(UploadedFile $zip): array
    {
        $archive = new \ZipArchive;
        $archive->open($zip->getPathname());
        $json = json_decode((string) $archive->getFromName('backup-lapis.json'), true);
        $archive->close();
        $this->assertIsArray($json);

        return $json;
    }

    /** @param array<string, mixed> $json */
    private function jsonUpload(array $json): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'lapis-restore-');
        file_put_contents($path, (string) json_encode($json, JSON_UNESCAPED_UNICODE));

        return new UploadedFile($path, 'backup.json', 'application/json', null, true);
    }
}
