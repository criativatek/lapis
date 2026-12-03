<?php

namespace Tests\Feature\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\AcademicPeriod;
use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\AssessmentProfileVersion;
use App\Models\Classification;
use App\Models\ClassificationScope;
use App\Models\ClassificationStatus;
use App\Models\DataExport;
use App\Models\DataImport;
use App\Models\Domain;
use App\Models\Enrollment;
use App\Models\EvidenceKind;
use App\Models\EvidenceRecord;
use App\Models\Instrument;
use App\Models\InstrumentItem;
use App\Models\InterimAssessment;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionEffectiveness;
use App\Models\InterventionReview;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\ItemDomainAllocation;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ResultState;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\SelfAssessment;
use App\Models\SelfAssessmentFilledBy;
use App\Models\SelfAssessmentQuestion;
use App\Models\SelfAssessmentQuestionRole;
use App\Models\SelfAssessmentResponse;
use App\Models\SelfAssessmentStatus;
use App\Models\SelfAssessmentTemplate;
use App\Models\Student;
use App\Models\StudentIdentity;
use App\Models\StudentItemScore;
use App\Models\Subject;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\CaptureInterimAssessment;
use App\Services\Import\Backup\BuildImportPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Import\Backup\UnresolvedRestoreReferenceException;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use ZipArchive;

/**
 * Issues #66 and #183 (E04): restoring a backup into a class and enrollments
 * that ALREADY exist. `writeEnrollments()` used to hand the writers only the
 * enrollments it created, so everything hanging from an existing enrollment
 * lost its student — in MySQL a student report with no enrollment even broke
 * the `reports_scope_matches_type_check` constraint and failed the whole
 * restore. The assertions here read the foreign keys directly, so they hold in
 * SQLite (which has no such CHECK) as well as in MySQL.
 */
class RestoreIntoExistingEnrollmentsTest extends TestCase
{
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $teacher;

    private Organization $organization;

    private SchoolClass $class;

    /** @var list<Enrollment> */
    private array $enrollments = [];

    private AcademicPeriod $period;

    private Instrument $instrument;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();
        $this->scenario();
    }

    private function inTenant(callable $callback, ?Organization $organization = null): mixed
    {
        return app(CurrentOrganization::class)->runFor($organization ?? $this->organization, $callback);
    }

    private function scenario(): void
    {
        $this->inTenant(function (): void {
            $organization = $this->organization;
            $year = AcademicYear::factory()->recycle($organization)->create(['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31']);
            $this->period = AcademicPeriod::factory()->recycle($organization)->for($year)->create([
                'label' => '1.º Período', 'sequence' => 1, 'starts_on' => '2025-09-01', 'ends_on' => '2025-12-31',
            ]);
            $subject = Subject::factory()->recycle($organization)->create(['name' => 'Matemática']);
            $scale = Scale::where('name', 'Escala 1 a 5')->with('levels')->firstOrFail();
            $profile = AssessmentProfile::factory()->recycle($organization)->create(['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil de Matemática']);
            $version = AssessmentProfileVersion::factory()->recycle($organization)->create([
                'assessment_profile_id' => $profile->id, 'scale_id' => $scale->id, 'domain_weight_mode' => 'must_total_100',
            ]);
            $domains = collect([
                Domain::factory()->recycle($organization)->create(['subject_id' => $subject->id, 'name' => 'Conhecimento', 'code' => 'CON', 'sequence' => 1]),
                Domain::factory()->recycle($organization)->create(['subject_id' => $subject->id, 'name' => 'Raciocínio', 'code' => 'RAC', 'sequence' => 2]),
            ]);

            foreach ($domains as $index => $domain) {
                $version->domains()->create(['domain_id' => $domain->id, 'weight_percent' => 50, 'sequence' => $index + 1]);
            }
            $version->periods()->create(['academic_period_id' => $this->period->id, 'contributes_to_accumulated' => true]);
            $version = app(ActivateProfileVersion::class)->activate($version->refresh(), $this->teacher);

            $this->class = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '7.º A Existente',
                'assessment_profile_version_id' => $version->id,
            ]);
            $this->class->teachers()->attach($this->teacher, ['role' => 'owner']);

            foreach (['Aluno Um', 'Aluna Dois'] as $index => $name) {
                $student = Student::factory()->recycle($organization)->create();
                StudentIdentity::create(['student_id' => $student->id, 'organization_id' => $organization->id, 'display_name' => $name]);
                $this->enrollments[] = Enrollment::factory()->recycle($organization)->create([
                    'class_id' => $this->class->id, 'student_id' => $student->id, 'class_number' => $index + 1, 'enrolled_on' => '2025-09-01',
                ]);
            }

            $this->instrument = Instrument::factory()->recycle($organization)->create([
                'class_id' => $this->class->id, 'academic_period_id' => $this->period->id, 'title' => 'Ficha de avaliação',
                'applied_on' => '2025-10-15', 'status' => 'completed', 'counts_toward_classification' => true, 'total_points' => 20,
            ]);
            $items = collect([
                InstrumentItem::factory()->recycle($organization)->create(['instrument_id' => $this->instrument->id, 'code' => 'Q1', 'sequence' => 1, 'points_possible' => 10]),
                InstrumentItem::factory()->recycle($organization)->create(['instrument_id' => $this->instrument->id, 'code' => 'Q2', 'sequence' => 2, 'points_possible' => 10]),
            ]);

            foreach ($items as $index => $item) {
                ItemDomainAllocation::create(['instrument_item_id' => $item->id, 'domain_id' => $domains[$index]->id, 'allocation_percent' => 100]);

                foreach ($this->enrollments as $enrollment) {
                    StudentItemScore::create([
                        'instrument_id' => $this->instrument->id, 'instrument_item_id' => $item->id, 'enrollment_id' => $enrollment->id,
                        'result_state' => ResultState::Assessed, 'points_earned' => 6 + $index, 'assessed_at' => '2025-10-20 12:00:00',
                        'assessed_by' => $this->teacher->id,
                    ]);
                }
            }

            $level = $scale->levels->firstWhere('code', '4') ?? $scale->levels->sortByDesc('sequence')->firstOrFail();

            EvidenceRecord::create([
                'class_id' => $this->class->id, 'enrollment_id' => $this->enrollments[0]->id, 'academic_period_id' => $this->period->id,
                'domain_id' => $domains[0]->id, 'occurred_at' => '2025-10-21 09:00:00', 'kind' => EvidenceKind::Note,
                'description' => 'Resolve problemas com autonomia.', 'created_by' => $this->teacher->id,
            ]);

            Classification::create([
                'enrollment_id' => $this->enrollments[0]->id, 'academic_period_id' => $this->period->id, 'scope' => ClassificationScope::Period,
                'assessment_profile_version_id' => $version->id, 'status' => ClassificationStatus::Confirmed,
                'proposed_normalized_value' => 70, 'proposed_value' => 4, 'proposed_scale_level_id' => $level->id,
                'final_value' => 4, 'final_scale_level_id' => $level->id, 'confirmed_by' => $this->teacher->id, 'confirmed_at' => '2025-12-15 12:00:00',
            ]);

            $template = SelfAssessmentTemplate::create([
                'assessment_profile_version_id' => $version->id, 'class_id' => $this->class->id, 'name' => 'Balanço do período', 'is_active' => true,
            ]);
            $question = SelfAssessmentQuestion::create([
                'self_assessment_template_id' => $template->id, 'role' => SelfAssessmentQuestionRole::Global,
                'prompt' => 'Como avalias globalmente o teu trabalho?', 'answer_kind' => 'scale', 'scale_id' => $scale->id, 'sequence' => 1,
            ]);
            $selfAssessment = SelfAssessment::create([
                'enrollment_id' => $this->enrollments[1]->id, 'academic_period_id' => $this->period->id, 'self_assessment_template_id' => $template->id,
                'status' => SelfAssessmentStatus::Submitted, 'filled_by' => SelfAssessmentFilledBy::Student,
                'reflection' => 'Consegui melhorar.', 'submitted_at' => '2025-12-10 10:00:00',
            ]);
            SelfAssessmentResponse::create(['self_assessment_id' => $selfAssessment->id, 'self_assessment_question_id' => $question->id, 'scale_level_id' => $level->id]);

            $intervention = Intervention::create([
                'class_id' => $this->class->id, 'enrollment_id' => $this->enrollments[0]->id, 'academic_period_id' => $this->period->id,
                'domain_id' => $domains[0]->id, 'target_type' => InterventionTargetType::Student, 'domain_relation' => InterventionDomainRelation::Specific,
                'title' => 'Treino orientado', 'description' => 'Resolver dois problemas por semana.',
                'description_source' => InterventionDescriptionSource::Manual, 'status' => InterventionStatus::InProgress,
                'started_on' => '2025-10-22', 'include_in_report' => true, 'available_for_reports' => true, 'created_by' => $this->teacher->id,
            ]);
            $intervention->participants()->attach($this->enrollments[0]->id);
            InterventionReview::create([
                'intervention_id' => $intervention->id, 'reviewed_on' => '2025-11-30', 'effectiveness' => InterventionEffectiveness::Effective,
                'notes' => 'Maior autonomia.', 'reviewed_by' => $this->teacher->id,
            ]);

            $interim = app(CaptureInterimAssessment::class)->capture(
                $this->class->fresh(), $this->period, Carbon::parse('2025-11-15'), $this->teacher, ['name' => 'Avaliação intercalar de novembro'],
            );

            Report::factory()->recycle($organization)->finalized()->create([
                'class_id' => $this->class->id, 'academic_year_id' => $year->id, 'academic_period_id' => $this->period->id,
                'interim_assessment_id' => $interim->id, 'title' => 'Relatório da turma', 'scope_label' => $this->period->label,
                'finalized_by' => $this->teacher->id, 'created_by' => $this->teacher->id,
            ]);
            Report::factory()->recycle($organization)->student()->finalized()->create([
                'class_id' => $this->class->id, 'enrollment_id' => $this->enrollments[1]->id, 'academic_year_id' => $year->id,
                'academic_period_id' => $this->period->id, 'title' => 'Relatório do aluno', 'scope_label' => $this->period->label,
                'finalized_by' => $this->teacher->id, 'created_by' => $this->teacher->id,
            ]);
        });
    }

    private function backupUpload(): UploadedFile
    {
        $this->actingAs($this->teacher)->withSession(['organization_id' => $this->organization->id])
            ->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $this->teacher->id)->latest('id')->firstOrFail();

        return new UploadedFile(Storage::disk('local')->path($export->disk_path), 'backup.zip', 'application/zip', null, true);
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    private function rewriteBackup(UploadedFile $file, callable $mutate): UploadedFile
    {
        $copy = tempnam(sys_get_temp_dir(), 'lapis-existing-enrollments-').'.zip';
        copy($file->getPathname(), $copy);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($copy));
        $json = $mutate(json_decode((string) $zip->getFromName('backup-lapis.json'), true));
        $zip->addFromString('backup-lapis.json', (string) json_encode($json));
        $zip->close();

        return new UploadedFile($copy, 'backup.zip', 'application/zip', null, true);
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

    private function confirm(Organization $organization, User $actor, DataImport $import): DataImport
    {
        $this->actingAs($actor)->withSession(['organization_id' => $organization->id])
            ->post("/data-imports/{$import->ulid}/confirm")
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        return $import->fresh();
    }

    /**
     * @return array{rows: array<string, array<int, array<string, mixed>>>, counts: array<string, array<string, int>>, can_confirm: bool}
     */
    private function planFor(DataImport $import, User $actor, Organization $organization): array
    {
        return $this->inTenant(fn (): array => app(BuildImportPlan::class)->build($import->canonical_snapshot ?? [], $organization, $actor, []), $organization);
    }

    /**
     * Everything that hangs from a student or a class is deleted for good; the
     * class, the students and the enrollments stay, so the restore finds them
     * `existing`.
     */
    private function deleteWhatHangsFromEnrollments(): void
    {
        $this->inTenant(function (): void {
            DB::table('reports')->delete();
            DB::table('interim_assessments')->delete();
            DB::table('intervention_reviews')->delete();
            DB::table('intervention_enrollment')->delete();
            Intervention::withTrashed()->forceDelete();
            EvidenceRecord::withTrashed()->forceDelete();
            DB::table('student_item_scores')->delete();
            DB::table('classifications')->delete();
            DB::table('self_assessment_responses')->delete();
            DB::table('self_assessments')->delete();
        });
    }

    /** @return array<string, int> */
    private function tableCounts(): array
    {
        return $this->inTenant(fn (): array => [
            'enrollments' => Enrollment::count(), 'students' => Student::count(), 'classes' => SchoolClass::count(),
            'interventions' => Intervention::count(), 'reports' => Report::count(), 'scores' => StudentItemScore::count(),
            'classifications' => Classification::count(), 'self_assessments' => SelfAssessment::count(),
            'responses' => SelfAssessmentResponse::count(), 'interim' => InterimAssessment::count(), 'evidence' => EvidenceRecord::count(),
        ]);
    }

    #[Test]
    public function restoring_into_existing_enrollments_reconnects_everything_to_the_right_student(): void
    {
        $file = $this->backupUpload();
        $before = $this->tableCounts();
        $enrollmentIds = collect($this->enrollments)->map->id->all();

        $this->deleteWhatHangsFromEnrollments();
        $this->assertSame(0, $this->tableCounts()['interventions']);

        $import = $this->uploadInto($this->organization, $this->teacher, $file);
        $done = $this->confirm($this->organization, $this->teacher, $import);

        $this->assertSame($before, $this->tableCounts(), 'Tudo volta; nada se duplica.');
        $this->assertSame(0, $done->summary['enrollments']['created']);
        $this->assertSame(0, $done->summary['classes']['created']);
        $this->assertSame(1, $done->summary['interventions_created']);
        $this->assertSame(2, $done->summary['reports_created']);
        $this->assertSame(4, $done->summary['student_item_scores_created']);
        $this->assertSame(1, $done->summary['classifications_created']);
        $this->assertSame(1, $done->summary['self_assessments_created']);
        $this->assertSame(1, $done->summary['interim_assessments_created']);
        $this->assertSame(1, $done->summary['evidence_records_created']);

        $this->inTenant(function () use ($enrollmentIds): void {
            [$first, $second] = $enrollmentIds;

            $intervention = Intervention::sole();
            $this->assertSame($first, $intervention->enrollment_id);
            $this->assertSame([$first], $intervention->participants()->pluck('enrollments.id')->all());

            $this->assertSame($second, Report::where('type', 'student')->sole()->enrollment_id);
            $this->assertNull(Report::where('type', 'class')->sole()->enrollment_id);
            $this->assertSame(InterimAssessment::sole()->id, Report::where('type', 'class')->sole()->interim_assessment_id);

            $this->assertSame([$first => 2, $second => 2], StudentItemScore::query()->selectRaw('enrollment_id, count(*) as total')->groupBy('enrollment_id')->pluck('total', 'enrollment_id')->all());
            $this->assertSame($first, Classification::sole()->enrollment_id);
            $this->assertSame($second, SelfAssessment::sole()->enrollment_id);
            $this->assertSame(SelfAssessment::sole()->id, SelfAssessmentResponse::sole()->self_assessment_id);
            $this->assertSame($first, EvidenceRecord::sole()->enrollment_id);
        });
    }

    #[Test]
    public function importing_the_same_file_again_creates_nothing(): void
    {
        $file = $this->backupUpload();
        $this->deleteWhatHangsFromEnrollments();

        $this->confirm($this->organization, $this->teacher, $this->uploadInto($this->organization, $this->teacher, $file));
        $afterFirst = $this->tableCounts();

        $again = $this->uploadInto($this->organization, $this->teacher, $file);
        $plan = $this->planFor($again, $this->teacher, $this->organization);

        $this->assertSame(0, collect($plan['counts'])->sum('new'), 'Nada de novo no plano.');
        $this->assertFalse($plan['can_confirm']);
        $this->assertSame($afterFirst, $this->tableCounts());
    }

    #[Test]
    public function restoring_into_an_empty_account_still_works_and_links_everything(): void
    {
        $file = $this->backupUpload();
        $destinationActor = User::factory()->create();
        $destination = $destinationActor->personalOrganization();

        $import = $this->uploadInto($destination, $destinationActor, $file);
        $done = $this->confirm($destination, $destinationActor, $import);

        $this->assertSame(2, $done->summary['enrollments']['created']);
        $this->assertSame(1, $done->summary['interventions_created']);
        $this->assertSame(4, $done->summary['student_item_scores_created']);

        $this->inTenant(function (): void {
            $enrollmentIds = Enrollment::pluck('id')->all();
            $this->assertCount(2, $enrollmentIds);

            $intervention = Intervention::sole();
            $this->assertContains($intervention->enrollment_id, $enrollmentIds);
            $this->assertSame([$intervention->enrollment_id], $intervention->participants()->pluck('enrollments.id')->all());
            $this->assertContains(Report::where('type', 'student')->sole()->enrollment_id, $enrollmentIds);
            $this->assertSame(4, StudentItemScore::whereIn('enrollment_id', $enrollmentIds)->count());
            $this->assertContains(Classification::sole()->enrollment_id, $enrollmentIds);
            $this->assertContains(SelfAssessment::sole()->enrollment_id, $enrollmentIds);
        }, $destination);
    }

    #[Test]
    public function a_participant_whose_enrollment_cannot_be_restored_is_left_out_with_a_warning(): void
    {
        $file = $this->rewriteBackup($this->backupUpload(), function (array $json): array {
            $json['interventions'][0]['participant_enrollment_ulids'][] = (string) Str::ulid();

            return $json;
        });
        $this->deleteWhatHangsFromEnrollments();

        $import = $this->uploadInto($this->organization, $this->teacher, $file);
        $plan = $this->planFor($import, $this->teacher, $this->organization);

        $row = collect($plan['rows']['interventions'])->firstWhere('classification', 'new');
        $this->assertNotNull($row);
        $this->assertCount(1, $row['participant_enrollment_ulids']);
        $this->assertStringContainsString('1 participante(s)', (string) $row['warning']);

        $this->confirm($this->organization, $this->teacher, $import);
        $this->inTenant(fn () => $this->assertCount(1, Intervention::sole()->participants));
    }

    #[Test]
    public function an_intervention_with_every_participant_restorable_carries_no_warning(): void
    {
        $file = $this->backupUpload();
        $this->deleteWhatHangsFromEnrollments();

        $plan = $this->planFor($this->uploadInto($this->organization, $this->teacher, $file), $this->teacher, $this->organization);

        $this->assertNull(collect($plan['rows']['interventions'])->firstWhere('classification', 'new')['warning']);
    }

    #[Test]
    public function resolve_required_id_returns_null_only_for_no_reference_and_throws_for_a_missing_one(): void
    {
        $resolver = new class
        {
            use ResolvesWrittenReferences;

            /** @param array<string, int> $map */
            public function resolve(?string $ulid, array $map): ?int
            {
                return $this->resolveRequiredId($ulid, $map, 'enrollment');
            }
        };

        $this->assertNull($resolver->resolve(null, ['a' => 1]));
        $this->assertSame(1, $resolver->resolve('a', ['a' => 1]));

        $this->expectException(UnresolvedRestoreReferenceException::class);
        $this->expectExceptionMessage('enrollment');
        $resolver->resolve('missing', ['a' => 1]);
    }
}
