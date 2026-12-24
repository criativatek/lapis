<?php

namespace Tests\Feature\HigherEducation;

use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\Classes\ClassSubstitutions;
use App\Services\Classes\ReusableStudents;
use App\Services\Students\PossibleStudents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * E4b: caracterização da separação entre regimes em PossibleStudents, ReusableStudents,
 * SchoolClassPolicy e ClassSubstitutions (ReportPolicy é por turma do relatório, sem mistura).
 * Dados fictícios; nomes e números coincidentes de propósito.
 */
class RegimeSeparationE4bCharacterizationTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    /** @return array{Organization, User, User, SchoolClass, SchoolClass, Student, Student} organização, docente escola, docente UC, turma, UC, aluno partilhado, aluno só da UC */
    private function scenario(): array
    {
        $head = $this->plainUser('Responsável E4b');
        $schoolTeacher = $this->plainUser('Docente Escola E4b');
        $unitTeacher = $this->plainUser('Docente UC E4b');
        $organization = $this->institution($head, [$schoolTeacher, $unitTeacher]);

        $schoolClass = $this->makeClass($organization, 'Turma E4b', [$schoolTeacher->id => 'owner']);
        $unit = $this->inTenant($organization, function () use ($organization, $unitTeacher): SchoolClass {
            $year = AcademicYear::factory()->recycle($organization)->create([
                'label' => '2026/2027 · Instituto E4b', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'education_level' => EducationLevel::Higher,
            ]);
            $unit = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $year->id, 'subject_id' => Subject::factory()->recycle($organization)->create()->id, 'label' => 'UC E4b', 'grade_level' => null,
            ]);
            $unit->teachers()->attach($unitTeacher->id, ['role' => 'owner']);

            return $unit;
        });

        $shared = $this->enrolled($organization, $schoolClass, 'Estudante Coincidente', number: 5);
        $unitOnly = $this->enrolled($organization, $unit, 'Estudante Coincidente Superior', number: 5);
        $this->inTenant($organization, fn () => Enrollment::factory()->recycle($organization)->create(['class_id' => $unit->id, 'student_id' => $shared->id, 'status' => 'active', 'class_number' => 5]));

        return [$organization, $schoolTeacher, $unitTeacher, $schoolClass, $unit, $shared, $unitOnly];
    }

    #[Test]
    public function possible_students_reach_only_school_enrolments(): void
    {
        [$organization, $schoolTeacher, $unitTeacher, , , $shared, $unitOnly] = $this->scenario();

        $this->inTenant($organization, function () use ($schoolTeacher, $unitTeacher, $shared, $unitOnly): void {
            $service = app(PossibleStudents::class);

            $schoolUlids = array_column($service->search($schoolTeacher, 'Coincidente'), 'ulid');
            $this->assertSame([$shared->ulid], $schoolUlids);
            $this->assertNull($service->find($schoolTeacher, $unitOnly->ulid));

            $this->assertSame([], $service->search($unitTeacher, 'Coincidente'));
            $this->assertNull($service->find($unitTeacher, $shared->ulid));
            $this->assertNull($service->find($unitTeacher, $unitOnly->ulid));
        });
    }

    #[Test]
    public function reusable_students_ignore_unit_enrolments_and_other_organizations(): void
    {
        [$organization, $schoolTeacher, $unitTeacher, $schoolClass, $unit, $shared, $unitOnly] = $this->scenario();
        $support = $this->inTenant($organization, function () use ($organization, $schoolClass, $schoolTeacher, $unitTeacher): SchoolClass {
            $support = SchoolClass::factory()->recycle($organization)->create([
                'academic_year_id' => $schoolClass->academic_year_id, 'subject_id' => $schoolClass->subject_id, 'label' => 'Apoio E4b', 'is_support_class' => true,
            ]);
            $support->teachers()->attach([$schoolTeacher->id => ['role' => 'owner'], $unitTeacher->id => ['role' => 'owner']]);

            return $support;
        });

        $this->inTenant($organization, function () use ($support, $schoolTeacher, $unitTeacher, $shared, $unitOnly, $unit): void {
            $service = app(ReusableStudents::class);

            $found = $service->search($support, $schoolTeacher, 'Coincidente');
            $this->assertSame([$shared->ulid], array_column($found, 'ulid'));
            $this->assertSame(['Turma E4b'], array_column($found[0]['origins'], 'label')); // a UC nunca é origem
            $this->assertNull($service->find($support, $schoolTeacher, $unitOnly->ulid));

            // Quem só lecionaria a UC não vê o aluno pela UC.
            $this->assertSame([], $service->search($support, $unitTeacher, 'Coincidente'));
            $this->assertSame([], $service->originsFor($support, $unitTeacher, [$shared->id, $unitOnly->id]));
            $this->assertFalse($unit->is($support));
        });

        // Outra organização com os mesmos nomes e números: nada atravessa.
        [$otherOrganization, $otherSchoolTeacher, , , , $otherShared] = $this->scenario();
        $this->assertNotSame($shared->ulid, $otherShared->ulid);
        $this->inTenant($otherOrganization, function () use ($otherSchoolTeacher, $shared): void {
            $this->assertNull(app(PossibleStudents::class)->find($otherSchoolTeacher, $shared->ulid));
        });
    }

    #[Test]
    public function school_class_policy_and_substitution_teams_stay_per_class(): void
    {
        [$organization, $schoolTeacher, $unitTeacher, $schoolClass, $unit] = $this->scenario();

        $this->assertTrue(Gate::forUser($schoolTeacher)->allows('view', $schoolClass));
        $this->assertFalse(Gate::forUser($schoolTeacher)->allows('view', $unit));
        $this->assertTrue(Gate::forUser($unitTeacher)->allows('view', $unit));
        $this->assertFalse(Gate::forUser($unitTeacher)->allows('view', $schoolClass));

        $teams = $this->inTenant($organization, fn () => app(ClassSubstitutions::class)->teamsOf([$schoolClass->id]));
        $this->assertSame([$schoolTeacher->id], array_column($teams[$schoolClass->id] ?? [], 'id')); // a equipa da UC não entra na da turma
        $this->assertNotContains($unitTeacher->id, array_column($teams[$schoolClass->id] ?? [], 'id'));
        $this->assertSame([$schoolTeacher->id], $this->inTenant($organization, fn () => $schoolClass->teachers()->pluck('users.id')->map(fn ($id): int => (int) $id)->all()));
    }
}
