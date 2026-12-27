<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\ConfigSharing\BuildConfigurationImportPlan;
use App\Actions\ConfigSharing\GenerateConfigurationPackage;
use App\Actions\ConfigSharing\WriteConfigurationImport;
use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicYear;
use App\Models\AcademicYearStatus;
use App\Models\AssessmentProfile;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\Accompaniment\StudentWeekSchedule;
use App\Support\Entitlements\Entitlements;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

/**
 * A3 da separação entre regimes: importação de configuração, estado inicial do ano do superior
 * e inscrições em unidades curriculares nas vistas do aluno da escola. Dados fictícios.
 */
class RegimeSeparationA3Test extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    #[Test]
    public function a_package_year_with_the_label_of_a_higher_education_year_coexists_and_never_reuses_it(): void
    {
        [, $organization] = $this->personalAccount('Docente Teste A3');
        $higher = $this->year($organization, '2026/2027', EducationLevel::Higher);

        $this->inTenant($organization, function () use ($higher): void {
            $plan = app(BuildConfigurationImportPlan::class)->handle($this->package());
            $byType = collect($plan['rows'])->keyBy('type');

            // E5: a designação é única por nível — o ano do pacote (escola) é novo, sem conflito nem razão.
            $this->assertSame('new', $byType['academic_year']['status']);
            $this->assertArrayNotHasKey('reason', $byType['academic_year']);
            $this->assertSame('new', $byType['assessment_profile']['status']);
            $this->assertArrayNotHasKey('reason', $byType['assessment_profile']);

            app(WriteConfigurationImport::class)->handle($this->package(), ['academic_year', 'subject', 'assessment_profile']);

            // O ano do superior fica como estava; o da escola cria-se ao lado, com o perfil nele.
            $this->assertSame(2, AcademicYear::query()->count());
            $this->assertSame(EducationLevel::Higher, AcademicYear::query()->whereKey($higher->id)->sole()->education_level);
            $school = AcademicYear::query()->forSchool()->where('label', '2026/2027')->sole();
            $this->assertSame(1, AssessmentProfile::query()->where('academic_year_id', $school->id)->count());
            $this->assertSame(0, AssessmentProfile::query()->where('academic_year_id', $higher->id)->count());
        });
    }

    #[Test]
    public function a_package_subject_whose_code_belongs_to_a_higher_education_only_subject_is_a_conflict_and_never_linked(): void
    {
        [, $organization] = $this->personalAccount('Docente Teste A3 Disciplina');
        $higher = $this->year($organization, '2026/2027 · Instituto Fictício', EducationLevel::Higher);

        $this->inTenant($organization, function () use ($organization, $higher): void {
            $higherSubject = Subject::factory()->recycle($organization)->create(['name' => 'Matemática', 'code' => 'MAT']);
            SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $higher->id, 'subject_id' => $higherSubject->id, 'label' => 'UC Fictícia', 'grade_level' => null]);

            $byType = collect(app(BuildConfigurationImportPlan::class)->handle($this->package())['rows'])->keyBy('type');
            $this->assertSame('conflict', $byType['subject']['status']);
            $this->assertSame('conflict', $byType['assessment_profile']['status']);

            app(WriteConfigurationImport::class)->handle($this->package(), ['academic_year', 'subject', 'assessment_profile']);

            // O ano da escola cria-se; o perfil não se liga à disciplina do superior, nem se cria outra «MAT».
            $this->assertSame(0, AssessmentProfile::query()->where('subject_id', $higherSubject->id)->count());
            $this->assertSame(0, AssessmentProfile::query()->count());
            $this->assertSame(1, Subject::query()->where('code', 'MAT')->count());
        });
    }

    #[Test]
    public function a_package_subject_shared_with_the_school_is_still_reused(): void
    {
        [, $organization] = $this->personalAccount('Docente Teste A3 Disciplina Partilhada');
        $school = $this->year($organization, '2025/2026', EducationLevel::School, '2025-09-01', '2026-07-31');

        $this->inTenant($organization, function () use ($organization, $school): void {
            $subject = Subject::factory()->recycle($organization)->create(['name' => 'Matemática', 'code' => 'MAT']);
            SchoolClass::factory()->recycle($organization)->create(['academic_year_id' => $school->id, 'subject_id' => $subject->id, 'label' => 'Turma Fictícia']);

            $byType = collect(app(BuildConfigurationImportPlan::class)->handle($this->package())['rows'])->keyBy('type');
            $this->assertSame('existing', $byType['subject']['status']);

            app(WriteConfigurationImport::class)->handle($this->package(), ['academic_year', 'subject', 'assessment_profile']);
            $this->assertSame(1, AssessmentProfile::query()->where('subject_id', $subject->id)->count());
        });
    }

    #[Test]
    public function a_package_year_matches_only_school_years(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Teste A3 Pré-visualização');
        $this->subscribeOrganizationTo($organization, 'pro');
        $this->year($organization, '2026/2027', EducationLevel::School);

        $this->inTenant($organization, function (): void {
            $row = collect(app(BuildConfigurationImportPlan::class)->handle($this->package())['rows'])->firstWhere('type', 'academic_year');
            $this->assertSame('conflict', $row['status']); // diverge da escola (períodos), mas é o ano da ESCOLA que é comparado
            $this->assertArrayNotHasKey('reason', $row);
        });

        // Sentido do superior: só com um ano do superior homónimo, a pré-visualização mostra o ano como novo, sem razão.
        [$other, $otherOrganization] = $this->personalAccount('Docente Teste A3 Superior');
        $this->subscribeOrganizationTo($otherOrganization, 'pro');
        $this->year($otherOrganization, '2026/2027', EducationLevel::Higher);
        $this->actAs($other, $otherOrganization)->post('/configuracao/importar/preview', ['file' => $this->packageFile()])
            ->assertInertia(fn ($page) => $page->where('plan.rows.0.status', 'new')->missing('plan.rows.0.reason'));
        $this->assertNotNull($teacher);
    }

    #[Test]
    public function the_export_only_offers_and_packages_school_years(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Teste A3 Exportação');
        $this->subscribeOrganizationTo($organization, 'pro');
        $school = $this->year($organization, '2026/2027', EducationLevel::School);
        $higher = $this->year($organization, '2026/2027 · Instituto Fictício', EducationLevel::Higher);

        $this->actAs($teacher, $organization)->get('/configuracao/partilhar')->assertInertia(fn ($page) => $page
            ->has('options.academicYears', 1)
            ->where('options.academicYears.0.ulid', $school->ulid));

        $labels = $this->inTenant($organization, fn () => collect(app(GenerateConfigurationPackage::class)->handle(['academic_years' => [$school->ulid, $higher->ulid]])['payload']['academic_years'])->pluck('label')->all());
        $this->assertSame(['2026/2027'], $labels);
    }

    #[Test]
    public function the_first_higher_education_year_is_active_when_only_school_years_exist_and_the_next_is_draft(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Teste A3 Estado');
        $this->grantHigher($organization, $teacher);
        $this->year($organization, '2026/2027', EducationLevel::School);

        $this->actAs($teacher, $organization)->post('/superior/anos', ['label' => '2026/2027 · Instituto', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31'])->assertSessionHasNoErrors();
        $this->actAs($teacher, $organization)->post('/superior/anos', ['label' => '2027/2028 · Instituto', 'starts_on' => '2027-09-01', 'ends_on' => '2028-07-31'])->assertSessionHasNoErrors();

        $statuses = $this->inTenant($organization, fn () => AcademicYear::query()->forHigherEducation()->orderBy('starts_on')->pluck('status')->all());
        $this->assertSame([AcademicYearStatus::Active, AcademicYearStatus::Draft], $statuses);
    }

    #[Test]
    public function the_school_year_suggestion_ignores_higher_education_years(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Teste A3 Sugestão');
        $this->year($organization, '2026/2027 · Instituto', EducationLevel::Higher);

        // Só há anos do superior: o primeiro ano da escola nasce ativo.
        $this->actAs($teacher, $organization)->get('/academic-years/create')->assertInertia(fn ($page) => $page->where('suggestion.status', AcademicYearStatus::Active->value));
    }

    #[Test]
    public function an_enrolment_in_a_unit_does_not_enter_the_school_view_of_the_student(): void
    {
        $head = $this->plainUser('Responsável Teste A3');
        $viewer = $this->plainUser('Docente Teste A3 Leitor');
        $organization = $this->institution($head, [$viewer]);
        $schoolClass = $this->makeClass($organization, 'Turma Escolar A3');
        $higherYear = $this->year($organization, '2026/2027 · Instituto', EducationLevel::Higher, '2026-09-01', '2027-07-31');
        $unit = $this->inTenant($organization, fn () => SchoolClass::factory()->recycle($organization)->create([
            'academic_year_id' => $higherYear->id, 'subject_id' => Subject::factory()->recycle($organization)->create()->id, 'label' => 'Unidade A3', 'grade_level' => null,
        ]));
        $student = $this->enrolled($organization, $schoolClass, 'Estudante Teste A3');
        $this->inTenant($organization, fn () => Enrollment::factory()->recycle($organization)->create(['class_id' => $unit->id, 'student_id' => $student->id, 'status' => 'active']));

        $week = $this->inTenant($organization, fn () => app(StudentWeekSchedule::class)->week($student, $viewer, CarbonImmutable::parse('2026-10-15'), CarbonImmutable::parse('2026-10-15')));
        $hidden = collect($week['curricular']['hidden'])->pluck('label')->all();

        $this->assertSame(['Turma Escolar A3'], $hidden);
        $this->assertSame(1, $this->inTenant($organization, fn () => Enrollment::query()->inSchool()->where('student_id', $student->id)->count()));
        $this->assertSame(2, $this->inTenant($organization, fn () => Enrollment::query()->where('student_id', $student->id)->count()));
    }

    private function year(Organization $organization, string $label, EducationLevel $level, string $startsOn = '2026-09-01', string $endsOn = '2027-07-31'): AcademicYear
    {
        return $this->inTenant($organization, fn (): AcademicYear => AcademicYear::query()->where('label', $label)->first() ?? AcademicYear::factory()->recycle($organization)->create([
            'label' => $label, 'starts_on' => $startsOn, 'ends_on' => $endsOn, 'education_level' => $level,
        ]));
    }

    private function grantHigher(Organization $organization, User $operator): void
    {
        $operator->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($organization, $operator, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($organization);
        $operator->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();
    }

    private function packageFile(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('config.json', json_encode($this->package(), JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function package(): array
    {
        return [
            'kind' => 'lapis_configuration_package', 'schema_version' => 2, 'exported_at' => now()->toIso8601String(),
            'product' => ['name' => 'LAPIS', 'version' => 'test'], 'provenance' => ['note' => 'Informativo, nunca usado para autorizar escrita.', 'organization_name' => 'Origem'],
            'components' => ['academic_years', 'subjects', 'assessment_profiles'],
            'payload' => [
                'school_identity' => null,
                'academic_years' => [['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-15', 'status' => 'draft', 'country_code' => 'PT', 'region_code' => null, 'periods' => []]],
                'subjects' => [['name' => 'Matemática', 'code' => 'MAT']], 'scales' => [],
                'assessment_profiles' => [[
                    'academic_year_label' => '2026/2027', 'subject_code' => 'MAT', 'grade_levels' => ['7'], 'name' => 'Perfil MAT', 'description' => 'Estrutural', 'is_institutional_template' => false,
                    'scale_reference' => ['name' => 'Escala 1 a 5', 'kind' => 'level', 'system' => true],
                    'version' => ['domain_weight_mode' => 'must_total_100', 'period_result_mode' => 'weighted_domain_average', 'accumulated_mode' => null, 'absence_mode' => null, 'rounding_mode' => null, 'rounding_scale' => 0, 'rounding_stage' => 'final_only', 'minimum_rules' => []],
                    'domains' => [['subject_code' => 'MAT', 'code' => 'NUM', 'name' => 'Números', 'parent_code' => null, 'domain_sequence' => 1, 'is_active' => true, 'weight_percent' => '100.0000', 'sequence' => 1, 'expected_element_count' => null, 'minimum_element_count' => null]],
                ]],
            ],
        ];
    }
}
