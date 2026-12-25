<?php

namespace Tests\Feature\Demo;

use App\Models\AcademicYear;
use App\Models\AssessmentProfile;
use App\Models\EducationLevel;
use App\Models\Subject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Demo\Concerns\EnablesDemoClass;
use Tests\Feature\HigherEducation\Concerns\BuildsHigherEducationUnits;
use Tests\TestCase;

/**
 * «Usar este perfil como ponto de partida» (D13) e a separação entre regimes:
 * o destino é SEMPRE o da escola. Um POST forjado com o ano letivo ou a
 * disciplina de uma unidade curricular do Ensino Superior DA MESMA organização
 * é recusado (`forSchool()` em StoreProfileFromDemoRequest), e nada é criado.
 *
 * O superior é montado pelo mesmo percurso HTTP dos testes da #365
 * (BuildsHigherEducationUnits): ano do superior → unidade curricular.
 */
class DemoProfileFromDemoHigherEducationTest extends TestCase
{
    use BuildsHigherEducationUnits, EnablesDemoClass;
    use RefreshDatabase;

    /** @var array{year: int, subject: int} */
    private array $school;

    /** @var array{year: int, subject: int} */
    private array $higher;

    protected function setUp(): void
    {
        parent::setUp();

        // Uma conta com uma unidade curricular do superior (sem estudantes)…
        $this->higherUnit(0);
        $this->higher = [
            'year' => (int) $this->heClass->academic_year_id,
            'subject' => (int) $this->heClass->subject_id,
        ];

        // …e, na MESMA organização, um ano letivo e uma disciplina da escola.
        $this->school = $this->inTenant($this->heOrganization, fn (): array => [
            'year' => AcademicYear::factory()->recycle($this->heOrganization)->create(['label' => '2026/2027', 'education_level' => EducationLevel::School])->id,
            'subject' => Subject::factory()->recycle($this->heOrganization)->create(['name' => 'Português'])->id,
        ]);

        // Pré-condição: os ids do superior são mesmo do superior e da mesma organização.
        $this->inTenant($this->heOrganization, function (): void {
            $this->assertTrue(AcademicYear::query()->whereKey($this->higher['year'])->sole()->isHigherEducation());
            $this->assertFalse(Subject::query()->forSchool()->whereKey($this->higher['subject'])->exists());
            $this->assertTrue(Subject::query()->whereKey($this->higher['subject'])->exists());
        });
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides): array
    {
        return array_merge([
            'name' => 'Português – 7.º ano (ponto de partida)',
            'academic_year_id' => $this->school['year'],
            'subject_id' => $this->school['subject'],
            'grade_level' => '7.º',
            'confirmed' => true,
        ], $overrides);
    }

    private function profilesCount(): int
    {
        return AssessmentProfile::withoutGlobalScope('organization')->withTrashed()->count();
    }

    #[Test]
    public function a_forged_higher_education_academic_year_of_the_same_organization_is_refused(): void
    {
        $this->heAct()->post('/demonstracao/perfil', $this->payload(['academic_year_id' => $this->higher['year']]))
            ->assertSessionHasErrors('academic_year_id')
            ->assertSessionDoesntHaveErrors('subject_id');

        $this->assertSame(0, $this->profilesCount());
    }

    #[Test]
    public function a_forged_higher_education_subject_of_the_same_organization_is_refused(): void
    {
        $this->heAct()->post('/demonstracao/perfil', $this->payload(['subject_id' => $this->higher['subject']]))
            ->assertSessionHasErrors('subject_id')
            ->assertSessionDoesntHaveErrors('academic_year_id');

        $this->assertSame(0, $this->profilesCount());
    }

    #[Test]
    public function the_school_destination_of_the_same_account_still_works(): void
    {
        // O controlo: com o destino da escola, a mesma conta cria o rascunho.
        $this->heAct()->post('/demonstracao/perfil', $this->payload([]))->assertRedirect();

        $this->assertSame(1, $this->profilesCount());
        $profile = AssessmentProfile::withoutGlobalScope('organization')->sole();
        $this->assertSame($this->school['year'], $profile->academic_year_id);
        $this->assertSame($this->school['subject'], $profile->subject_id);
    }
}
