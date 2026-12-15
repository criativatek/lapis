<?php

namespace Tests\Feature\Interventions;

use App\Actions\Interventions\CreateIntervention;
use App\Models\Enrollment;
use App\Models\Intervention;
use App\Models\InterventionDescriptionSource;
use App\Models\InterventionDomainRelation;
use App\Models\InterventionStatus;
use App\Models\InterventionTargetType;
use App\Models\InterventionType;
use App\Models\Report;
use App\Models\SchoolClass;
use App\Models\SupportMeasureCode;
use App\Models\User;
use App\Services\Assessment\Progress\BuildStudentFactualAlerts;
use App\Services\Assessment\Progress\BuildStudentProgress;
use App\Services\Progress\Ai\FollowupContext;
use App\Services\Reporting\Source\ClassReportSource;
use App\Services\Reporting\Source\StudentReportSource;
use App\Support\Interventions\ActiveSupportMeasures;
use App\Support\Interventions\MeasuresReachingEnrollment;
use App\Support\Tenancy\CurrentOrganization;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\TestCase;

/**
 * «Que medidas chegam a esta inscrição?» tem UMA resposta
 * (MeasuresReachingEnrollment), e todos os leitores a usam. O defeito que isto
 * guarda: uma medida de GRUPO tem `enrollment_id` nulo, e lê-la como «turma
 * inteira» fazia-a aparecer a alunos que não pertencem ao grupo.
 *
 * A turma é a «7.º A» da demonstração (seis alunos). Os participantes do grupo
 * são os alunos 1 e 2; o aluno 3 é o que não pertence ao grupo.
 */
class MeasureReachTest extends TestCase
{
    use RefreshDatabase;

    private User $teacher;

    private SchoolClass $class;

    /** @var list<int> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        // O relógio acerta-se ANTES de criar os dados (senão ficam no futuro do relógio do teste).
        $this->travelTo(Carbon::parse('2026-10-19 18:30:00'));

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);

        // O relógio antes de criar dados (CI em MySQL).

        $this->class = $this->tenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
        $this->ids = $this->tenant(fn (): array => $this->class->enrollments()->orderBy('class_number')->pluck('id')->map(fn ($id): int => (int) $id)->all());
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function tenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->teacher->personalOrganization(), $callback);
    }

    /**
     * @param  list<int>  $enrollmentIds
     * @param  array<string, mixed>  $attributes
     */
    private function measure(array $enrollmentIds, array $attributes = [], InterventionType $type = InterventionType::TutorialSupport): Intervention
    {
        $target = match (true) {
            $enrollmentIds === [] => InterventionTargetType::SchoolClass,
            count($enrollmentIds) === 1 => InterventionTargetType::Student,
            default => InterventionTargetType::Group,
        };

        return $this->tenant(fn (): Intervention => app(CreateIntervention::class)->create(
            class: $this->class,
            attributes: array_merge([
                'enrollment_id' => count($enrollmentIds) === 1 ? $enrollmentIds[0] : null,
                'target_type' => $target,
                'intervention_type' => $type,
                'intervention_type_label' => $type->label(),
                'domain_relation' => InterventionDomainRelation::None,
                'title' => $type->label(),
                'description_source' => InterventionDescriptionSource::Manual,
                'status' => InterventionStatus::InProgress,
                'started_on' => '2026-10-01',
                'available_for_reports' => true,
                'include_in_report' => true,
            ], $attributes),
            supportMeasures: [],
            participantIds: $enrollmentIds,
            createdBy: $this->teacher,
        ));
    }

    /**
     * @return list<string>
     */
    private function reachingTitles(int $enrollmentId): array
    {
        return $this->tenant(fn (): array => Intervention::query()
            ->forClass($this->class->id)
            ->forEnrollment($enrollmentId)
            ->orderBy('id')
            ->pluck('title')
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function reportFacts(int $enrollmentId): array
    {
        $report = new Report;
        $report->enrollment_id = $enrollmentId;
        $report->academic_period_id = null;

        $method = new ReflectionMethod(StudentReportSource::class, 'interventionFacts');

        return $this->tenant(fn (): array => $method->invoke(app(StudentReportSource::class), $report, $this->class));
    }

    /**
     * @return array<string, mixed>
     */
    private function progress(int $enrollmentId): array
    {
        return $this->tenant(function () use ($enrollmentId): array {
            $enrollment = Enrollment::findOrFail($enrollmentId);

            return app(BuildStudentProgress::class)->for($this->class, $enrollment)['interventions'];
        });
    }

    #[Test]
    public function the_shared_reader_applies_individual_group_and_class_rules(): void
    {
        [$one, $two, $three] = $this->ids;

        $this->measure([$one], ['title' => 'Individual do 1']);
        $this->measure([$one, $two], ['title' => 'Grupo 1 e 2']);
        $this->measure([], ['title' => 'Turma inteira']);

        $this->assertSame(['Individual do 1', 'Grupo 1 e 2', 'Turma inteira'], $this->reachingTitles($one));
        $this->assertSame(['Grupo 1 e 2', 'Turma inteira'], $this->reachingTitles($two));
        $this->assertSame(['Turma inteira'], $this->reachingTitles($three));
    }

    #[Test]
    public function the_in_memory_form_gives_the_same_answer_as_the_query(): void
    {
        [$one, $two, $three] = $this->ids;
        $group = $this->measure([$one, $two], ['title' => 'Grupo']);
        $classWide = $this->measure([], ['title' => 'Turma']);

        $this->tenant(function () use ($group, $classWide, $one, $three): void {
            $group->load('participants');
            $classWide->load('participants');

            $this->assertTrue(MeasuresReachingEnrollment::reaches($group, $one));
            $this->assertFalse(MeasuresReachingEnrollment::reaches($group, $three));
            $this->assertTrue(MeasuresReachingEnrollment::reaches($classWide, $three));
            $this->assertSame([], MeasuresReachingEnrollment::participantIds($classWide));
        });
    }

    #[Test]
    public function a_legacy_individual_row_without_a_pivot_still_reaches_its_student(): void
    {
        [$one, $two] = $this->ids;
        $legacy = $this->measure([$one], ['title' => 'Antiga']);
        $this->tenant(fn () => $legacy->participants()->sync([]));

        $this->assertSame(['Antiga'], $this->reachingTitles($one));
        $this->assertSame([], $this->reachingTitles($two));
    }

    #[Test]
    public function a_group_measure_does_not_reach_the_individual_report_of_a_student_outside_the_group(): void
    {
        [$one, $two, $three] = $this->ids;

        $this->measure([$one, $two], ['title' => 'Grupo']);
        $this->measure([], ['title' => 'Turma']);

        $outsider = $this->reportFacts($three);
        $this->assertSame(0, $outsider['total']);
        $this->assertSame(1, $outsider['class_wide']);
        $this->assertSame([], $outsider['types']);

        foreach ([$one, $two] as $participant) {
            $facts = $this->reportFacts($participant);
            $this->assertSame(1, $facts['total']);
            $this->assertSame(1, $facts['class_wide']);
        }
    }

    #[Test]
    public function a_measure_kept_out_of_reports_stays_hidden_from_the_individual_report(): void
    {
        [$one, $two] = $this->ids;

        $this->measure([$one, $two], ['title' => 'Grupo', 'available_for_reports' => false]);

        $this->assertSame(0, $this->reportFacts($one)['total']);
    }

    #[Test]
    public function evolution_of_the_student_lists_a_group_measure_only_for_its_participants(): void
    {
        [$one, $two, $three] = $this->ids;

        $this->measure([$one, $two], ['title' => 'Grupo']);
        $this->measure([$one], ['title' => 'Individual']);
        $this->measure([], ['title' => 'Turma']);

        $outsider = $this->progress($three);
        $this->assertSame(1, $outsider['total']);
        $this->assertSame(0, $outsider['individual']);
        $this->assertSame(['Turma'], array_column($outsider['rows'], 'title'));
        $this->assertFalse($outsider['rows'][0]['is_individual']);

        $participant = $this->progress($two);
        $this->assertSame(2, $participant['total']);
        $this->assertSame(1, $participant['individual']);

        $group = collect($participant['rows'])->firstWhere('title', 'Grupo');
        $this->assertTrue($group['is_individual']);
        $this->assertTrue($group['is_group']);

        $first = $this->progress($one);
        $this->assertSame(3, $first['total']);
        $this->assertSame(2, $first['individual']);
    }

    #[Test]
    public function a_group_measure_due_for_review_counts_only_for_its_participants(): void
    {
        [$one, $two, $three] = $this->ids;

        $this->measure([$one, $two], ['title' => 'Grupo', 'review_on' => '2026-10-10']);

        $this->assertSame(1, $this->progress($one)['needing_review']);
        $this->assertSame(0, $this->progress($three)['needing_review']);
    }

    #[Test]
    public function the_ai_context_of_a_student_outside_the_group_does_not_mention_the_group_measure(): void
    {
        [$one, , $three] = $this->ids;

        $this->measure([$one, $this->ids[1]], ['title' => 'Grupo']);

        $encode = function (int $enrollmentId): string {
            $progress = $this->tenant(fn (): array => app(BuildStudentProgress::class)->for($this->class, Enrollment::findOrFail($enrollmentId)));
            $alerts = $this->tenant(fn (): array => app(BuildStudentFactualAlerts::class)->for($this->class, Enrollment::findOrFail($enrollmentId), $progress, null));
            $context = FollowupContext::build($progress, $alerts, [], 'Português', null);

            return json_encode($context->fields(), JSON_UNESCAPED_UNICODE) ?: '';
        };

        $this->assertStringContainsString('Intervenções registadas', $encode($one));
        $this->assertStringContainsString('tipo', $encode($one));
        $this->assertStringNotContainsString('tipo', $encode($three));
    }

    #[Test]
    public function the_class_report_counts_a_group_as_students_not_as_the_whole_class(): void
    {
        [$one, $two] = $this->ids;

        $this->measure([$one, $two], ['title' => 'Grupo']);
        $this->measure([], ['title' => 'Turma']);

        $report = new Report;
        $report->academic_period_id = null;
        $method = new ReflectionMethod(ClassReportSource::class, 'interventionFacts');
        $facts = $this->tenant(fn (): array => $method->invoke(app(ClassReportSource::class), $report, $this->class));

        $this->assertSame(2, $facts['total']);
        $this->assertSame(1, $facts['class_wide']);
        $this->assertSame(2, $facts['students_involved']);
    }

    #[Test]
    public function the_dedup_of_active_measures_sees_a_group_in_which_the_student_participates(): void
    {
        [$one, $two, $three] = $this->ids;

        $this->measure([$one, $two], ['support_measure_code' => SupportMeasureCode::TutorialSupport]);

        $this->tenant(function () use ($one, $three): void {
            $this->assertTrue(ActiveSupportMeasures::exists(Enrollment::findOrFail($one), SupportMeasureCode::TutorialSupport));
            $this->assertFalse(ActiveSupportMeasures::exists(Enrollment::findOrFail($three), SupportMeasureCode::TutorialSupport));
        });
    }
}
