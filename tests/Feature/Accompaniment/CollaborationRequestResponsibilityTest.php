<?php

namespace Tests\Feature\Accompaniment;

use App\Actions\Organizations\RemoveOrganizationMember;
use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestEvent;
use App\Models\CollaborationRequestStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsCollaborationRequestFixtures;
use Tests\TestCase;

/**
 * PEDIDOS A UMA RESPONSABILIDADE (decisões E14-2 e E14-7; docs/domain-model.md §10.23): a
 * indisponibilidade de um detentor deixa o pedido aberto aos restantes e só o fecha quando
 * todos os detentores atuais a indicaram; o cancelamento do compromisso devolve-o a «por
 * assumir»; quem já se pôs de fora não responde de novo nem o conta como pendente; e quem
 * assumiu e deixou de acompanhar o aluno pode ainda cancelar o compromisso — e só isso.
 * SÓ DADOS FICTÍCIOS. O relógio fixa-se ANTES de criar dados.
 */
class CollaborationRequestResponsibilityTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsCollaborationRequestFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $support;

    private User $tutor;

    private User $specialist;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $supporting;

    private Accompaniment $tutoring;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Diretora de Turma Fictícia');
        $this->support = $this->plainUser('Profissional de Apoio Fictício');
        $this->tutor = $this->plainUser('Tutora Fictícia');
        $this->specialist = $this->plainUser('Professora de Educação Especial Fictícia');

        $this->school = $this->institution($this->head, [$this->teacher, $this->support, $this->tutor, $this->specialist]);
        $this->class = $this->makeClass($this->school, '8.º B', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluna Fictícia Responsabilidades', number: 7);
        $this->supporting = $this->accompany($this->school, $this->student, $this->support, $this->head);
        $this->tutoring = $this->accompany($this->school, $this->student, $this->tutor, $this->head, ['responsibility' => 'tutoring']);
    }

    /**
     * Um pedido a quem acompanha o aluno (qualquer responsabilidade, salvo indicação).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function toHolders(array $overrides = []): CollaborationRequest
    {
        return $this->sendRequest($this->teacher, $this->school, $this->student, $this->requestPayload($this->class, $overrides + ['recipient_type' => 'accompaniers']));
    }

    /**
     * @return array<string, mixed>
     */
    private function props(User $viewer, string $uri): array
    {
        return AssertableInertia::fromTestResponse($this->actAs($viewer, $this->school)->get($uri)->assertOk())->toArray()['props'];
    }

    /**
     * @return array<string, mixed>
     */
    private function page(User $viewer, CollaborationRequest $request): array
    {
        return $this->props($viewer, "/acompanhamento/pedidos/{$request->ulid}")['request'];
    }

    private function awaiting(User $viewer): int
    {
        return (int) $this->props($viewer, '/acompanhamento/pedidos')['awaiting'];
    }

    private function endAccompaniment(Accompaniment $accompaniment): void
    {
        $this->actAs($this->head, $this->school)->post("/acompanhamento/{$accompaniment->ulid}/terminar")->assertRedirect();
    }

    // ------------------------------------------------------------ E14-2: indisponibilidade

    #[Test]
    public function one_holders_unavailability_leaves_the_request_open_to_the_others(): void
    {
        $request = $this->toHolders();
        $this->assertSame(1, $this->awaiting($this->support));
        $this->assertSame(1, $this->awaiting($this->tutor));

        // O motivo continua obrigatório.
        $this->act($this->support, $this->school, $request, 'unavailable')->assertSessionHasErrors('note');
        $this->act($this->support, $this->school, $request, 'unavailable', ['note' => 'MOTIVO-DO-APOIO-FICTICIO'])->assertSessionHasNoErrors()->assertRedirect();

        $after = $this->fresh($this->school, $request);
        $this->assertSame(CollaborationRequestStatus::Sent, $after->status);
        $this->assertNull($after->assignee_id);

        $event = $this->inTenant($this->school, fn () => CollaborationRequestEvent::query()->where('collaboration_request_id', $request->id)->orderByDesc('id')->firstOrFail());
        $this->assertSame('unavailable', $event->type->value);
        $this->assertSame($this->support->id, $event->actor_id);
        $this->assertSame(CollaborationRequestStatus::Sent, $event->from_status);
        $this->assertNull($event->to_status);

        // Quem a indicou deixa de o ter como pendente, não responde de novo, mas continua a lê-lo.
        $this->assertSame(0, $this->awaiting($this->support));
        $mine = $this->page($this->support, $request);
        $this->assertSame([], $mine['actions']);
        $this->assertStringContainsString('Indicou indisponibilidade', (string) $mine['blocked_reason']);
        $this->act($this->support, $this->school, $request, 'accept')->assertForbidden();
        $this->act($this->support, $this->school, $request, 'unavailable', ['note' => 'Outra vez.'])->assertForbidden();
        $row = collect($this->props($this->support, '/acompanhamento/pedidos')['requests'])->firstWhere('ulid', $request->ulid);
        $this->assertTrue($row['declined_by_me']);
        $this->assertFalse($row['awaiting_me']);

        // Para a outra detentora nada mudou: continua pendente e pode responder.
        $this->assertSame(1, $this->awaiting($this->tutor));
        $this->assertSame(['accept', 'unavailable', 'propose_alternative'], $this->page($this->tutor, $request)['actions']);
        $theirs = collect($this->props($this->tutor, '/acompanhamento/pedidos')['requests'])->firstWhere('ulid', $request->ulid);
        $this->assertTrue($theirs['awaiting_me']);
        $this->assertFalse($theirs['declined_by_me']);

        // Quem pede vê quem indicou indisponibilidade, o motivo, e que o pedido continua aberto.
        $requester = $this->page($this->teacher, $request);
        $this->assertSame('sent', $requester['status']);
        $last = $requester['events'][count($requester['events']) - 1];
        $this->assertSame('Profissional de Apoio Fictício', $last['actor']);
        $this->assertSame('MOTIVO-DO-APOIO-FICTICIO', $last['note']);
        $this->assertStringContainsString('continua aberto', (string) $last['detail']);

        // A auditoria leva só códigos.
        $audit = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'collaboration_request.transitioned')->orderByDesc('id')->firstOrFail());
        $this->assertSame('unavailable', $audit->properties['action']);
        $this->assertTrue($audit->properties['left_open']);
        $this->assertStringNotContainsString('MOTIVO', (string) json_encode([$audit->summary, $audit->properties]));
    }

    #[Test]
    public function the_request_closes_only_when_every_current_holder_said_unavailable(): void
    {
        $request = $this->toHolders();

        $this->act($this->support, $this->school, $request, 'unavailable', ['note' => 'Motivo um.'])->assertRedirect();
        $this->assertSame(CollaborationRequestStatus::Sent, $this->fresh($this->school, $request)->status);

        $this->act($this->tutor, $this->school, $request, 'unavailable', ['note' => 'Motivo dois.'])->assertRedirect();

        $after = $this->fresh($this->school, $request);
        $this->assertSame(CollaborationRequestStatus::Unavailable, $after->status);
        $this->assertNull($after->assignee_id);

        $page = $this->page($this->teacher, $request);
        $this->assertSame('closed', $page['phase']);
        $this->assertSame(['Motivo um.', 'Motivo dois.'], array_slice(array_column($page['events'], 'note'), 1));
        $this->assertNotNull($page['events'][1]['detail']);
        $this->assertNull($page['events'][2]['detail']);

        // Fechado: ninguém faz mais nada, e deixou de contar.
        $this->act($this->tutor, $this->school, $request, 'accept')->assertForbidden();
        $this->assertSame(0, $this->awaiting($this->tutor));
    }

    #[Test]
    public function a_request_to_one_responsibility_with_a_single_holder_closes_at_once(): void
    {
        $request = $this->toHolders(['recipient_responsibility' => 'tutoring']);

        $this->act($this->tutor, $this->school, $request, 'unavailable', ['note' => 'Motivo fictício.'])->assertRedirect();

        $this->assertSame(CollaborationRequestStatus::Unavailable, $this->fresh($this->school, $request)->status);
    }

    #[Test]
    public function the_holder_who_declined_keeps_reading_after_another_takes_it_on(): void
    {
        $request = $this->toHolders();
        $this->act($this->support, $this->school, $request, 'unavailable', ['note' => 'Motivo fictício.'])->assertRedirect();
        $this->act($this->tutor, $this->school, $request, 'accept')->assertRedirect();

        $this->assertSame($this->tutor->id, $this->fresh($this->school, $request)->assignee_id);

        $page = $this->page($this->support, $request);
        $this->assertSame([], $page['actions']);
        $this->assertSame('accepted', $page['status']);
        $this->assertNotNull(collect($this->props($this->support, '/acompanhamento/pedidos')['requests'])->firstWhere('ulid', $request->ulid));
        $this->act($this->support, $this->school, $request, 'answer', ['note' => 'Resposta fictícia.'])->assertForbidden();
    }

    #[Test]
    public function someone_who_starts_accompanying_later_sees_the_request_while_it_is_open(): void
    {
        $request = $this->toHolders();
        $this->act($this->support, $this->school, $request, 'unavailable', ['note' => 'Motivo fictício.'])->assertRedirect();

        $this->actAs($this->specialist, $this->school)->get("/acompanhamento/pedidos/{$request->ulid}")->assertNotFound();

        $this->accompany($this->school, $this->student, $this->specialist, $this->head, ['responsibility' => 'consultation']);

        $this->assertSame(1, $this->awaiting($this->specialist));
        $this->act($this->specialist, $this->school, $request, 'accept')->assertRedirect();
        $this->assertSame($this->specialist->id, $this->fresh($this->school, $request)->assignee_id);
    }

    #[Test]
    public function the_requester_can_still_withdraw_a_request_some_holders_declined(): void
    {
        $request = $this->toHolders();
        $this->act($this->support, $this->school, $request, 'unavailable', ['note' => 'Motivo fictício.'])->assertRedirect();

        $this->act($this->teacher, $this->school, $request, 'withdraw')->assertRedirect();

        $this->assertSame(CollaborationRequestStatus::Withdrawn, $this->fresh($this->school, $request)->status);
        $this->assertSame(0, $this->awaiting($this->tutor));
    }

    #[Test]
    public function a_request_to_a_named_member_still_closes_with_their_unavailability(): void
    {
        $request = $this->sendRequest($this->teacher, $this->school, $this->student, $this->requestPayload($this->class, ['recipient_id' => $this->specialist->id]));

        $this->act($this->specialist, $this->school, $request, 'unavailable', ['note' => 'Motivo fictício.'])->assertRedirect();

        $after = $this->fresh($this->school, $request);
        $this->assertSame(CollaborationRequestStatus::Unavailable, $after->status);
        $this->assertSame($this->specialist->id, $after->assignee_id);
    }

    // ------------------------------------------------------------ E14-2: cancelar o compromisso

    #[Test]
    public function cancelling_a_commitment_reopens_a_request_to_a_responsibility_for_the_other_holders(): void
    {
        $request = $this->toHolders();
        $this->act($this->tutor, $this->school, $request, 'accept')->assertRedirect();
        $this->assertSame(0, $this->awaiting($this->support));

        $this->act($this->tutor, $this->school, $request, 'cancel_commitment', ['note' => 'MOTIVO-DO-CANCELAMENTO-FICTICIO'])->assertSessionHasNoErrors()->assertRedirect();

        $after = $this->fresh($this->school, $request);
        $this->assertSame(CollaborationRequestStatus::Sent, $after->status);
        $this->assertNull($after->assignee_id);

        $event = $this->inTenant($this->school, fn () => CollaborationRequestEvent::query()->where('collaboration_request_id', $request->id)->orderByDesc('id')->firstOrFail());
        $this->assertSame('commitment_cancelled', $event->type->value);
        $this->assertSame(CollaborationRequestStatus::Accepted, $event->from_status);
        $this->assertSame(CollaborationRequestStatus::Sent, $event->to_status);

        // Quem cancelou não o volta a assumir; o outro detentor volta a tê-lo pendente.
        $this->act($this->tutor, $this->school, $request, 'accept')->assertForbidden();
        $this->assertSame(0, $this->awaiting($this->tutor));
        $this->assertSame(1, $this->awaiting($this->support));

        $requester = $this->page($this->teacher, $request);
        $last = $requester['events'][count($requester['events']) - 1];
        $this->assertSame('MOTIVO-DO-CANCELAMENTO-FICTICIO', $last['note']);
        $this->assertStringContainsString('voltou a ficar por assumir', (string) $last['detail']);
        $this->assertSame('request', $requester['phase']);

        $this->act($this->support, $this->school, $request, 'accept')->assertRedirect();
        $this->assertSame($this->support->id, $this->fresh($this->school, $request)->assignee_id);
    }

    #[Test]
    public function cancelling_closes_the_request_when_every_other_holder_had_already_declined(): void
    {
        $request = $this->toHolders();
        $this->act($this->support, $this->school, $request, 'unavailable', ['note' => 'Motivo um.'])->assertRedirect();
        $this->act($this->tutor, $this->school, $request, 'accept')->assertRedirect();

        $this->act($this->tutor, $this->school, $request, 'cancel_commitment', ['note' => 'Motivo dois.'])->assertRedirect();

        $after = $this->fresh($this->school, $request);
        $this->assertSame(CollaborationRequestStatus::Unavailable, $after->status);
        $this->assertNull($after->assignee_id);
    }

    // ------------------------------------------------------------ E14-7: quem assumiu e perdeu a relação

    #[Test]
    public function who_took_it_on_and_stopped_accompanying_can_still_cancel_the_commitment_and_nothing_else(): void
    {
        $request = $this->toHolders();
        $this->act($this->support, $this->school, $request, 'accept')->assertRedirect();
        $this->endAccompaniment($this->supporting);

        $page = $this->page($this->support, $request);
        $this->assertSame(['cancel_commitment'], $page['actions']);
        $this->assertStringContainsString('cancelar o compromisso', (string) $page['blocked_reason']);

        $this->act($this->support, $this->school, $request, 'answer', ['note' => 'Resposta fictícia.'])->assertForbidden();
        $this->act($this->support, $this->school, $request, 'cancel_commitment')->assertSessionHasErrors('note');
        $this->act($this->support, $this->school, $request, 'cancel_commitment', ['note' => 'Deixei de acompanhar a aluna.'])->assertSessionHasNoErrors()->assertRedirect();

        // Volta a ficar aberto a quem ainda acompanha (a tutora).
        $after = $this->fresh($this->school, $request);
        $this->assertSame(CollaborationRequestStatus::Sent, $after->status);
        $this->assertNull($after->assignee_id);
        $this->assertSame(1, $this->awaiting($this->tutor));

        // Quem cancelou continua a ler a história; já não faz nada.
        $this->assertSame([], $this->page($this->support, $request)['actions']);
    }

    #[Test]
    public function with_nobody_left_to_take_it_the_cancellation_closes_the_request(): void
    {
        $request = $this->toHolders(['recipient_responsibility' => 'direct_support']);
        $this->act($this->support, $this->school, $request, 'accept')->assertRedirect();
        $this->endAccompaniment($this->supporting);

        $this->act($this->support, $this->school, $request, 'cancel_commitment', ['note' => 'Deixei de acompanhar a aluna.'])->assertRedirect();

        $this->assertSame(CollaborationRequestStatus::Unavailable, $this->fresh($this->school, $request)->status);
    }

    #[Test]
    public function after_answering_a_holder_who_stopped_accompanying_can_do_nothing(): void
    {
        $request = $this->toHolders();
        $this->act($this->support, $this->school, $request, 'accept')->assertRedirect();
        $this->act($this->support, $this->school, $request, 'answer', ['note' => 'Resposta fictícia.'])->assertRedirect();
        $this->endAccompaniment($this->supporting);

        $this->assertSame([], $this->page($this->support, $request)['actions']);
        $this->act($this->support, $this->school, $request, 'cancel_commitment', ['note' => 'Motivo fictício.'])->assertForbidden();
        $this->act($this->support, $this->school, $request, 'complete')->assertForbidden();
    }

    #[Test]
    public function someone_removed_from_the_organization_cannot_cancel(): void
    {
        $request = $this->toHolders();
        $this->act($this->support, $this->school, $request, 'accept')->assertRedirect();

        app(RemoveOrganizationMember::class)->remove($this->school, $this->head, $this->support);
        // O teste reutiliza um contentor: o inquilino do pedido anterior não pode passar.
        app(CurrentOrganization::class)->forget();

        $status = $this->act($this->support, $this->school, $request, 'cancel_commitment', ['note' => 'Motivo fictício.'])->getStatusCode();

        $this->assertNotSame(302, $status);
        $this->assertSame(CollaborationRequestStatus::Accepted, $this->fresh($this->school, $request)->status);
    }
}
