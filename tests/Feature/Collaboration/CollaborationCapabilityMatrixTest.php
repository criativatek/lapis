<?php

namespace Tests\Feature\Collaboration;

use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsCollaborationRequestFixtures;
use Tests\TestCase;

/**
 * A ENTRADA «COLABORAÇÃO» POR PLANO (E14-1, decisão de 2026-12-12; docs/domain-model.md
 * §10.23). Os pedidos deixaram de depender da área «Educação Especial e Inclusão»:
 *
 *  - `collaboration` (Base, Pro, Institucional): ver a entrada, receber e responder,
 *    acompanhar compromissos, e — numa conta pessoal — o pedido externo preparado à mão;
 *  - `collaboration_initiate` (Pro, Institucional): iniciar pedidos diretos, numa instituição;
 *  - a área EE/Inclusão continua a ser precisa para o contexto «acompanhamento» e para os
 *    pedidos dirigidos a quem acompanha o aluno.
 *
 * As regras de quem é parte não mudam: 404 a quem não o é, com qualquer plano.
 * SÓ DADOS FICTÍCIOS. O relógio fixa-se ANTES de criar dados.
 */
class CollaborationCapabilityMatrixTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsCollaborationRequestFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $colleague;

    private User $support;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        $this->withoutVite();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Professora Titular Fictícia');
        $this->colleague = $this->plainUser('Colega Fictício');
        $this->support = $this->plainUser('Profissional de Apoio Fictício');

        // Uma instituição no plano Institucional, com a área EE/Inclusão concedida.
        $this->school = $this->institution($this->head, [$this->teacher, $this->colleague, $this->support]);
        $this->class = $this->makeClass($this->school, '8.º B', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluna Fictícia Colaboração', number: 7);
        $this->accompany($this->school, $this->student, $this->support, $this->head);
    }

    /**
     * @return array<string, mixed>
     */
    private function props(User $viewer, Organization $organization, string $uri): array
    {
        return AssertableInertia::fromTestResponse($this->actAs($viewer, $organization)->get($uri)->assertOk())->toArray()['props'];
    }

    /**
     * @return list<string>
     */
    private function navKeys(User $viewer, Organization $organization): array
    {
        $keys = [];

        foreach ($this->props($viewer, $organization, '/dashboard')['nav']['sections'] as $section) {
            foreach ($section['items'] as $item) {
                $keys[] = (string) $item['key'];
            }
        }

        return $keys;
    }

    private function toColleague(): CollaborationRequest
    {
        return $this->sendRequest($this->teacher, $this->school, $this->student, $this->requestPayload($this->class, ['recipient_id' => $this->colleague->id]));
    }

    // ------------------------------------------------------------ as rotas

    #[Test]
    public function every_collaboration_route_sits_behind_the_collaboration_capability_and_none_behind_the_area(): void
    {
        $names = [];

        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();

            if (! str_starts_with($name, 'collaboration.')) {
                continue;
            }

            $names[] = $name;
            $this->assertContains('module:collaboration', $route->gatherMiddleware(), "{$name} fora da capacidade.");
            $this->assertNotContains('module:accompaniment', $route->gatherMiddleware(), "{$name} ainda atrás da área.");
        }

        sort($names);
        $this->assertSame([
            'collaboration.requests.create', 'collaboration.requests.index', 'collaboration.requests.pick',
            'collaboration.requests.show', 'collaboration.requests.store', 'collaboration.requests.transition',
        ], $names);
    }

    #[Test]
    public function the_old_addresses_redirect_to_the_new_ones_with_their_parameters(): void
    {
        $request = $this->toColleague();

        $this->actAs($this->teacher, $this->school)->get('/acompanhamento/pedidos?separador=enviados')
            ->assertRedirect('/colaboracao/pedidos?separador=enviados');
        $this->actAs($this->teacher, $this->school)->get('/acompanhamento/pedidos/novo')->assertRedirect('/colaboracao/pedidos/novo');
        $this->actAs($this->teacher, $this->school)->get("/acompanhamento/pedidos/{$request->ulid}")->assertRedirect("/colaboracao/pedidos/{$request->ulid}");
        $this->actAs($this->teacher, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}/pedidos/novo?turma={$this->class->ulid}")
            ->assertRedirect("/colaboracao/alunos/{$this->student->ulid}/pedidos/novo?turma={$this->class->ulid}");

        // Um gesto enviado para o endereço antigo segue com o método e o corpo (307).
        $this->actAs($this->colleague, $this->school)->post("/acompanhamento/pedidos/{$request->ulid}/eventos", ['action' => 'accept'])
            ->assertStatus(307)
            ->assertRedirect("/colaboracao/pedidos/{$request->ulid}/eventos");
        $this->actAs($this->teacher, $this->school)->post("/acompanhamento/alunos/{$this->student->ulid}/pedidos", [])
            ->assertStatus(307);

        // O reencaminhamento não revela nada: a rota de destino decide (404 a quem não é parte).
        $this->actAs($this->support, $this->school)->get("/acompanhamento/pedidos/{$request->ulid}")->assertRedirect();
        $this->actAs($this->support, $this->school)->get("/colaboracao/pedidos/{$request->ulid}")->assertNotFound();

        // As outras páginas da área não foram apanhadas pelo reencaminhamento.
        $this->actAs($this->support, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertOk();
    }

    // ------------------------------------------------------------ o menu e a contagem

    #[Test]
    public function the_menu_has_one_collaboration_entry_and_the_count_lives_there(): void
    {
        $this->toColleague();

        $keys = $this->navKeys($this->colleague, $this->school);
        $this->assertSame(1, count(array_keys($keys, 'collaboration', true)));
        // Nenhuma entrada do menu aparece duas vezes.
        $this->assertSame($keys, array_values(array_unique($keys)));

        $shared = $this->props($this->colleague, $this->school, '/dashboard');
        $this->assertSame(1, $shared['collaborationRequestsAwaiting']);

        // A área EE/Inclusão continua a ser uma entrada à parte, só com a concessão.
        $this->assertContains('accompaniment', $keys);
        $this->grantAccompaniment($this->school, false);
        $without = $this->navKeys($this->colleague, $this->school);
        $this->assertNotContains('accompaniment', $without);
        $this->assertContains('collaboration', $without);
        $this->assertSame(1, $this->props($this->colleague, $this->school, '/dashboard')['collaborationRequestsAwaiting']);
    }

    #[Test]
    public function without_the_capability_there_is_no_entry_no_count_and_no_route(): void
    {
        $request = $this->toColleague();
        $this->overrideModule($this->school, 'collaboration', false);

        // (O contentor do teste é o mesmo do pedido anterior: as props partilhadas desse
        // pedido não podem passar para este.)
        Inertia::flushShared();
        $shared = $this->props($this->colleague, $this->school, '/dashboard');
        $this->assertArrayNotHasKey('collaborationRequestsAwaiting', $shared);
        $this->assertNotContains('collaboration', $this->navKeys($this->colleague, $this->school));

        $this->actAs($this->colleague, $this->school)->get('/colaboracao/pedidos')->assertForbidden();
        $this->actAs($this->colleague, $this->school)->get("/colaboracao/pedidos/{$request->ulid}")->assertForbidden();
        $this->act($this->colleague, $this->school, $request, 'accept')->assertForbidden();
        $this->assertSame(CollaborationRequestStatus::Sent, $this->fresh($this->school, $request)->status);
    }

    // ------------------------------------------------------------ instituição, por plano

    #[Test]
    public function an_institution_without_the_special_education_area_collaborates_from_a_class(): void
    {
        $this->grantAccompaniment($this->school, false);

        // Um pedido a um membro nomeado, com a turma como contexto: nada disto exige a área.
        $request = $this->toColleague();
        $this->assertSame(CollaborationRequestStatus::Sent, $request->status);

        $page = $this->props($this->colleague, $this->school, '/colaboracao/pedidos');
        $this->assertCount(1, $page['requests']);
        $this->assertFalse($page['area']['accompaniment']);
        $this->act($this->colleague, $this->school, $request, 'accept')->assertRedirect();
        $this->assertSame(CollaborationRequestStatus::Accepted, $this->fresh($this->school, $request)->status);

        // O que nasce de um acompanhamento continua a exigir a área: sem ela ninguém detém
        // uma responsabilidade, e quem acompanhava não tem o acompanhamento como contexto.
        $this->actAs($this->teacher, $this->school)
            ->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->requestPayload($this->class, ['recipient_type' => 'accompaniers']))
            ->assertSessionHasErrors('recipient_responsibility');
        $this->actAs($this->support, $this->school)->get("/colaboracao/alunos/{$this->student->ulid}/pedidos/novo")->assertNotFound();
    }

    #[Test]
    public function with_the_area_a_request_to_the_responsibility_and_the_accompaniment_context_still_work(): void
    {
        $toHolders = $this->sendRequest($this->teacher, $this->school, $this->student, $this->requestPayload($this->class, ['recipient_type' => 'accompaniers']));
        $this->assertSame(1, $this->props($this->support, $this->school, '/colaboracao/pedidos')['awaiting']);
        $this->assertTrue($this->props($this->support, $this->school, '/colaboracao/pedidos')['area']['accompaniment']);

        // Perdida a área, quem acompanhava deixa de ser destinatário; devolvida, volta a sê-lo.
        $this->grantAccompaniment($this->school, false);
        $this->assertSame(0, $this->props($this->support, $this->school, '/colaboracao/pedidos')['awaiting']);
        $this->actAs($this->support, $this->school)->get("/colaboracao/pedidos/{$toHolders->ulid}")->assertNotFound();

        $this->grantAccompaniment($this->school);
        $this->act($this->support, $this->school, $toHolders, 'accept')->assertRedirect();
    }

    #[Test]
    public function an_institution_on_base_receives_and_answers_but_does_not_initiate(): void
    {
        $request = $this->toColleague();
        $this->subscribeOrganizationTo($this->school, 'base');
        $this->grantAccompaniment($this->school, false);

        $this->assertTrue(app(Entitlements::class)->allowsFor($this->school, 'collaboration'));
        $this->assertFalse(app(Entitlements::class)->allowsFor($this->school, 'collaboration_initiate'));

        // Receber, ler, responder e acompanhar o compromisso: sim.
        $page = $this->props($this->colleague, $this->school, '/colaboracao/pedidos');
        $this->assertFalse($page['canCreate']);
        $this->assertCount(1, $page['requests']);
        $this->act($this->colleague, $this->school, $request, 'accept')->assertRedirect();
        $this->act($this->colleague, $this->school, $request, 'answer', ['note' => 'Resposta fictícia.'])->assertRedirect();

        // Quem pediu continua a seguir o seu pedido (nota de seguimento, prazo, retirar).
        $this->act($this->teacher, $this->school, $request, 'follow_up', ['note' => 'Nota fictícia.'])->assertRedirect();

        // Iniciar: não, em nenhuma das portas — 403 com o motivo, e nada é criado.
        $this->actAs($this->teacher, $this->school)->get('/colaboracao/pedidos/novo')->assertForbidden();
        $this->actAs($this->teacher, $this->school)->get("/colaboracao/alunos/{$this->student->ulid}/pedidos/novo?turma={$this->class->ulid}")->assertForbidden();
        $this->actAs($this->teacher, $this->school)
            ->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->requestPayload($this->class, ['recipient_id' => $this->colleague->id]))
            ->assertForbidden();
        $this->assertSame(1, $this->inTenant($this->school, fn () => CollaborationRequest::query()->count()));
    }

    #[Test]
    public function an_institution_on_pro_initiates_direct_requests(): void
    {
        $this->subscribeOrganizationTo($this->school, 'pro');
        $this->grantAccompaniment($this->school, false);

        $this->assertTrue($this->props($this->teacher, $this->school, '/colaboracao/pedidos')['canCreate']);
        $this->assertSame(CollaborationRequestStatus::Sent, $this->toColleague()->status);
    }

    // ------------------------------------------------------------ conta pessoal

    #[Test]
    public function a_personal_account_on_base_prepares_an_external_request_without_the_area(): void
    {
        $owner = User::factory()->create(['name' => 'Professora Pessoal Fictícia']);
        $personal = $owner->personalOrganization();
        $class = $this->makeClass($personal, '7.º A', [$owner->id => 'owner']);
        $student = $this->enrolled($personal, $class, 'Aluno Pessoal Fictício', number: 3);

        $this->assertTrue(app(Entitlements::class)->allowsFor($personal, 'collaboration'));
        $this->assertFalse(app(Entitlements::class)->allowsFor($personal, 'collaboration_initiate'));
        $this->assertFalse(app(Entitlements::class)->allowsFor($personal, 'accompaniment'));

        $this->assertContains('collaboration', $this->navKeys($owner, $personal));
        $this->assertNotContains('accompaniment', $this->navKeys($owner, $personal));

        $index = $this->props($owner, $personal, '/colaboracao/pedidos');
        $this->assertTrue($index['personal']);
        $this->assertTrue($index['canCreate']);
        $this->assertFalse($index['area']['accompaniment']);

        $pick = $this->props($owner, $personal, '/colaboracao/pedidos/novo');
        $this->assertCount(1, $pick['groups']);

        $request = $this->sendRequest($owner, $personal, $student, $this->requestPayload($class, [
            'recipient_type' => 'external', 'external_recipient' => 'PARA-QUEM-FICTICIO',
        ]));
        $this->assertSame(CollaborationRequestStatus::Prepared, $request->status);

        // O seguimento é manual, e todo dele.
        $this->actAs($owner, $personal)->post("/colaboracao/pedidos/{$request->ulid}/eventos", ['action' => 'mark_sent'])->assertRedirect();
        $this->assertSame(CollaborationRequestStatus::Sent, $this->inTenant($personal, fn () => CollaborationRequest::query()->whereKey($request->id)->firstOrFail()->status));

        // Numa conta pessoal não há pedidos diretos, seja qual for o plano.
        $this->actAs($owner, $personal)
            ->post("/colaboracao/alunos/{$student->ulid}/pedidos", $this->requestPayload($class, ['recipient_id' => $owner->id]))
            ->assertSessionHasErrors('recipient_type');
    }

    #[Test]
    public function a_personal_account_with_the_area_can_also_use_an_accompaniment_as_context(): void
    {
        [$owner, $personal] = $this->personalAccount('Professora Pessoal Com Área');
        $student = $this->unenrolled($personal, 'R. F.');
        $accompaniment = $this->accompany($personal, $student, $owner, $owner);

        $request = $this->sendRequest($owner, $personal, $student, $this->requestPayload('accompaniment:'.$accompaniment->ulid, [
            'recipient_type' => 'external', 'external_recipient' => 'PARA-QUEM-FICTICIO',
        ]));
        $this->assertSame($accompaniment->id, $request->context_accompaniment_id);

        // Sem a área, o contexto «acompanhamento» deixa de valer: lê, mas não age.
        $this->grantAccompaniment($personal, false);
        $this->actAs($owner, $personal)->get("/colaboracao/pedidos/{$request->ulid}")->assertOk();
        $this->actAs($owner, $personal)->post("/colaboracao/pedidos/{$request->ulid}/eventos", ['action' => 'mark_sent'])->assertForbidden();
        $this->actAs($owner, $personal)->get("/colaboracao/alunos/{$student->ulid}/pedidos/novo")->assertNotFound();
    }

    // ------------------------------------------------------------ sem regressão de privacidade

    #[Test]
    public function being_a_party_is_still_the_only_way_to_read_a_request_whatever_the_plan(): void
    {
        $request = $this->toColleague();
        [$outsider, $own] = $this->personalAccount('Profissional de Outra Conta');

        foreach ([[$this->head, $this->school], [$this->support, $this->school], [$outsider, $own]] as [$viewer, $organization]) {
            $this->actAs($viewer, $organization)->get("/colaboracao/pedidos/{$request->ulid}")->assertNotFound();
            $this->actAs($viewer, $organization)->post("/colaboracao/pedidos/{$request->ulid}/eventos", ['action' => 'not-an-action'])->assertNotFound();
        }

        // O título da página é genérico e a lista não leva texto livre.
        $response = $this->actAs($this->colleague, $this->school)->get('/colaboracao/pedidos')->assertOk();
        $this->assertStringNotContainsString('FINALIDADE', $this->propsJson($response));
    }
}
