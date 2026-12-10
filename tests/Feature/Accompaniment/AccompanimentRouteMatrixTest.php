<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\GoalStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsSynthesisFixtures;
use Tests\TestCase;

/**
 * A MATRIZ DAS ROTAS: cada rota de aluno ou de acompanhamento percorrida contra
 * cada ator (E13, incremento C). Quem não está relacionado recebe 404 — nunca 403,
 * nunca um corpo que confirme que o aluno existe — e o acesso cai no pedido
 * seguinte ao fim do acompanhamento, sem cache.
 *
 * Atores: outra organização; membro sem relação; o responsável que não
 * acompanha; professor da turma; observador da turma; quem acompanha (vigente,
 * terminado, com a data de fim já passada).
 */
class AccompanimentRouteMatrixTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsSynthesisFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $observer;

    private User $professional;

    private User $unrelated;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $accompaniment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professor da Turma');
        $this->observer = $this->plainUser('Observadora da Turma');
        $this->professional = $this->plainUser('Profissional de Apoio');
        $this->unrelated = $this->plainUser('Colega Sem Relação');

        $this->school = $this->institution($this->head, [$this->teacher, $this->observer, $this->professional, $this->unrelated]);
        $this->class = $this->makeClass($this->school, '7.º A', [
            $this->teacher->id => 'owner',
            $this->observer->id => 'observer',
        ]);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Matriz', number: 1);
        $this->accompaniment = $this->accompany($this->school, $this->student, $this->professional, $this->head, [
            'purpose' => 'FINALIDADE-SECRETA-MATRIZ',
            'shared_note' => 'NOTA-PARTILHADA-MATRIZ',
        ]);
    }

    /**
     * @return array<string, array{string, string, array<string, string>}>
     */
    private function routes(): array
    {
        $acc = $this->accompaniment->ulid;
        $stu = $this->student->ulid;

        return [
            'student page' => ['GET', "/acompanhamento/alunos/{$stu}", []],
            // O horário do aluno (decisão 5): a mesma porta da ficha.
            'student schedule' => ['GET', "/acompanhamento/alunos/{$stu}/horario", []],
            'edit content' => ['GET', "/acompanhamento/{$acc}/editar", []],
            'update content' => ['PUT', "/acompanhamento/{$acc}", ['purpose' => 'x', 'shared_note' => 'y']],
            'end' => ['POST', "/acompanhamento/{$acc}/terminar", []],
        ];
    }

    private function statusOf(User $actor, Organization $organization, string $method, string $uri, array $data = []): int
    {
        return $this->actAs($actor, $organization)->call($method, $uri, $data)->getStatusCode();
    }

    /**
     * @param  array<string, int|list<int>>  $expected  nome da rota → estado(s) HTTP aceites
     */
    private function assertMatrix(User $actor, Organization $organization, array $expected): void
    {
        foreach ($this->routes() as $name => [$method, $uri, $data]) {
            $status = $this->statusOf($actor, $organization, $method, $uri, $data);

            $this->assertContains($status, (array) $expected[$name], "{$name} como ".$actor->name." deu {$status}.");
        }
    }

    /**
     * AS ROTAS SEM IDENTIFICADOR (a «Visão geral» e a lista dos alunos acompanhados): cada
     * ator, cada rota — só o que é do próprio; ninguém lê o aluno de outro nem o conteúdo
     * da atribuição, e nenhum ator recebe uma recusa por abrir a sua própria porta.
     *
     * @return array<string, array{User, int, bool}>
     */
    private function overviewActors(): array
    {
        return [
            'professional' => [$this->professional, 1, true],
            'responsible' => [$this->head, 0, false],
            'class teacher' => [$this->teacher, 0, false],
            'observer' => [$this->observer, 0, false],
            'unrelated member' => [$this->unrelated, 0, false],
        ];
    }

    #[Test]
    public function the_overview_and_the_students_list_show_each_actor_only_what_is_theirs(): void
    {
        foreach ($this->overviewActors() as $label => [$actor, $accompanied, $seesStudent]) {
            $overview = $this->actAs($actor, $this->school)->get('/acompanhamento')->assertOk();
            $list = $this->actAs($actor, $this->school)->get('/acompanhamento/alunos')->assertOk();

            $this->assertCount($accompanied, AssertableInertia::fromTestResponse($overview)->toArray()['props']['accompanied'], $label);
            $this->assertCount($accompanied, AssertableInertia::fromTestResponse($list)->toArray()['props']['accompaniments'], $label);

            foreach ([$overview, $list] as $response) {
                $body = $this->propsJson($response);
                $this->assertSame($seesStudent, str_contains($body, 'Aluno Fictício Matriz'), "{$label}: o nome do aluno");
                // O texto do acompanhamento nunca viaja para estas páginas, nem para quem acompanha.
                $this->assertStringNotContainsString('FINALIDADE-SECRETA-MATRIZ', $body, $label);
                $this->assertStringNotContainsString('NOTA-PARTILHADA-MATRIZ', $body, $label);
            }
        }
    }

    #[Test]
    public function another_organization_gets_the_empty_overview_and_never_this_schools_students(): void
    {
        [$outsider, $own] = $this->personalAccount('Profissional de Fora');

        $response = $this->actAs($outsider, $own)->get('/acompanhamento')->assertOk();

        $this->assertFalse(AssertableInertia::fromTestResponse($response)->toArray()['props']['hasWork']);
        $this->assertStringNotContainsString('Aluno Fictício Matriz', $this->propsJson($response));
    }

    #[Test]
    public function after_the_accompaniment_ends_the_overview_no_longer_lists_the_student(): void
    {
        $this->actAs($this->professional, $this->school)->get('/acompanhamento')->assertOk()
            ->assertInertia(fn ($page) => $page->has('accompanied', 1));

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->accompaniment->ulid}/terminar")->assertRedirect();

        $this->actAs($this->professional, $this->school)->get('/acompanhamento')->assertOk()
            ->assertInertia(fn ($page) => $page->has('accompanied', 0));
    }

    #[Test]
    public function another_organization_gets_404_for_every_route(): void
    {
        [$outsider, $own] = $this->personalAccount('Profissional de Fora');

        $this->assertMatrix($outsider, $own, ['student page' => 404, 'student schedule' => 404, 'edit content' => 404, 'update content' => 404, 'end' => 404]);
    }

    #[Test]
    public function an_unrelated_member_of_the_same_organization_gets_404(): void
    {
        $this->assertMatrix($this->unrelated, $this->school, ['student page' => 404, 'student schedule' => 404, 'edit content' => 404, 'update content' => 404, 'end' => 404]);
    }

    #[Test]
    public function the_responsible_who_does_not_accompany_sees_the_list_of_assignments_but_never_the_content(): void
    {
        $this->actAs($this->head, $this->school)->get('/acompanhamento/organizacao')->assertOk()
            ->assertInertia(fn ($page) => $page->component('accompaniment/Organization')->has('accompaniments.data', 1));

        // The content is a 404: the page of the student, the edit form and the update.
        $this->assertSame(404, $this->statusOf($this->head, $this->school, 'GET', "/acompanhamento/alunos/{$this->student->ulid}"));
        $this->assertSame(404, $this->statusOf($this->head, $this->school, 'GET', "/acompanhamento/{$this->accompaniment->ulid}/editar"));
        $this->assertSame(404, $this->statusOf($this->head, $this->school, 'PUT', "/acompanhamento/{$this->accompaniment->ulid}", ['purpose' => 'x']));

        // And the list carries no text: the purpose and the shared note are nowhere in the payload.
        $body = $this->propsJson($this->actAs($this->head, $this->school)->get('/acompanhamento/organizacao'));
        $this->assertStringNotContainsString('FINALIDADE-SECRETA-MATRIZ', $body);
        $this->assertStringNotContainsString('NOTA-PARTILHADA-MATRIZ', $body);
    }

    #[Test]
    public function the_responsible_may_end_an_assignment_without_reading_it(): void
    {
        $this->assertSame(302, $this->statusOf($this->head, $this->school, 'POST', "/acompanhamento/{$this->accompaniment->ulid}/terminar"));
        $this->assertNotNull($this->accompaniment->fresh()->ended_at);
    }

    #[Test]
    public function a_class_teacher_gets_404_on_the_accompaniment_routes_and_reads_only_the_class_block(): void
    {
        $this->assertMatrix($this->teacher, $this->school, ['student page' => 404, 'student schedule' => 404, 'edit content' => 404, 'update content' => 404, 'end' => 404]);
    }

    #[Test]
    public function an_observer_of_the_class_gets_404_on_the_accompaniment_routes(): void
    {
        $this->assertMatrix($this->observer, $this->school, ['student page' => 404, 'student schedule' => 404, 'edit content' => 404, 'update content' => 404, 'end' => 404]);
    }

    #[Test]
    public function the_accompanying_professional_reads_and_writes_the_content_but_cannot_end_an_assignment(): void
    {
        $this->assertMatrix($this->professional, $this->school, [
            'student page' => 200,
            'student schedule' => 200,
            'edit content' => 200,
            'update content' => 302,
            // In an institution the professional does not end what was assigned.
            'end' => 404,
        ]);
    }

    #[Test]
    public function after_the_accompaniment_ends_the_next_request_is_a_404(): void
    {
        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk();

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->accompaniment->ulid}/terminar")->assertRedirect();

        $this->assertMatrix($this->professional, $this->school, ['student page' => 404, 'student schedule' => 404, 'edit content' => 404, 'update content' => 404, 'end' => 404]);
    }

    #[Test]
    public function an_end_date_that_passes_withdraws_access_with_no_cache(): void
    {
        $this->accompaniment->forceFill(['ends_on' => '2026-10-20'])->save();

        $this->actAs($this->professional, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk();

        $this->freezeToday('2026-10-21');

        $this->assertSame(404, $this->statusOf($this->professional, $this->school, 'GET', "/acompanhamento/alunos/{$this->student->ulid}"));
    }

    #[Test]
    public function an_accompaniment_that_has_not_started_gives_no_access_yet(): void
    {
        $this->accompaniment->forceFill(['starts_on' => '2026-10-20'])->save();

        $this->assertSame(404, $this->statusOf($this->professional, $this->school, 'GET', "/acompanhamento/alunos/{$this->student->ulid}"));

        $this->freezeToday('2026-10-20');

        $this->assertSame(200, $this->statusOf($this->professional, $this->school, 'GET', "/acompanhamento/alunos/{$this->student->ulid}"));
    }

    #[Test]
    public function forged_ulids_are_a_404_whoever_asks(): void
    {
        $forged = Str::upper((string) Str::ulid());

        foreach ([$this->professional, $this->head, $this->teacher, $this->unrelated] as $actor) {
            $this->assertSame(404, $this->statusOf($actor, $this->school, 'GET', "/acompanhamento/alunos/{$forged}"));
            $this->assertSame(404, $this->statusOf($actor, $this->school, 'GET', "/acompanhamento/alunos/{$forged}/horario"));
            $this->assertSame(404, $this->statusOf($actor, $this->school, 'GET', "/acompanhamento/{$forged}/editar"));
            $this->assertSame(404, $this->statusOf($actor, $this->school, 'PUT', "/acompanhamento/{$forged}", ['purpose' => 'x']));
            $this->assertSame(404, $this->statusOf($actor, $this->school, 'POST', "/acompanhamento/{$forged}/terminar"));
        }
    }

    #[Test]
    public function a_student_of_another_organization_is_a_404_even_for_a_professional_who_accompanies_in_both(): void
    {
        [$other, $own] = $this->personalAccount('Profissional em Duas Organizações');
        $this->school->members()->attach($other->id, ['joined_at' => now()]);
        $class = $this->makeClass($own, '9.º Z', [$other->id => 'owner']);
        $studentOfOwn = $this->enrolled($own, $class, 'Aluno de Outra Conta', number: 1);
        $this->accompany($own, $studentOfOwn, $other, $other);

        // In its own organization it opens; asking for it inside the school it is a 404.
        $this->assertSame(200, $this->statusOf($other, $own, 'GET', "/acompanhamento/alunos/{$studentOfOwn->ulid}"));
        $this->assertSame(404, $this->statusOf($other, $this->school, 'GET', "/acompanhamento/alunos/{$studentOfOwn->ulid}"));
    }

    #[Test]
    public function the_student_photo_is_not_opened_by_an_accompaniment(): void
    {
        $this->assertSame(403, $this->statusOf($this->professional, $this->school, 'GET', "/students/{$this->student->ulid}/photo"));
    }

    /**
     * AS ROTAS DA CONTINUIDADE (§10.19), contra cada ator: decidir uma medida anterior e
     * continuar um objetivo são de quem acompanha hoje o aluno; reatribuir é do responsável.
     * Os pedidos que passariam a porta levam dados que a validação recusa (302 sem efeito),
     * para que a matriz não mude nada.
     */
    #[Test]
    public function the_continuity_routes_answer_each_actor(): void
    {
        $history = $this->accompany($this->school, $this->student, $this->professional, $this->head, ['ends_on' => '2026-10-01']);
        $measure = $this->anchoredMeasure($this->school, $history);
        $goal = $this->goalOn($this->school, $history, null, ['status' => GoalStatus::Achieved]);
        $acc = $this->accompaniment->ulid;

        $routes = [
            'decide' => ['POST', "/acompanhamento/medidas/{$measure->ulid}/transicao", ['decision' => 'cease']],
            'continue goal' => ['POST', "/acompanhamento/objetivos/{$goal->ulid}/continuar", []],
            'reassign form' => ['GET', "/acompanhamento/{$acc}/reatribuir", []],
            'reassign' => ['POST', "/acompanhamento/{$acc}/reatribuir", ['professional_id' => $this->unrelated->id, 'starts_on' => '2026-10-01']],
        ];

        [$outsider, $own] = $this->personalAccount('Profissional de Fora');
        $actors = [
            'another organization' => [$outsider, $own, ['decide' => 404, 'continue goal' => 404, 'reassign form' => 404, 'reassign' => 404]],
            'unrelated member' => [$this->unrelated, $this->school, ['decide' => 404, 'continue goal' => 404, 'reassign form' => 404, 'reassign' => 404]],
            'class teacher' => [$this->teacher, $this->school, ['decide' => 404, 'continue goal' => 404, 'reassign form' => 404, 'reassign' => 404]],
            'observer' => [$this->observer, $this->school, ['decide' => 404, 'continue goal' => 404, 'reassign form' => 404, 'reassign' => 404]],
            'responsible' => [$this->head, $this->school, ['decide' => 404, 'continue goal' => 404, 'reassign form' => 200, 'reassign' => 302]],
            'professional' => [$this->professional, $this->school, ['decide' => 302, 'continue goal' => 302, 'reassign form' => 404, 'reassign' => 404]],
        ];

        foreach ($actors as $label => [$actor, $organization, $expected]) {
            foreach ($routes as $name => [$method, $uri, $data]) {
                $status = $this->statusOf($actor, $organization, $method, $uri, $data);
                $this->assertSame($expected[$name], $status, "{$name} como {$label} deu {$status}.");
            }
        }

        // Nada mudou com a matriz, além do objetivo continuado pelo profissional.
        $this->assertNull($this->accompaniment->fresh()->ended_at);
        $this->assertCount(0, $this->inTenant($this->school, fn () => $measure->reviews()->get()));

        // Terminado o acompanhamento, o profissional recebe 404 no pedido seguinte.
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$acc}/terminar")->assertRedirect();
        $this->assertSame(404, $this->statusOf($this->professional, $this->school, 'POST', "/acompanhamento/medidas/{$measure->ulid}/transicao", ['decision' => 'cease']));
        $this->assertSame(404, $this->statusOf($this->professional, $this->school, 'POST', "/acompanhamento/objetivos/{$goal->ulid}/continuar"));
        $this->assertSame(404, $this->statusOf($this->head, $this->school, 'GET', "/acompanhamento/{$acc}/reatribuir"));
    }
}
