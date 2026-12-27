<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\HigherEducationRegime;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

class HigherEducationWorkflowTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    #[Test]
    public function a_teacher_completes_the_year_unit_template_students_scores_and_results_path(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Teste Superior');
        $this->grant($organization, $teacher);

        $this->actAs($teacher, $organization)->post('/superior/anos', ['label' => '2026/2027 Superior', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Instituição Fictícia'])->assertSessionHasNoErrors()->assertRedirect();
        $year = $this->inTenant($organization, fn () => AcademicYear::query()->where('education_level', EducationLevel::Higher)->sole());
        $this->actAs($teacher, $organization)->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Unidade Fictícia', 'code' => 'UF01', 'label' => 'Turma Teste'])->assertSessionHasNoErrors()->assertRedirect();
        $class = $this->inTenant($organization, fn () => SchoolClass::query()->where('academic_year_id', $year->id)->sole());
        $this->actAs($teacher, $organization)->post("/superior/unidades/{$class->ulid}/regime/modelo", ['template' => 'two_exams_minimums_improvement'])->assertSessionHasNoErrors()->assertRedirect();
        foreach (['Estudante Teste A', 'Estudante Teste B'] as $index => $name) {
            $this->actAs($teacher, $organization)->post("/superior/unidades/{$class->ulid}/estudantes", ['name' => $name, 'number' => 'T0'.($index + 1)])->assertSessionHasNoErrors()->assertRedirect();
        }
        [$first, $second] = $this->inTenant($organization, fn () => $class->enrollments()->orderBy('id')->get()->all());
        $components = $this->inTenant($organization, fn () => HigherEducationRegime::query()->where('class_id', $class->id)->sole()->components()->get());
        $scores = [];
        foreach ([$first, $second] as $studentIndex => $enrollment) {
            foreach ($components as $component) {
                $scores[] = ['enrollment' => $enrollment->ulid, 'component' => $component->ulid, 'score' => $studentIndex === 0 ? '10.00' : '9.00', 'status' => 'recorded', 'portfolio_points' => null];
            }
        }
        $this->actAs($teacher, $organization)->put("/superior/unidades/{$class->ulid}/classificacoes", ['scores' => $scores, 'improvements' => [['enrollment' => $second->ulid, 'value' => '0.50', 'justification' => 'Melhoria fictícia']]])->assertSessionHasNoErrors()->assertRedirect();
        $this->actAs($teacher, $organization)->get("/superior/unidades/{$class->ulid}")->assertOk()->assertInertia(fn ($page) => $page->component('higher-education/Unit')->where('hasRecords', true)->has('students', 2)->has('results', 2)->where('results.0.periodic_state', 'approved')->where('results.0.periodic_final', 10)->where('results.1.adjusted', '9.50')->where('results.1.periodic_final', 10));
    }

    #[Test]
    public function creating_the_same_unit_twice_is_refused_next_to_the_field_and_creates_nothing(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Teste Repetição');
        $this->grant($organization, $teacher);
        $this->actAs($teacher, $organization)->post('/superior/anos', ['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31'])->assertSessionHasNoErrors();
        $year = $this->inTenant($organization, fn () => AcademicYear::query()->where('education_level', EducationLevel::Higher)->sole());
        $unit = ['academic_year' => $year->ulid, 'name' => 'Unidade Fictícia', 'code' => 'UF01', 'label' => '1.º semestre'];

        $this->actAs($teacher, $organization)->post('/superior/unidades', $unit)->assertSessionHasNoErrors();
        $this->actAs($teacher, $organization)->post('/superior/unidades', $unit)->assertSessionHasErrors('label');

        // O mesmo código noutras maiúsculas é a mesma unidade (a collation do MySQL não as distingue).
        $this->actAs($teacher, $organization)->post('/superior/unidades', [...$unit, 'code' => ' uf01 '])->assertSessionHasErrors('label');

        // Nem com acentos (a mesma collation também os ignora).
        $this->actAs($teacher, $organization)->post('/superior/unidades', [...$unit, 'code' => 'ÚF01'])->assertSessionHasErrors('label');

        // Sem código escrito, o mesmo nome e a mesma edição também são a mesma unidade.
        $this->actAs($teacher, $organization)->post('/superior/unidades', [...$unit, 'code' => null, 'name' => '  unidade fictícia '])->assertSessionHasErrors('label');

        $this->assertSame(1, $this->inTenant($organization, fn () => SchoolClass::query()->count()));
        $this->assertSame(1, $this->inTenant($organization, fn () => Subject::query()->count()));

        // Outra organização com a mesma unidade não é uma repetição.
        [$other, $otherOrganization] = $this->personalAccount('Docente Teste Outra Conta');
        $this->grant($otherOrganization, $other);
        $this->actAs($other, $otherOrganization)->post('/superior/anos', ['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31'])->assertSessionHasNoErrors();
        $otherYear = $this->inTenant($otherOrganization, fn () => AcademicYear::query()->where('education_level', EducationLevel::Higher)->sole());

        foreach ([['code' => 'UF01'], ['code' => null, 'label' => '2.º semestre']] as $change) {
            $this->actAs($other, $otherOrganization)->post('/superior/unidades', [...$unit, ...$change, 'academic_year' => $otherYear->ulid])->assertSessionHasNoErrors();
        }

        $this->assertSame(2, $this->inTenant($otherOrganization, fn () => SchoolClass::query()->count()));
    }

    #[Test]
    public function school_classes_are_not_higher_education_and_non_teachers_cannot_read_units(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Teste Segurança');
        $this->grant($organization, $teacher);
        $schoolClass = $this->makeClass($organization, 'Turma Escolar Fictícia', [$teacher->id => 'owner']);
        $this->actAs($teacher, $organization)->get("/superior/unidades/{$schoolClass->ulid}")->assertNotFound();
        $higherYear = $this->inTenant($organization, fn () => AcademicYear::factory()->create(['education_level' => EducationLevel::Higher, 'organization_id' => $organization->id]));
        $higherClass = $this->makeClass($organization, 'Turma Superior Fictícia', [$teacher->id => 'owner']);
        $this->inTenant($organization, fn () => $higherClass->update(['academic_year_id' => $higherYear->id]));
        $outsider = User::factory()->create(['name' => 'Docente Teste Exterior']);
        $organization->members()->attach($outsider, ['joined_at' => now()]);
        $this->acceptHigherEducationConditions($organization);
        $this->actAs($outsider, $organization)->get("/superior/unidades/{$higherClass->ulid}")->assertForbidden();
        // E também não escreve: nem estudantes, nem regime, nem classificações.
        $this->actAs($outsider, $organization)->post("/superior/unidades/{$higherClass->ulid}/estudantes", ['name' => 'Estudante Intruso'])->assertForbidden();
        $this->actAs($outsider, $organization)->post("/superior/unidades/{$higherClass->ulid}/regime/modelo")->assertForbidden();
        $this->actAs($outsider, $organization)->put("/superior/unidades/{$higherClass->ulid}/classificacoes", ['scores' => [], 'improvements' => []])->assertForbidden();
    }

    #[Test]
    public function a_regime_with_a_weight_that_is_not_a_number_or_that_does_not_add_up_is_refused_with_a_message(): void
    {
        [$teacher, $organization] = $this->personalAccount('Docente Teste Regime');
        $this->grant($organization, $teacher);
        $this->actAs($teacher, $organization)->post('/superior/anos', ['label' => '2026/2027 Superior', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31']);
        $year = $this->inTenant($organization, fn () => AcademicYear::query()->where('education_level', EducationLevel::Higher)->sole());
        $this->actAs($teacher, $organization)->post('/superior/unidades', ['academic_year' => $year->ulid, 'name' => 'Unidade Fictícia', 'label' => 'Turma Teste']);
        $class = $this->inTenant($organization, fn () => SchoolClass::query()->where('academic_year_id', $year->id)->sole());
        $regime = fn (string $first, string $second): array => ['global_minimum' => '9.50', 'improvement_max' => '1.50', 'exam_minimum' => '9.50', 'exam_max_score' => '20.00', 'portfolio_cap' => '5.00', 'criteria' => [], 'components' => [
            ['label' => 'PE1', 'weight' => $first, 'minimum_value' => '8.00', 'minimum_base' => '20.00', 'max_score' => '20.00', 'allows_portfolio' => false],
            ['label' => 'PE2', 'weight' => $second, 'minimum_value' => '8.00', 'minimum_base' => '20.00', 'max_score' => '20.00', 'allows_portfolio' => false],
        ]];

        $this->actAs($teacher, $organization)->put("/superior/unidades/{$class->ulid}/regime", $regime('abc', '50.00'))->assertSessionHasErrors('components.0.weight');
        $this->actAs($teacher, $organization)->put("/superior/unidades/{$class->ulid}/regime", $regime('60.00', '50.00'))->assertSessionHasErrors('components');
        $this->actAs($teacher, $organization)->put("/superior/unidades/{$class->ulid}/regime", $regime('60.00', '40.00'))->assertSessionHasNoErrors();
    }

    private function grant($organization, User $operator): void
    {
        $operator->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($organization, $operator, ['higher_education'], 90, 'Piloto fictício');
        $this->acceptHigherEducationConditions($organization);
        $operator->forceFill(['is_platform_admin' => false])->save();
        app(Entitlements::class)->flush();
    }
}
