<?php

namespace Tests\Feature\HigherEducation;

use App\Models\AcademicYear;
use App\Models\Accompaniment;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\Organization;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\Subject;
use App\Models\User;
use App\Services\Accompaniment\AccompaniedMeasures;
use App\Services\Accompaniment\MeasureGoalLinks;
use App\Services\Reporting\Source\AccompanimentSynthesisSource;
use App\Services\Reporting\Source\StudentReportSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * Medidas, objetivos, sínteses e relatórios: a escola só conta turmas da escola (E4 / #382).
 * Dados fictícios; o mesmo aluno numa turma da escola e numa unidade curricular.
 */
class RegimeSeparationMeasuresTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private Organization $organization;

    private User $head;

    private User $schoolTeacher;

    private User $unitTeacher;

    private User $professional;

    private SchoolClass $schoolClass;

    private SchoolClass $unit;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Medidas');
        $this->schoolTeacher = $this->plainUser('Docente Escola Medidas');
        $this->unitTeacher = $this->plainUser('Docente UC Medidas');
        $this->professional = $this->plainUser('Profissional Medidas');
        $this->organization = $this->institution($this->head, [$this->schoolTeacher, $this->unitTeacher, $this->professional]);

        // A UC primeiro: o seu id de inscrição é o mais baixo (apanha o «primeiro» sem regime).
        $this->unit = $this->inTenant($this->organization, function (): SchoolClass {
            $year = AcademicYear::factory()->recycle($this->organization)->create([
                'label' => '2026/2027 · Instituto Medidas', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'education_level' => EducationLevel::Higher,
            ]);
            $unit = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->id, 'subject_id' => Subject::factory()->recycle($this->organization)->create()->id, 'label' => 'UC Medidas', 'grade_level' => null,
            ]);
            $unit->teachers()->attach($this->unitTeacher->id, ['role' => 'owner']);
            $unit->teachers()->attach($this->schoolTeacher->id, ['role' => 'owner']);

            return $unit;
        });
        $this->schoolClass = $this->makeClass($this->organization, '8.º Medidas', [$this->schoolTeacher->id => 'owner']);
        $this->student = $this->unenrolled($this->organization, 'Estudante Fictício Medidas');
        $this->inTenant($this->organization, function (): void {
            Enrollment::factory()->recycle($this->organization)->create(['class_id' => $this->unit->id, 'student_id' => $this->student->id, 'status' => 'active']);
            Enrollment::factory()->recycle($this->organization)->create(['class_id' => $this->schoolClass->id, 'student_id' => $this->student->id, 'status' => 'active']);
        });
    }

    /** @param  array<string, mixed>  $attributes */
    private function dueMeasure(SchoolClass $class, string $title, array $attributes = []): Intervention
    {
        return $this->measureFor($this->organization, $class, $this->student, $this->schoolTeacher, $attributes + ['title' => $title, 'expected_end_on' => '2026-10-01']);
    }

    #[Test]
    public function measures_needing_review_ignore_unit_enrolments(): void
    {
        $this->dueMeasure($this->schoolClass, 'REVER-ESCOLA');
        $this->dueMeasure($this->unit, 'REVER-UC');

        $rows = $this->inTenant($this->organization, fn () => app(AccompaniedMeasures::class)->needingReviewForStudents([$this->student->id], $this->schoolTeacher, Carbon::parse('2026-10-15'))[$this->student->id] ?? []);

        $this->assertCount(1, $rows);
        $this->assertSame($this->schoolClass->ulid, $rows[0]['class_ulid']);
        $this->assertTrue($rows[0]['teaches'] ?? true);
    }

    #[Test]
    public function the_goal_measure_links_list_no_unit_measure(): void
    {
        $this->accompany($this->organization, $this->student, $this->professional, $this->head);
        $school = $this->dueMeasure($this->schoolClass, 'LIGADA-ESCOLA', ['expected_end_on' => null]);
        $unit = $this->dueMeasure($this->unit, 'LIGADA-UC', ['expected_end_on' => null]);

        $rows = $this->inTenant($this->organization, function () use ($school, $unit): array {
            $goal = new StudentGoal;
            $goal->forceFill([
                'student_id' => $this->student->id, 'accompaniment_id' => Accompaniment::query()->sole()->id, 'created_by' => $this->professional->id,
                'area' => 'reading', 'description' => 'Objetivo fictício', 'strategies' => 'x', 'initial_situation' => 'x',
                'starts_on' => '2026-09-20', 'indicator_type' => 'narrative', 'status' => 'in_progress', 'share_with_class_teachers' => true,
            ])->save();
            $goal->measures()->attach([$school->id, $unit->id]);

            return app(MeasureGoalLinks::class)->measuresFor($goal->refresh(), $this->professional);
        });

        $this->assertSame([$school->ulid], array_column($rows, 'ulid'));
    }

    #[Test]
    public function the_synthesis_gathers_only_school_measures(): void
    {
        $this->accompany($this->organization, $this->student, $this->professional, $this->head);
        $school = $this->dueMeasure($this->schoolClass, 'SINTESE-ESCOLA', ['expected_end_on' => null]);
        $this->dueMeasure($this->unit, 'SINTESE-UC', ['expected_end_on' => null]);

        $result = $this->inTenant($this->organization, function (): array {
            $method = new ReflectionMethod(AccompanimentSynthesisSource::class, 'measures');

            return $method->invoke(app(AccompanimentSynthesisSource::class), $this->student, $this->professional, $this->organization, '2026-09-01', '2026-12-31');
        });

        $this->assertSame([$school->ulid], array_column($result['rows'], 'ulid'));
    }

    #[Test]
    public function a_student_report_on_a_unit_never_reads_exceptions_as_if_the_author_taught_a_school_class(): void
    {
        $measure = $this->dueMeasure($this->unit, 'RELATORIO-UC', ['expected_end_on' => null, 'available_for_reports' => true]);
        $report = $this->inTenant($this->organization, function (): Report {
            $enrollment = Enrollment::query()->where('class_id', $this->unit->id)->where('student_id', $this->student->id)->sole();

            return Report::factory()->recycle($this->organization)->student()->create([
                'class_id' => $this->unit->id, 'enrollment_id' => $enrollment->id, 'created_by' => $this->unitTeacher->id,
                'starts_on' => '2026-09-01', 'ends_on' => '2026-12-31',
            ]);
        });

        $facts = $this->inTenant($this->organization, fn () => (new ReflectionMethod(StudentReportSource::class, 'measureFacts'))->invoke(app(StudentReportSource::class), $report));

        $this->assertNotEmpty($facts);
        $this->assertTrue($facts[0]['exceptions_withheld'], 'A UC não é turma da escola: não conta como «leciona».');
        $this->assertSame('RELATORIO-UC', $measure->title);
    }

    #[Test]
    public function the_notebook_and_profile_go_back_to_the_school_class_not_the_unit(): void
    {
        $this->actAs($this->schoolTeacher, $this->organization);
        $enrollment = $this->inTenant($this->organization, fn () => Enrollment::query()->where('class_id', $this->schoolClass->id)->where('student_id', $this->student->id)->sole());
        $expected = "/classes/{$this->schoolClass->ulid}/evolucao/{$enrollment->ulid}";

        foreach (['caderneta', 'perfil'] as $page) {
            $response = $this->actAs($this->schoolTeacher, $this->organization)->get("/acompanhamento/alunos/{$this->student->ulid}/{$page}");

            if ($response->getStatusCode() === 404 || $response->getStatusCode() === 403) {
                $this->fail("O docente da escola devia abrir /{$page} (estado {$response->getStatusCode()}).");
            }

            $this->assertSame($expected, AssertableInertia::fromTestResponse($response)->toArray()['props']['backHref']);
        }
    }

    #[Test]
    public function only_school_teachers_can_be_named_responsible_for_a_school_measure(): void
    {
        $this->accompany($this->organization, $this->student, $this->professional, $this->head);
        $props = AssertableInertia::fromTestResponse(
            $this->actAs($this->professional, $this->organization)->get("/acompanhamento/alunos/{$this->student->ulid}/medidas")->assertOk(),
        )->toArray()['props'];

        $names = array_column($props['anchor']['professionals'], 'name');
        $this->assertContains('Docente Escola Medidas', $names);
        $this->assertNotContains('Docente UC Medidas', $names);
    }
}
