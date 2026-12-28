<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\LessonStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\Accompaniment\CollaborationMomentSchedule;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Collaboration\Concerns\BuildsPersonalCollaborationFixtures;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

/**
 * Pedidos HTTP (e o horário de colaboração) nos dois sentidos da separação entre regimes: a escola
 * nunca oferece uma unidade curricular, e a área do superior continua a servir a sua. Dados fictícios.
 */
class RegimeSeparationHttpTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsAccompanimentFixtures;
    use BuildsPersonalCollaborationFixtures;
    use RefreshDatabase;

    private function unit(Organization $organization, string $label, User $teacher, string $role = 'owner'): SchoolClass
    {
        return $this->inTenant($organization, function () use ($organization, $label, $teacher, $role): SchoolClass {
            $year = AcademicYear::query()->forHigherEducation()->where('label', '2026/2027 · Instituto HTTP')->first()
                ?? AcademicYear::factory()->recycle($organization)->create([
                    'label' => '2026/2027 · Instituto HTTP', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'education_level' => EducationLevel::Higher,
                ]);
            $unit = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id, 'subject_id' => Subject::factory()->recycle($organization)->create()->id, 'label' => $label, 'grade_level' => null,
            ]);
            $unit->teachers()->attach($teacher->id, ['role' => $role]);

            return $unit;
        });
    }

    private function enrollInUnit(Organization $organization, SchoolClass $unit, Student $student): void
    {
        $this->inTenant($organization, fn () => Enrollment::factory()->recycle($organization)->create(['class_id' => $unit->id, 'student_id' => $student->id, 'status' => 'active']));
    }

    /** @return array<string, mixed> */
    private function props(User $viewer, Organization $organization, string $uri): array
    {
        return AssertableInertia::fromTestResponse($this->actAs($viewer, $organization)->get($uri)->assertOk())->toArray()['props'];
    }

    private function grantHigher(Organization $organization, User $operator): void
    {
        $operator->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($organization, $operator, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($organization);
        $operator->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();
    }

    #[Test]
    public function the_accompanied_student_page_offers_only_school_classes_to_enrol_in_and_keeps_unit_measures_out(): void
    {
        $this->freezeToday();
        $head = $this->plainUser('Responsável HTTP');
        $professional = $this->plainUser('Profissional HTTP');
        $teacher = $this->plainUser('Docente HTTP');
        $organization = $this->institution($head, [$professional, $teacher]);

        $colleagueClass = $this->makeClass($organization, '7.º A HTTP', [$teacher->id => 'owner']);
        $writableClass = $this->makeClass($organization, '8.º C HTTP', [$professional->id => 'owner']);
        $writableUnit = $this->unit($organization, 'UC Escrita HTTP', $professional);
        $teacherUnit = $this->unit($organization, 'UC Colega HTTP', $teacher);
        $student = $this->enrolled($organization, $colleagueClass, 'Aluno Fictício HTTP', number: 3);
        $this->enrollInUnit($organization, $teacherUnit, $student);
        $this->measureFor($organization, $colleagueClass, $student, $teacher, ['title' => 'MEDIDA-ESCOLA-HTTP']);
        $this->measureFor($organization, $teacherUnit, $student, $teacher, ['title' => 'MEDIDA-UC-HTTP']);
        $this->accompany($organization, $student, $professional, $head);

        $props = $this->props($professional, $organization, "/acompanhamento/alunos/{$student->ulid}");

        // Sem a correção, a UC onde escreve (ainda sem o aluno) apareceria como opção de inscrição.
        $this->assertSame([$writableClass->ulid], array_column($props['enrollableClasses'], 'ulid'));
        $this->assertNotContains($writableUnit->ulid, array_column($props['enrollableClasses'], 'ulid'));

        // Medidas: só as da turma da escola; a da UC nunca entra na ficha escolar.
        $this->assertSame([$colleagueClass->ulid], array_column($props['classMeasures'], 'class_ulid'));
        $this->assertSame([$colleagueClass->ulid], array_column($props['measures'], 'class_ulid'));
        $this->assertSame(['7.º A HTTP'], array_column($props['classes'], 'label'));
    }

    #[Test]
    public function the_collaboration_picker_lists_only_school_classes(): void
    {
        $this->freezeToday();
        $head = $this->plainUser('Responsável Pedido');
        $teacher = $this->plainUser('Docente Pedido');
        $organization = $this->institution($head, [$teacher]);
        $schoolClass = $this->makeClass($organization, '9.º A Pedido', [$teacher->id => 'owner']);
        $unit = $this->unit($organization, 'UC Pedido', $teacher);
        $student = $this->enrolled($organization, $schoolClass, 'Aluno Fictício Pedido', number: 4);
        $this->enrollInUnit($organization, $unit, $student);
        $unitOnly = $this->enrolled($organization, $unit, 'Aluno Fictício Só UC', number: 4);

        $groups = $this->props($teacher, $organization, '/colaboracao/pedidos/novo')['groups'];
        $labels = array_column($groups, 'label');

        $this->assertCount(1, $groups);
        $this->assertStringContainsString('9.º A Pedido', $labels[0]);
        $this->assertSame([$student->ulid], array_column($groups[0]['students'], 'ulid'));
        $this->assertStringNotContainsString($unitOnly->ulid, json_encode($groups, JSON_THROW_ON_ERROR));

        // E o pedido a partir do aluno só da UC é recusado pela escola (404), como o aluno que não existe.
        $this->actAs($teacher, $organization)->get("/colaboracao/alunos/{$unitOnly->ulid}/pedidos/novo")->assertNotFound();
    }

    #[Test]
    public function the_personal_direct_request_proposes_only_school_students(): void
    {
        $this->enableCollaboration();
        $this->withoutVite();
        $pro = $this->proAccount('Professora Pro HTTP', 'pro-http@example.test');
        $mine = $this->personal($pro);
        $schoolClass = $this->makeClass($mine, '7.º B HTTP', [$pro->id => 'owner']);
        $unit = $this->unit($mine, 'UC Direta HTTP', $pro);
        $student = $this->enrolled($mine, $schoolClass, 'Ana Beatriz Fictícia', number: 3);
        $this->enrolled($mine, $unit, 'Rui Superior Fictício', number: 3);
        $this->enrollInUnit($mine, $unit, $student);

        $proposals = $this->props($pro, $mine, '/colaboracao/diretos/novo')['studentProposals'];

        $this->assertCount(1, $proposals);
        $this->assertStringContainsString('7.º B HTTP', $proposals[0]['label']);
        $this->assertStringNotContainsString('UC Direta HTTP', json_encode($proposals, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('Rui', json_encode($proposals, JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function the_collaboration_schedule_counts_school_lessons_only(): void
    {
        $this->freezeToday();
        $head = $this->plainUser('Responsável Horário');
        $teacher = $this->plainUser('Docente Horário');
        $organization = $this->institution($head, [$teacher]);
        $schoolClass = $this->makeClass($organization, '10.º A Horário', [$teacher->id => 'owner']);
        $unit = $this->unit($organization, 'UC Horário', $teacher);

        $this->inTenant($organization, function () use ($schoolClass, $unit, $teacher): void {
            foreach ([[$schoolClass, '2026-10-20 10:00:00', '2026-10-20 10:50:00'], [$unit, '2026-10-20 14:00:00', '2026-10-20 14:50:00']] as [$class, $start, $end]) {
                Lesson::create(['class_id' => $class->id, 'starts_at' => $start, 'ends_at' => $end, 'status' => LessonStatus::Preparation, 'created_by' => $teacher->id]);
            }
        });

        $busy = $this->inTenant($organization, fn () => app(CollaborationMomentSchedule::class)->busy($teacher, '2026-10-20', null, null));

        $this->assertSame(['10:00'], array_column($busy, 'starts_at'));
        $this->assertStringContainsString('10.º A Horário', $busy[0]['label']);
    }

    #[Test]
    public function the_higher_education_area_keeps_serving_its_own_units(): void
    {
        $this->freezeToday();
        $teacher = User::factory()->create(['name' => 'Docente UC HTTP']);
        $organization = $teacher->personalOrganization();
        $this->grantAccompaniment($organization);
        $this->grantHigher($organization, $teacher);
        $unit = $this->unit($organization, 'UC Própria HTTP', $teacher);
        $student = $this->unenrolled($organization, 'Estudante Fictício HTTP');
        $this->enrollInUnit($organization, $unit, $student);

        $this->actAs($teacher, $organization)->get('/superior')->assertOk();
        $this->actAs($teacher, $organization)->get("/superior/unidades/{$unit->ulid}")->assertOk();

        // E a escola não lhe abre a ficha escolar do aluno só por ter a UC.
        $this->actAs($teacher, $organization)->get("/acompanhamento/alunos/{$student->ulid}")->assertNotFound();
        $this->actAs($teacher, $organization)->get("/colaboracao/alunos/{$student->ulid}/pedidos/novo")->assertNotFound();
    }
}
