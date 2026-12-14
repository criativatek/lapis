<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\GoalIndicatorType;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\TestCase;

/**
 * «AO LONGO DO TEMPO» (EE11; docs/domain-model.md §10.15): o objetivo anterior só chega a quem
 * já o lia por inteiro, a ficha leva só a última observação, e quem só leciona a turma continua
 * a não receber observação nenhuma. O relógio fixa-se antes dos dados. SÓ DADOS FICTÍCIOS.
 */
class StudentGoalTimelineTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsGoalFixtures;
    use RefreshDatabase;

    private User $teacher;

    private User $professional;

    private User $colleague;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $current;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        $this->withoutVite();

        $head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professor da Turma');
        $this->professional = $this->plainUser('Profissional de Apoio');
        $this->colleague = $this->plainUser('Profissional Anterior');
        $this->school = $this->institution($head, [$this->teacher, $this->professional, $this->colleague]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Tempo', number: 1);
        $this->current = $this->accompany($this->school, $this->student, $this->professional, $head);
    }

    /** Um objetivo continuado de outro, cujo acompanhamento terminou, escrito por quem se diz. */
    private function continued(User $author, int $observations = 2, bool $shared = false): StudentGoal
    {
        $ended = $this->accompany($this->school, $this->student, $author, $author, ['starts_on' => '2026-01-10', 'ends_on' => '2026-07-10']);
        $previous = $this->goalOn($this->school, $ended, attributes: [
            'starts_on' => '2026-01-10', 'indicator_type' => GoalIndicatorType::Percentage, 'indicator_target' => '60', 'share_with_class_teachers' => $shared,
        ]);

        for ($i = 0; $i < $observations; $i++) {
            $this->observationOn($this->school, $previous, $author, ['observed_on' => '2026-03-'.str_pad((string) (28 - $i), 2, '0', STR_PAD_LEFT), 'value' => '12.5']);
        }

        return $this->goalOn($this->school, $this->current, attributes: ['continued_from_goal_id' => $previous->id]);
    }

    /** @return array<string, mixed> */
    private function page(StudentGoal $goal): array
    {
        return AssertableInertia::fromTestResponse($this->actAs($this->professional, $this->school)->get("/acompanhamento/objetivos/{$goal->ulid}")->assertOk())->toArray()['props'];
    }

    #[Test]
    public function the_previous_goal_comes_in_date_order_with_the_three_readings_and_nothing_else(): void
    {
        $previous = $this->page($this->continued($this->professional))['previousInTime'];

        $this->assertSame('60 %', $previous['indicator']['target_label']);
        $this->assertSame(['2026-03-27', '2026-03-28'], array_column($previous['observations'], 'observed_on'));
        $this->assertSame('12,5 %', $previous['observations'][0]['value_label']);
        $this->assertSame('occasional_support', $previous['observations'][0]['autonomy_level']);
        $this->assertStringNotContainsString('NOTA-DA-OBSERVACAO', (string) json_encode($previous));
    }

    #[Test]
    public function another_authors_previous_goal_never_comes_not_even_shared(): void
    {
        foreach ([false, true] as $shared) {
            $props = $this->page($this->continued($this->colleague, shared: $shared));

            $this->assertNull($props['previousInTime']);
            $this->assertStringNotContainsString('12,5', (string) json_encode($props['goal']));
        }
    }

    #[Test]
    public function a_goal_that_continues_nothing_has_no_previous(): void
    {
        $this->assertNull($this->page($this->goalOn($this->school, $this->current))['previousInTime']);
    }

    #[Test]
    public function the_student_page_carries_only_the_last_observation_and_how_many_there_are(): void
    {
        $goal = $this->goalOn($this->school, $this->current);
        foreach (['2026-10-01', '2026-10-09', '2026-10-05'] as $day) {
            $this->observationOn($this->school, $goal, $this->professional, ['observed_on' => $day]);
        }

        $goals = AssertableInertia::fromTestResponse($this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk())->toArray()['props']['goals'];

        $this->assertSame(['2026-10-09'], array_column($goals[0]['observations'], 'observed_on'));
        $this->assertSame(3, $goals[0]['observations_count']);
    }

    #[Test]
    public function a_class_teacher_who_does_not_accompany_receives_no_observation_even_of_a_shared_goal(): void
    {
        $goal = $this->goalOn($this->school, $this->current, attributes: ['share_with_class_teachers' => true, 'indicator_type' => GoalIndicatorType::Percentage]);
        foreach (['2026-10-01', '2026-10-05', '2026-10-09'] as $day) {
            $this->observationOn($this->school, $goal, $this->professional, ['observed_on' => $day, 'value' => '37.5']);
        }
        $enrollment = $this->inTenant($this->school, fn () => $this->student->enrollments()->firstOrFail());

        $body = $this->propsJson($this->actAs($this->teacher, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}")->assertOk());

        $this->assertStringContainsString('DESCRICAO-DO-OBJETIVO', $body, 'O partilhado lê-se.');
        foreach (['37,5', '37.5', 'NOTA-DA-OBSERVACAO', 'observed_on', 'previousInTime', 'observations_count'] as $private) {
            $this->assertStringNotContainsString($private, $body, $private);
        }

        $this->actAs($this->teacher, $this->school)->get("/acompanhamento/objetivos/{$goal->ulid}")->assertNotFound();
        $this->actAs($this->teacher, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertNotFound();
    }

    #[Test]
    public function the_goal_page_costs_the_same_queries_with_two_or_forty_observations(): void
    {
        $count = function (StudentGoal $goal): int {
            $this->page($goal);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->page($goal);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $few = $this->continued($this->professional, 2);
        $many = $this->continued($this->professional, 20);
        for ($i = 1; $i <= 20; $i++) {
            $this->observationOn($this->school, $many, $this->professional, ['observed_on' => '2026-10-01']);
        }
        $this->observationOn($this->school, $few, $this->professional);

        $this->assertSame($count($few), $count($many));
    }
}
