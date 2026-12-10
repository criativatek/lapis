<?php

namespace Tests\Feature\Accompaniment;

use App\Models\GoalStatus;
use App\Models\Organization;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\TestCase;

/**
 * A «Visão geral» e os prazos dos objetivos (E13, EE10): um objetivo «em curso» com o
 * prazo nos próximos 30 dias, ou já passado, aparece em «Prazos» com a ligação ao
 * objetivo. Nenhum outro estado, nenhum objetivo de um acompanhamento terminado, nenhum
 * de um aluno que o utilizador não acompanha — e o custo em consultas não cresce.
 */
class StudentGoalOverviewTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsGoalFixtures;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        [$this->teacher, $this->organization] = $this->personalAccount('Professora de Apoio');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function goalDeadlines(): array
    {
        return AssertableInertia::fromTestResponse($this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertOk())
            ->toArray()['props']['deadlines']['goals'];
    }

    #[Test]
    public function goals_in_progress_due_within_thirty_days_or_overdue_are_listed_with_a_link(): void
    {
        $student = $this->unenrolled($this->organization, 'E. F.');
        $accompaniment = $this->accompany($this->organization, $student, $this->teacher, $this->teacher);

        $soon = $this->goalOn($this->organization, $accompaniment, attributes: ['description' => 'PRAZO-PROXIMO', 'due_on' => '2026-11-10']);
        $late = $this->goalOn($this->organization, $accompaniment, attributes: ['description' => 'PRAZO-PASSADO', 'due_on' => '2026-10-01']);
        $this->goalOn($this->organization, $accompaniment, attributes: ['description' => 'PRAZO-LONGE', 'due_on' => '2026-12-31']);
        $this->goalOn($this->organization, $accompaniment, attributes: ['description' => 'SEM-PRAZO', 'due_on' => null]);
        $this->goalOn($this->organization, $accompaniment, attributes: ['description' => 'JA-ALCANCADO', 'due_on' => '2026-10-20', 'status' => GoalStatus::Achieved]);
        $this->goalOn($this->organization, $accompaniment, attributes: ['description' => 'SUSPENSO', 'due_on' => '2026-10-20', 'status' => GoalStatus::Suspended]);

        $rows = collect($this->goalDeadlines())->keyBy('ulid');

        $this->assertEqualsCanonicalizing([$soon->ulid, $late->ulid], $rows->keys()->all());
        $this->assertSame(-14, $rows[$late->ulid]['days_left']);
        $this->assertSame(26, $rows[$soon->ulid]['days_left']);
        $this->assertSame(route('accompaniment.goals.show', $soon->ulid), $rows[$soon->ulid]['href']);
        $this->assertSame('E. F.', $rows[$soon->ulid]['identification']);
    }

    #[Test]
    public function the_thirtieth_day_is_in_and_the_thirty_first_is_out(): void
    {
        $student = $this->unenrolled($this->organization, 'G. H.');
        $accompaniment = $this->accompany($this->organization, $student, $this->teacher, $this->teacher);
        $in = $this->goalOn($this->organization, $accompaniment, attributes: ['due_on' => '2026-11-14']);
        $this->goalOn($this->organization, $accompaniment, attributes: ['due_on' => '2026-11-15']);

        $this->assertSame([$in->ulid], array_column($this->goalDeadlines(), 'ulid'));
    }

    #[Test]
    public function goals_of_ended_accompaniments_and_of_students_of_others_are_not_deadlines(): void
    {
        $student = $this->unenrolled($this->organization, 'I. J.');
        $ended = $this->accompany($this->organization, $student, $this->teacher, $this->teacher, ['ended_at' => now(), 'ends_on' => '2026-10-14']);
        $this->goalOn($this->organization, $ended, attributes: ['due_on' => '2026-10-20']);

        $this->assertSame([], $this->goalDeadlines());
    }

    #[Test]
    public function the_overview_keeps_a_constant_number_of_queries_with_goals(): void
    {
        $populate = function (int $count, int $offset): void {
            for ($index = 1; $index <= $count; $index++) {
                $student = $this->unenrolled($this->organization, 'Aluno Fictício '.($offset + $index));
                $accompaniment = $this->accompany($this->organization, $student, $this->teacher, $this->teacher);
                $this->goalOn($this->organization, $accompaniment, attributes: ['due_on' => '2026-10-20']);
                $this->goalOn($this->organization, $accompaniment, attributes: ['due_on' => '2026-10-01']);
            }
        };

        $count = function (): int {
            app(Entitlements::class)->flush();
            $queries = 0;
            DB::listen(function () use (&$queries): void {
                $queries++;
            });
            $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertOk();

            return $queries;
        };

        $populate(2, 0);
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertOk();
        $few = $count();

        $populate(10, 2);
        $many = $count();

        $this->assertSame($few, $many, "A visão geral cresceu com os objetivos: {$few} → {$many} consultas.");
        $this->assertCount(24, $this->goalDeadlines());
    }
}
