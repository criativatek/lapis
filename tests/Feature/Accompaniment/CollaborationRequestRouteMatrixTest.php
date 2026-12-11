<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Organizations\RemoveOrganizationMember;
use App\Models\Accompaniment;
use App\Models\CollaborationRequest;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsCollaborationRequestFixtures;
use Tests\TestCase;

/**
 * A MATRIZ DAS ROTAS DOS PEDIDOS DE COLABORAÇÃO (E14): cada rota com `{student}` ou
 * `{collaborationRequest}` contra cada ator. Quem não alcança o aluno, ou não é parte do
 * pedido, recebe 404 — nunca 403, nunca um 422 que confirme que o pedido existe.
 *
 * Atores: outra organização; membro sem relação; o responsável da organização; o observador
 * da turma; outro professor da turma (coprofessor, não é parte); quem pede (titular da
 * turma); o membro nomeado destinatário (profissional de Educação Especial, sem relação com
 * o aluno); quem detém a responsabilidade pedida (acompanha o aluno, apoio direto).
 */
class CollaborationRequestRouteMatrixTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsCollaborationRequestFixtures;
    use RefreshDatabase;

    private User $head;

    private User $requester;

    private User $coTeacher;

    private User $observer;

    private User $recipient;

    private User $holder;

    private User $unrelated;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $holding;

    private CollaborationRequest $toMember;

    private CollaborationRequest $toHolders;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->requester = $this->plainUser('Diretora de Turma Fictícia');
        $this->coTeacher = $this->plainUser('Coprofessor Fictício');
        $this->observer = $this->plainUser('Observadora Fictícia');
        $this->recipient = $this->plainUser('Professora de Educação Especial Fictícia');
        $this->holder = $this->plainUser('Profissional de Apoio Fictício');
        $this->unrelated = $this->plainUser('Colega Sem Relação');

        $this->school = $this->institution($this->head, [$this->requester, $this->coTeacher, $this->observer, $this->recipient, $this->holder, $this->unrelated]);
        $this->class = $this->makeClass($this->school, '7.º A', [
            $this->requester->id => 'owner', $this->coTeacher->id => 'co_teacher', $this->observer->id => 'observer',
        ]);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluno Fictício Pedidos', number: 3);
        $this->holding = $this->accompany($this->school, $this->student, $this->holder, $this->head);

        $this->toMember = $this->sendRequest($this->requester, $this->school, $this->student, $this->requestPayload($this->class, ['recipient_id' => $this->recipient->id]));
        $this->toHolders = $this->sendRequest($this->requester, $this->school, $this->student, $this->requestPayload($this->class, [
            'recipient_type' => 'accompaniers', 'recipient_responsibility' => 'direct_support',
        ]));
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    private function routes(): array
    {
        $stu = $this->student->ulid;

        return [
            'create' => ['GET', "/acompanhamento/alunos/{$stu}/pedidos/novo", []],
            'store' => ['POST', "/acompanhamento/alunos/{$stu}/pedidos", $this->requestPayload($this->class, ['recipient_id' => $this->unrelated->id])],
            'show member' => ['GET', "/acompanhamento/pedidos/{$this->toMember->ulid}", []],
            'show holders' => ['GET', "/acompanhamento/pedidos/{$this->toHolders->ulid}", []],
            // Os gestos da 0.239.0, na mesma rota e ANTES de alguém aceitar (o pedido está `sent`):
            // alterar o prazo é de quem pede; cancelar o compromisso é de quem o assumiu, e ainda
            // ninguém assumiu — 403 às partes, 404 a quem não é parte.
            'change due member' => ['POST', "/acompanhamento/pedidos/{$this->toMember->ulid}/eventos", ['action' => 'change_due', 'due_on' => '2026-10-28']],
            'cancel member' => ['POST', "/acompanhamento/pedidos/{$this->toMember->ulid}/eventos", ['action' => 'cancel_commitment', 'note' => 'Motivo fictício.']],
            'accept member' => ['POST', "/acompanhamento/pedidos/{$this->toMember->ulid}/eventos", ['action' => 'accept']],
            'accept holders' => ['POST', "/acompanhamento/pedidos/{$this->toHolders->ulid}/eventos", ['action' => 'accept']],
        ];
    }

    /**
     * @param  array<string, int>  $expected
     */
    private function assertMatrix(User $actor, Organization $organization, array $expected): void
    {
        foreach ($this->routes() as $name => [$method, $uri, $data]) {
            $status = $this->actAs($actor, $organization)->call($method, $uri, $data)->getStatusCode();

            $this->assertSame($expected[$name], $status, "{$name} como {$actor->name} deu {$status}.");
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
    public function the_head_of_the_organization_reads_nothing_by_being_the_head(): void
    {
        $this->assertMatrix($this->head, $this->school, $this->allNotFound());
    }

    #[Test]
    public function an_observer_of_the_class_neither_requests_nor_reads(): void
    {
        $this->assertMatrix($this->observer, $this->school, $this->allNotFound());
    }

    #[Test]
    public function another_teacher_of_the_class_may_request_but_does_not_read_a_colleagues_requests(): void
    {
        $this->assertMatrix($this->coTeacher, $this->school, [
            'create' => 200, 'store' => 302,
            'show member' => 404, 'show holders' => 404, 'accept member' => 404, 'accept holders' => 404,
            'change due member' => 404, 'cancel member' => 404,
        ]);
    }

    #[Test]
    public function the_requester_reads_both_and_cannot_answer_their_own_request(): void
    {
        $this->assertMatrix($this->requester, $this->school, [
            'create' => 200, 'store' => 302,
            'show member' => 200, 'show holders' => 200, 'accept member' => 403, 'accept holders' => 403,
            'change due member' => 302, 'cancel member' => 403,
        ]);
        $this->assertSame('2026-10-28', $this->fresh($this->school, $this->toMember)->due_on?->toDateString());
    }

    #[Test]
    public function the_named_recipient_reads_and_answers_only_what_was_addressed_to_them_and_gains_no_access_to_the_student(): void
    {
        $this->assertMatrix($this->recipient, $this->school, [
            'create' => 404, 'store' => 404,
            'show member' => 200, 'show holders' => 404, 'accept member' => 302, 'accept holders' => 404,
            'change due member' => 403, 'cancel member' => 403,
        ]);

        // Being the recipient opens nothing else about the student.
        $this->actAs($this->recipient, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}")->assertNotFound();
        $this->actAs($this->recipient, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}/medidas")->assertNotFound();
        $this->actAs($this->recipient, $this->school)->get("/acompanhamento/alunos/{$this->student->ulid}/horario")->assertNotFound();
        $enrollment = $this->inTenant($this->school, fn () => $this->student->enrollments()->firstOrFail());
        $this->actAs($this->recipient, $this->school)->get("/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}")->assertForbidden();
    }

    #[Test]
    public function the_holder_of_the_responsibility_reads_and_answers_the_request_to_the_responsibility(): void
    {
        $this->assertMatrix($this->holder, $this->school, [
            'create' => 200, 'store' => 302,
            'show member' => 404, 'show holders' => 200, 'accept member' => 404, 'accept holders' => 302,
            'change due member' => 404, 'cancel member' => 404,
        ]);
    }

    #[Test]
    public function an_invalid_payload_from_someone_who_is_not_a_party_is_a_404_never_a_422(): void
    {
        $this->actAs($this->unrelated, $this->school)
            ->post("/acompanhamento/pedidos/{$this->toMember->ulid}/eventos", ['action' => 'not-an-action'])
            ->assertNotFound();
        $this->actAs($this->unrelated, $this->school)
            ->post("/acompanhamento/alunos/{$this->student->ulid}/pedidos", ['kind' => 'nope'])
            ->assertNotFound();
    }

    #[Test]
    public function ending_the_accompaniment_cuts_the_holder_off_an_unassigned_request_at_the_next_request(): void
    {
        $this->actAs($this->holder, $this->school)->get("/acompanhamento/pedidos/{$this->toHolders->ulid}")->assertOk();

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->holding->ulid}/terminar")->assertRedirect();

        $this->actAs($this->holder, $this->school)->get("/acompanhamento/pedidos/{$this->toHolders->ulid}")->assertNotFound();
        $this->act($this->holder, $this->school, $this->toHolders, 'accept')->assertNotFound();
    }

    #[Test]
    public function an_end_date_that_passes_withdraws_the_holders_reading_with_no_cache(): void
    {
        $this->holding->forceFill(['ends_on' => '2026-10-20'])->save();
        $this->actAs($this->holder, $this->school)->get("/acompanhamento/pedidos/{$this->toHolders->ulid}")->assertOk();

        $this->freezeToday('2026-10-21');

        $this->actAs($this->holder, $this->school)->get("/acompanhamento/pedidos/{$this->toHolders->ulid}")->assertNotFound();
    }

    #[Test]
    public function a_holder_who_accepted_keeps_the_history_but_loses_new_actions_when_the_accompaniment_ends(): void
    {
        $this->act($this->holder, $this->school, $this->toHolders, 'accept')->assertRedirect();

        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$this->holding->ulid}/terminar")->assertRedirect();

        $this->actAs($this->holder, $this->school)->get("/acompanhamento/pedidos/{$this->toHolders->ulid}")->assertOk();
        $this->act($this->holder, $this->school, $this->toHolders, 'answer', ['note' => 'Resposta fictícia.'])->assertForbidden();
    }

    #[Test]
    public function a_requester_who_no_longer_teaches_the_class_keeps_reading_but_cannot_act(): void
    {
        $this->inTenant($this->school, fn () => $this->class->teachers()->detach($this->requester->id));

        $this->actAs($this->requester, $this->school)->get("/acompanhamento/pedidos/{$this->toMember->ulid}")->assertOk();
        $this->act($this->requester, $this->school, $this->toMember, 'withdraw')->assertForbidden();
        $this->act($this->requester, $this->school, $this->toMember, 'follow_up', ['note' => 'Nota fictícia.'])->assertForbidden();
    }

    #[Test]
    public function a_removed_member_loses_the_organization_and_the_history_stays_with_its_author(): void
    {
        $this->act($this->recipient, $this->school, $this->toMember, 'accept')->assertRedirect();

        app(RemoveOrganizationMember::class)->remove($this->school, $this->head, $this->recipient);
        // The test reuses one container: the tenant of the previous request must not leak.
        app(CurrentOrganization::class)->forget();

        $response = $this->actAs($this->recipient, $this->school)->get("/acompanhamento/pedidos/{$this->toMember->ulid}");
        $this->assertNotSame(200, $response->getStatusCode());
        app(CurrentOrganization::class)->forget();
        $this->assertNotSame(302, $this->act($this->recipient, $this->school, $this->toMember, 'answer', ['note' => 'Resposta fictícia.'])->getStatusCode());

        $request = $this->fresh($this->school, $this->toMember);
        $this->assertSame($this->recipient->id, $request->assignee_id, 'The authorship is kept.');
    }
}
