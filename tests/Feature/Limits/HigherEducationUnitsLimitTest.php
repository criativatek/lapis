<?php

namespace Tests\Feature\Limits;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Services\StudentEnrollmentService;
use App\Support\Entitlements\Entitlements;
use App\Support\Limits\LimitKey;
use App\Support\Limits\Limits;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\PublishesPlanVersions;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

/**
 * Decisão específica do piloto do Ensino Superior (23/12), não comercial: as unidades
 * curriculares não consomem o limite de turmas da escola. Não altera planos nem preços.
 * O mesmo para os alunos (26/12, C01-S): os estudantes do superior não consomem os 300.
 *
 * A Base pessoal admite 8 turmas ativas (ActiveClassesLimitTest).
 */
class HigherEducationUnitsLimitTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use PublishesPlanVersions, RefreshDatabase;

    private User $user;

    private AcademicYear $higherYear;

    private AcademicYear $schoolYear;

    private Subject $subject;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['name' => 'Docente Fictícia Limite']);
        $organization = $this->user->personalOrganization();

        $this->user->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($organization, $this->user, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($organization);
        $this->user->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();

        app(CurrentOrganization::class)->runFor($organization, function () use ($organization): void {
            $this->schoolYear = AcademicYear::factory()->recycle($organization)->create(['label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30']);
            $this->higherYear = AcademicYear::factory()->recycle($organization)->create([
                'label' => '2026/2027 Superior', 'education_level' => EducationLevel::Higher,
                'institution_name' => 'Instituição Fictícia', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31',
            ]);
            $this->subject = Subject::factory()->recycle($organization)->create();
            // A escola no limite: 8 turmas ativas.
            SchoolClass::factory()->recycle($organization)->count(8)->create(['status' => 'active', 'academic_year_id' => $this->schoolYear->id]);
        });
    }

    #[Test]
    public function at_the_school_limit_a_higher_education_unit_can_still_be_created_and_does_not_count(): void
    {
        $this->assertSame(8, $this->usage());

        $this->actingAs($this->user)
            ->post('/superior/unidades', ['academic_year' => $this->higherYear->ulid, 'name' => 'Unidade Fictícia', 'code' => 'UF01', 'label' => 'Turma Fictícia'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();
        $this->actingAs($this->user)
            ->post('/superior/unidades', ['academic_year' => $this->higherYear->ulid, 'name' => 'Unidade Fictícia Dois', 'code' => 'UF02', 'label' => 'Turma Fictícia'])
            ->assertSessionHasNoErrors();

        $this->assertSame(2, SchoolClass::withoutGlobalScope('organization')->where('academic_year_id', $this->higherYear->id)->count());
        // As unidades não entram na contagem: a escola continua com 8.
        $this->assertSame(8, $this->usage());
    }

    #[Test]
    public function higher_education_units_never_count_even_when_active(): void
    {
        $organization = $this->user->personalOrganization();
        app(CurrentOrganization::class)->runFor($organization, fn () => SchoolClass::factory()->recycle($organization)->count(3)->create([
            'status' => 'active', 'academic_year_id' => $this->higherYear->id,
        ]));

        $this->assertSame(8, $this->usage());
        $this->assertSame(8, SchoolClass::withoutGlobalScope('organization')->where('organization_id', $organization->id)->countingTowardsLimit()->count());
    }

    #[Test]
    public function a_school_class_at_the_limit_is_still_refused(): void
    {
        $organization = $this->user->personalOrganization();
        // Unidades do superior a mais não mudam nada para a escola.
        app(CurrentOrganization::class)->runFor($organization, fn () => SchoolClass::factory()->recycle($organization)->count(2)->create([
            'status' => 'active', 'academic_year_id' => $this->higherYear->id,
        ]));

        $this->actingAs($this->user)->post('/classes', [
            'label' => '7.º Z',
            'academic_year_id' => $this->schoolYear->id,
            'subject_id' => $this->subject->id,
        ])->assertRedirect()->assertSessionHasErrors('limit');

        $this->assertSame(8, $this->usage());
    }

    #[Test]
    public function higher_education_students_neither_count_nor_are_blocked_by_the_student_limit(): void
    {
        $organization = $this->user->personalOrganization();
        $this->contractNewLimitsFor($organization, 'base', ['active_students' => 1]);

        app(CurrentOrganization::class)->runFor($organization, function () use ($organization): void {
            $service = app(StudentEnrollmentService::class);
            $schoolClass = SchoolClass::query()->where('academic_year_id', $this->schoolYear->id)->firstOrFail();
            $unit = SchoolClass::factory()->recycle($organization)->create(['status' => 'active', 'academic_year_id' => $this->higherYear->id]);

            $service->enrollNew($schoolClass, ['name' => 'Aluno Fictício da Escola']);
            $higher = $service->enrollNew($unit, ['name' => 'Estudante Fictício Um']);
            $service->enrollNew($unit, ['name' => 'Estudante Fictício Dois']);

            $this->assertSame(1, $this->studentUsage());

            // Passar um estudante do superior para uma turma da escola já conta, e é recusado.
            $this->expectException(ValidationException::class);
            $service->enrollExisting($schoolClass, $higher->student);
        });
    }

    private function studentUsage(): int
    {
        return app(Limits::class)->usageFor($this->user->personalOrganization()->fresh(), LimitKey::ActiveStudents);
    }

    private function usage(): int
    {
        return app(Limits::class)->usageFor($this->user->personalOrganization()->fresh(), LimitKey::ActiveClasses);
    }
}
