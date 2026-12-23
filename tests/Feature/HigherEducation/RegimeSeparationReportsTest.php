<?php

namespace Tests\Feature\HigherEducation;

use App\Models\AcademicYear;
use App\Models\EducationLevel;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\Reporting\Writing\ReportWritingAssistant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * Os relatórios são da escola: nenhuma rota sem `{class}` aceita o id de uma turma ou inscrição do
 * superior no corpo do pedido, e um relatório de um ano do superior (importado ou forjado) nunca se
 * lê, edita, finaliza nem reescreve com IA. Dados fictícios.
 */
class RegimeSeparationReportsTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private Organization $organization;

    private User $head;

    private User $teacher;

    private SchoolClass $schoolClass;

    private SchoolClass $unit;

    private Student $student;

    private Enrollment $schoolEnrollment;

    private Enrollment $unitEnrollment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Relatórios');
        $this->teacher = $this->plainUser('Docente Relatórios');
        $this->organization = $this->institution($this->head, [$this->teacher]);
        $this->schoolClass = $this->makeClass($this->organization, '8.º Relatórios', [$this->teacher->id => 'owner']);
        $this->unit = $this->inTenant($this->organization, function (): SchoolClass {
            $year = AcademicYear::factory()->recycle($this->organization)->create([
                'label' => '2026/2027 · Instituto Relatórios', 'starts_on' => '2026-09-01', 'ends_on' => '2027-07-31', 'education_level' => EducationLevel::Higher,
            ]);
            $unit = SchoolClass::factory()->recycle($this->organization)->create([
                'academic_year_id' => $year->id, 'subject_id' => Subject::factory()->recycle($this->organization)->create()->id, 'label' => 'UC Relatórios', 'grade_level' => null,
            ]);
            $unit->teachers()->attach($this->teacher->id, ['role' => 'owner']);

            return $unit;
        });
        $this->student = $this->enrolled($this->organization, $this->schoolClass, 'Estudante Fictício Relatórios', number: 2);
        $this->inTenant($this->organization, function (): void {
            $this->schoolEnrollment = Enrollment::query()->where('class_id', $this->schoolClass->id)->sole();
            $this->unitEnrollment = Enrollment::factory()->recycle($this->organization)->create(['class_id' => $this->unit->id, 'student_id' => $this->student->id, 'status' => 'active']);
        });
    }

    private function reportCount(): int
    {
        return $this->inTenant($this->organization, fn () => Report::query()->count());
    }

    /** @return array<string, array{string}> */
    public static function reportTypes(): array
    {
        return ['turma' => ['class'], 'aluno' => ['student'], 'passagem de testemunho' => ['class_handover']];
    }

    #[Test]
    #[DataProvider('reportTypes')]
    public function a_report_cannot_be_created_on_a_higher_education_unit(string $type): void
    {
        $payload = ['type' => $type, 'class_id' => $this->unit->id] + ($type === 'student' ? ['enrollment_id' => $this->unitEnrollment->id] : []);

        $this->actAs($this->teacher, $this->organization)->post('/reports', $payload)->assertSessionHasErrors('class_id');

        $this->assertSame(0, $this->reportCount());
    }

    #[Test]
    #[DataProvider('reportTypes')]
    public function the_same_report_is_still_created_on_the_school_class(string $type): void
    {
        $payload = ['type' => $type, 'class_id' => $this->schoolClass->id] + ($type === 'student' ? ['enrollment_id' => $this->schoolEnrollment->id] : []);

        $this->actAs($this->teacher, $this->organization)->post('/reports', $payload)->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(1, $this->reportCount());
    }

    #[Test]
    public function a_school_report_cannot_name_a_unit_enrolment(): void
    {
        $this->actAs($this->teacher, $this->organization)->post('/reports', ['type' => 'student', 'class_id' => $this->schoolClass->id, 'enrollment_id' => $this->unitEnrollment->id])
            ->assertSessionHasErrors('enrollment_id');

        $this->assertSame(0, $this->reportCount());
    }

    #[Test]
    public function an_existing_report_on_a_unit_is_neither_read_edited_listed_nor_rewritten(): void
    {
        $report = $this->inTenant($this->organization, function (): Report {
            $report = Report::factory()->recycle($this->organization)->create([
                'class_id' => $this->unit->id, 'created_by' => $this->teacher->id,
            ]);
            ReportSection::query()->create(['report_id' => $report->id, 'key' => 'overall_assessment', 'heading' => 'Apreciação global', 'position' => 1, 'included' => true, 'body' => 'Texto fictício.']);

            return $report;
        });
        $schoolReport = $this->inTenant($this->organization, fn () => Report::factory()->recycle($this->organization)->create(['class_id' => $this->schoolClass->id, 'created_by' => $this->teacher->id]));

        $this->assertTrue($this->inTenant($this->organization, fn () => $report->isHigherEducation()));
        $this->assertFalse($this->inTenant($this->organization, fn () => $schoolReport->isHigherEducation()));

        $this->inTenant($this->organization, function () use ($report, $schoolReport): void {
            $this->assertFalse(Gate::forUser($this->teacher)->allows('view', $report));
            $this->assertFalse(Gate::forUser($this->teacher)->allows('update', $report));
            $this->assertFalse(Gate::forUser($this->teacher)->allows('finalize', $report));
            $this->assertTrue(Gate::forUser($this->teacher)->allows('view', $schoolReport));

            foreach ($report->sections as $section) {
                $this->assertFalse(app(ReportWritingAssistant::class)->mayRewrite($report, $section));
            }
        });

        $this->actAs($this->teacher, $this->organization)->get("/reports/{$report->ulid}")->assertForbidden();
        $this->actAs($this->teacher, $this->organization)->get("/reports/{$schoolReport->ulid}")->assertOk();
        $this->actAs($this->teacher, $this->organization)->get('/reports')->assertInertia(fn ($page) => $page->has('reports', 1));
    }

    #[Test]
    public function routes_without_class_in_the_path_refuse_unit_ids_in_the_body(): void
    {
        $slot = $this->actAs($this->teacher, $this->organization)->post('/lesson-slots', ['class_id' => $this->unit->id]);
        $slot->getStatusCode() === 403 ? $this->addToAssertionCount(1) : $slot->assertSessionHasErrors('class_id');

        $this->actAs($this->teacher, $this->organization)->post("/classes/{$this->schoolClass->ulid}/participations", ['enrollment_id' => $this->unitEnrollment->id])
            ->assertSessionHasErrors('enrollment_id');
        $this->actAs($this->teacher, $this->organization)->post("/classes/{$this->schoolClass->ulid}/external-results", ['enrollment_id' => $this->unitEnrollment->id])
            ->assertSessionHasErrors('enrollment_id');
    }
}
