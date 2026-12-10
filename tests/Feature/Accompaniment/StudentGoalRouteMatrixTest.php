<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentGoal;
use App\Models\StudentGoalObservation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsGoalFixtures;
use Tests\TestCase;

/**
 * A MATRIZ DAS ROTAS DOS OBJETIVOS (E13, EE10): cada rota com `{student}`,
 * `{studentGoal}` ou `{studentGoalObservation}` percorrida contra cada ator. Quem não
 * acompanha HOJE o aluno recebe 404 — nunca 403, nunca um 422 que confirme que o
 * objetivo existe —, e o acesso cai no pedido seguinte ao fim do acompanhamento.
 *
 * Atores: outra organização; membro sem relação; o responsável que não acompanha;
 * professor da turma; observador da turma; quem acompanha (vigente, terminado, com o fim
 * já passado); um segundo profissional que acompanha o mesmo aluno.
 */
class StudentGoalRouteMatrixTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsGoalFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $observer;

    private User $professional;

    private User $colleague;

    private User $unrelated;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $accompaniment;

    private StudentGoal $goal;

    private StudentGoalObservation $observation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professor da Turma');
        $this->observer = $this->plainUser('Observadora da Turma');
        $this->professional = $this->plainUser('Profissional de Apoio');
        $this->colleague = $this->plainUser('Segunda Profissional');
        $this->unrelated = $this->plainUser('Colega Sem Relação');

        $this->school = $this->institution($this->head, [$this->teacher, $this->observer, $this->professional, $this->colleague, $this->unrelated]);
        $this->class = $this->makeClass($this->school, '7.º A', [$this->teacher->id => 'owner', $this->observer->id => 'observer']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Objetivos', number: 1);
        $this->accompaniment = $this->accompany($this->school, $this->student, $this->professional, $this->head);
        $this->accompany($this->school, $this->student, $this->colleague, $this->head, ['responsibility' => 'tutoring']);
        $this->goal = $this->goalOn($this->school, $this->accompaniment, attributes: ['share_with_class_teachers' => true]);
        $this->observation = $this->observationOn($this->school, $this->goal, $this->professional);
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    private function routes(): array
    {
        $goal = $this->goal->ulid;
        $stu = $this->student->ulid;
        $obs = $this->observation->ulid;

        return [
            'create' => ['GET', "/acompanhamento/alunos/{$stu}/objetivos/novo", []],
            'store' => ['POST', "/acompanhamento/alunos/{$stu}/objetivos", ['description' => 'Novo objetivo fictício.']],
            'show' => ['GET', "/acompanhamento/objetivos/{$goal}", []],
            'edit' => ['GET', "/acompanhamento/objetivos/{$goal}/editar", []],
            'update' => ['PUT', "/acompanhamento/objetivos/{$goal}", ['description' => 'Texto editado.']],
            'status' => ['PUT', "/acompanhamento/objetivos/{$goal}/estado", ['status' => 'suspended']],
            'review' => ['POST', "/acompanhamento/objetivos/{$goal}/revisoes", ['decision' => 'keep']],
            'observe' => ['POST', "/acompanhamento/objetivos/{$goal}/observacoes", ['autonomy_level' => 'independent']],
            'remove observation' => ['DELETE', "/acompanhamento/objetivos/{$goal}/observacoes/{$obs}", []],
        ];
    }

    /**
     * @param  array<string, int|list<int>>  $expected
     */
    private function assertMatrix(User $actor, Organization $organization, array $expected): void
    {
        foreach ($this->routes() as $name => [$method, $uri, $data]) {
            $status = $this->actAs($actor, $organization)->call($method, $uri, $data)->getStatusCode();

            $this->assertContains($status, (array) $expected[$name], "{$name} como {$actor->name} deu {$status}.");
        }
    }

    /**
     * @return array<string, int>
     */
    private function allNotFound(): array
    {
        return array_fill_keys(array_keys($this->routes()), 404);
    }

    #[Test]
    public function another_organization_gets_404_everywhere(): void
    {
        [$outsider, $own] = $this->personalAccount('Profissional de Fora');

        $this->assertMatrix($outsider, $own, $this->allNotFound());
    }

    #[Test]
    public function an_unrelated_member_gets_404_everywhere(): void
    {
        $this->assertMatrix($this->unrelated, $this->school, $this->allNotFound());
    }

    #[Test]
    public function the_responsible_who_does_not_accompany_reads_nothing(): void
    {
        $this->assertMatrix($this->head, $this->school, $this->allNotFound());
    }

    #[Test]
    public function a_class_teacher_and_an_observer_get_404_even_on_a_shared_goal(): void
    {
        $this->assertMatrix($this->teacher, $this->school, $this->allNotFound());
        $this->assertMatrix($this->observer, $this->school, $this->allNotFound());
    }

    #[Test]
    public function an_invalid_payload_from_someone_unrelated_is_a_404_never_a_422(): void
    {
        $this->actAs($this->unrelated, $this->school)
            ->post("/acompanhamento/objetivos/{$this->goal->ulid}/observacoes", ['value' => 'not-a-number'])
            ->assertNotFound();
        $this->actAs($this->unrelated, $this->school)
            ->put("/acompanhamento/objetivos/{$this->goal->ulid}", ['description' => ''])
            ->assertNotFound();
    }

    #[Test]
    public function the_accompanying_professional_reads_and_writes(): void
    {
        $this->assertMatrix($this->professional, $this->school, [
            'create' => 200, 'store' => 302, 'show' => 200, 'edit' => 200, 'update' => 302,
            'status' => 302, 'review' => 302, 'observe' => 302, 'remove observation' => 302,
        ]);
    }

    #[Test]
    public function a_second_professional_who_accompanies_the_same_student_reads_and_writes_the_same_record(): void
    {
        $this->assertMatrix($this->colleague, $this->school, [
            'create' => 200, 'store' => 302, 'show' => 200, 'edit' => 200, 'update' => 302,
            'status' => 302, 'review' => 302, 'observe' => 302,
            // A observação é de outra pessoa: só o autor a anula.
            'remove observation' => 404,
        ]);

        // One record, many writers: nothing was copied.
        $this->assertSame('Texto editado.', $this->inTenant($this->school, fn (): ?string => $this->goal->fresh()?->description));
    }

    #[Test]
    public function after_the_accompaniment_ends_the_next_request_is_a_404(): void
    {
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/objetivos/{$this->goal->ulid}")->assertOk();

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->accompaniment->ulid}/terminar")->assertRedirect();

        $this->assertMatrix($this->professional, $this->school, $this->allNotFound());
    }

    #[Test]
    public function an_end_date_that_passes_withdraws_access_with_no_cache(): void
    {
        $this->accompaniment->forceFill(['ends_on' => '2026-10-20'])->save();
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/objetivos/{$this->goal->ulid}")->assertOk();

        $this->freezeToday('2026-10-21');

        $this->actAs($this->professional, $this->school)->get("/acompanhamento/objetivos/{$this->goal->ulid}")->assertNotFound();
    }

    #[Test]
    public function a_goal_whose_anchor_ended_is_history_that_the_others_still_read_but_nobody_writes(): void
    {
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->accompaniment->ulid}/terminar")->assertRedirect();

        // The colleague still accompanies the student: reads the history, writes nothing.
        $this->actAs($this->colleague, $this->school)->get("/acompanhamento/objetivos/{$this->goal->ulid}")->assertOk();

        foreach (['edit' => 403, 'update' => 403, 'status' => 403, 'review' => 403, 'observe' => 403] as $route => $status) {
            [$method, $uri, $data] = $this->routes()[$route];
            $this->assertSame($status, $this->actAs($this->colleague, $this->school)->call($method, $uri, $data)->getStatusCode(), $route);
        }
    }

    #[Test]
    public function forged_ulids_are_a_404_whoever_asks(): void
    {
        $forged = Str::upper((string) Str::ulid());

        foreach ([$this->professional, $this->head, $this->teacher, $this->unrelated] as $actor) {
            $this->actAs($actor, $this->school)->get("/acompanhamento/objetivos/{$forged}")->assertNotFound();
            $this->actAs($actor, $this->school)->get("/acompanhamento/alunos/{$forged}/objetivos/novo")->assertNotFound();
            $this->actAs($actor, $this->school)->post("/acompanhamento/objetivos/{$forged}/observacoes", ['autonomy_level' => 'independent'])->assertNotFound();
            $this->actAs($actor, $this->school)->delete("/acompanhamento/objetivos/{$this->goal->ulid}/observacoes/{$forged}")->assertNotFound();
        }
    }

    #[Test]
    public function a_goal_of_another_organization_is_a_404_even_for_a_professional_who_accompanies_in_both(): void
    {
        [$other, $own] = $this->personalAccount('Profissional em Duas Organizações');
        $this->school->members()->attach($other->id, ['joined_at' => now()]);
        $studentOfOwn = $this->unenrolled($own, 'Aluno de Outra Conta');
        $ownAccompaniment = $this->accompany($own, $studentOfOwn, $other, $other);
        $ownGoal = $this->goalOn($own, $ownAccompaniment);

        $this->actAs($other, $own)->get("/acompanhamento/objetivos/{$ownGoal->ulid}")->assertOk();
        $this->actAs($other, $this->school)->get("/acompanhamento/objetivos/{$ownGoal->ulid}")->assertNotFound();
        // And an observation of this school's goal cannot be reached through the other's goal.
        $this->actAs($other, $own)->delete("/acompanhamento/objetivos/{$ownGoal->ulid}/observacoes/{$this->observation->ulid}")->assertNotFound();
    }

    #[Test]
    public function an_observation_is_only_reachable_under_its_own_goal(): void
    {
        $other = $this->goalOn($this->school, $this->accompaniment, attributes: ['description' => 'Outro objetivo']);

        $this->actAs($this->professional, $this->school)
            ->delete("/acompanhamento/objetivos/{$other->ulid}/observacoes/{$this->observation->ulid}")
            ->assertNotFound();

        $this->assertNotNull($this->inTenant($this->school, fn () => StudentGoalObservation::query()->find($this->observation->id)));
    }

    #[Test]
    public function the_goals_list_shows_each_actor_only_the_goals_of_the_students_they_accompany(): void
    {
        foreach ([
            'professional' => [$this->professional, 1],
            'colleague' => [$this->colleague, 1],
            'responsible' => [$this->head, 0],
            'class teacher' => [$this->teacher, 0],
            'observer' => [$this->observer, 0],
            'unrelated' => [$this->unrelated, 0],
        ] as $label => [$actor, $count]) {
            $response = $this->actAs($actor, $this->school)->get('/acompanhamento/objetivos')->assertOk();

            $this->assertCount($count, AssertableInertia::fromTestResponse($response)->toArray()['props']['goals'], $label);

            if ($count === 0) {
                $this->assertStringNotContainsString('DESCRICAO-DO-OBJETIVO', $this->propsJson($response), $label);
            }
        }
    }

    #[Test]
    public function the_area_stays_behind_the_module(): void
    {
        $this->grantAccompaniment($this->school, false);

        $this->actAs($this->professional, $this->school)->get('/acompanhamento/objetivos')->assertForbidden();
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/objetivos/{$this->goal->ulid}")->assertForbidden();
    }

    #[Test]
    public function writing_is_refused_during_a_support_session(): void
    {
        $this->actAs($this->professional, $this->school)->withSession(['impersonator_id' => 999])
            ->post("/acompanhamento/objetivos/{$this->goal->ulid}/observacoes", ['autonomy_level' => 'independent'])
            ->assertForbidden();
    }
}
