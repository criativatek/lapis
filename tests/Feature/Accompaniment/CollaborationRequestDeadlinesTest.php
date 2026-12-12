<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestEvent;
use App\Models\CollaborationRequestStatus;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsCollaborationRequestFixtures;
use Tests\TestCase;

/**
 * PRAZOS, ALTERAÇÕES E CANCELAMENTOS dos pedidos de colaboração (E14; docs/domain-model.md
 * §10.23): a etiqueta derivada do prazo (calculada com o dia da organização, sem lembretes),
 * a pendência da «Visão geral» que é só uma contagem, quem assumiu a cancelar o compromisso
 * (com o motivo) e quem pede a alterar ou a retirar o prazo — cada gesto um evento.
 * SÓ DADOS FICTÍCIOS. O relógio fixa-se em 2026-10-15 ANTES de criar dados; quando um teste
 * precisa de um prazo ultrapassado, avança o relógio DEPOIS (nunca recua para antes dos dados).
 */
class CollaborationRequestDeadlinesTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsCollaborationRequestFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $specialist;

    private User $support;

    private User $unrelated;

    private Organization $school;

    private SchoolClass $class;

    private Student $student;

    private Accompaniment $supporting;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();

        $this->head = $this->plainUser('Responsável Fictícia');
        $this->teacher = $this->plainUser('Diretora de Turma Fictícia');
        $this->specialist = $this->plainUser('Professora de Educação Especial Fictícia');
        $this->support = $this->plainUser('Profissional de Apoio Fictício');
        $this->unrelated = $this->plainUser('Membro Sem Relação Fictício');

        $this->school = $this->institution($this->head, [$this->teacher, $this->specialist, $this->support, $this->unrelated]);
        $this->class = $this->makeClass($this->school, '8.º B', [$this->teacher->id => 'owner']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluna Fictícia Prazos', number: 7);
        $this->supporting = $this->accompany($this->school, $this->student, $this->support, $this->head);
    }

    private function toSpecialist(array $overrides = []): CollaborationRequest
    {
        return $this->sendRequest($this->teacher, $this->school, $this->student, $this->requestPayload($this->class, $overrides + ['recipient_id' => $this->specialist->id]));
    }

    /**
     * @return array<string, mixed>
     */
    private function props(User $viewer, string $uri): array
    {
        return AssertableInertia::fromTestResponse($this->actAs($viewer, $this->school)->get($uri)->assertOk())->toArray()['props'];
    }

    /**
     * @return list<string>
     */
    private function eventTypes(CollaborationRequest $request): array
    {
        return $this->inTenant($this->school, fn () => CollaborationRequestEvent::query()
            ->where('collaboration_request_id', $request->id)->orderBy('id')->get()
            ->map(fn (CollaborationRequestEvent $event): string => $event->type->value)->all());
    }

    // ------------------------------------------------------------ cancelar o compromisso

    #[Test]
    public function who_took_the_request_on_cancels_the_commitment_with_a_reason_and_the_requester_sees_it(): void
    {
        $request = $this->toSpecialist();
        $this->act($this->specialist, $this->school, $request, 'accept')->assertRedirect();

        $this->assertSame(['answer', 'cancel_commitment'], $this->props($this->specialist, "/acompanhamento/pedidos/{$request->ulid}")['request']['actions']);

        // O motivo é obrigatório.
        $this->act($this->specialist, $this->school, $request, 'cancel_commitment')->assertSessionHasErrors('note');
        $this->assertSame(CollaborationRequestStatus::Accepted, $this->fresh($this->school, $request)->status);

        $this->act($this->specialist, $this->school, $request, 'cancel_commitment', ['note' => 'MOTIVO-DO-CANCELAMENTO-FICTICIO'])->assertRedirect();

        $after = $this->fresh($this->school, $request);
        $this->assertSame(CollaborationRequestStatus::Unavailable, $after->status);
        $this->assertSame($this->specialist->id, $after->assignee_id);
        $this->assertSame(['created', 'accepted', 'commitment_cancelled'], $this->eventTypes($request));

        $event = $this->inTenant($this->school, fn () => CollaborationRequestEvent::query()->where('collaboration_request_id', $request->id)->orderByDesc('id')->firstOrFail());
        $this->assertSame(CollaborationRequestStatus::Accepted, $event->from_status);
        $this->assertSame(CollaborationRequestStatus::Unavailable, $event->to_status);
        $this->assertSame($this->specialist->id, $event->actor_id);
        // A nota é cifrada em repouso.
        $this->assertStringNotContainsString('MOTIVO-DO-CANCELAMENTO', (string) DB::table('collaboration_request_events')->pluck('note')->implode('|'));

        // Quem pede vê-o no histórico e na lista.
        $page = $this->props($this->teacher, "/acompanhamento/pedidos/{$request->ulid}")['request'];
        $last = $page['events'][count($page['events']) - 1];
        $this->assertSame('commitment_cancelled', $last['type']);
        $this->assertSame('Compromisso cancelado', $last['label']);
        $this->assertSame('MOTIVO-DO-CANCELAMENTO-FICTICIO', $last['note']);
        $this->assertSame('closed', $page['phase']);

        $row = $this->props($this->teacher, '/acompanhamento/pedidos?separador=enviados')['requests'][0];
        $this->assertSame('unavailable', $row['status']);

        // A auditoria leva só códigos.
        $audit = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'collaboration_request.transitioned')->orderByDesc('id')->firstOrFail());
        $this->assertSame('cancel_commitment', $audit->properties['action']);
        $this->assertStringNotContainsString('MOTIVO', (string) json_encode([$audit->summary, $audit->properties]));
    }

    #[Test]
    public function only_who_took_it_on_cancels_and_only_while_it_is_accepted(): void
    {
        $request = $this->toSpecialist();
        $note = ['note' => 'Motivo fictício.'];

        // Ainda por assumir: não há compromisso para cancelar.
        $this->act($this->specialist, $this->school, $request, 'cancel_commitment', $note)->assertForbidden();

        $this->act($this->specialist, $this->school, $request, 'accept')->assertRedirect();

        // Quem pede é parte mas não é quem assumiu: 403. Quem não é parte: 404 — também com um
        // pedido inválido (nunca um 422 que confirme que o pedido existe).
        $this->act($this->teacher, $this->school, $request, 'cancel_commitment', $note)->assertForbidden();
        $this->act($this->unrelated, $this->school, $request, 'cancel_commitment', $note)->assertNotFound();
        $this->act($this->unrelated, $this->school, $request, 'cancel_commitment')->assertNotFound();
        $this->act($this->head, $this->school, $request, 'cancel_commitment', $note)->assertNotFound();

        // Depois de responder já não é um compromisso por cumprir: conclui-se.
        $this->act($this->specialist, $this->school, $request, 'answer', ['note' => 'Resposta fictícia.'])->assertRedirect();
        $this->act($this->specialist, $this->school, $request, 'cancel_commitment', $note)->assertForbidden();

        $this->assertSame(CollaborationRequestStatus::Answered, $this->fresh($this->school, $request)->status);
    }

    #[Test]
    public function a_holder_who_no_longer_accompanies_can_still_cancel_but_not_answer(): void
    {
        $request = $this->sendRequest($this->teacher, $this->school, $this->student, $this->requestPayload($this->class, ['recipient_type' => 'accompaniers']));
        $this->act($this->support, $this->school, $request, 'accept')->assertRedirect();

        $this->inTenant($this->school, fn () => $this->supporting->forceFill(['ends_on' => '2026-10-14', 'ended_at' => now()])->save());

        // Decisão E14-7 (0.241.0): pode ainda cancelar o compromisso, e só isso. A matriz
        // completa está em CollaborationRequestResponsibilityTest.
        $this->act($this->support, $this->school, $request, 'answer', ['note' => 'Resposta fictícia.'])->assertForbidden();
        $this->act($this->support, $this->school, $request, 'cancel_commitment', ['note' => 'Motivo fictício.'])->assertRedirect();
    }

    // ------------------------------------------------------------ alterar o prazo

    #[Test]
    public function the_requester_changes_sets_and_removes_the_due_date_and_both_parties_read_it_in_the_history(): void
    {
        $request = $this->toSpecialist(['due_on' => '2026-10-30']);

        $this->act($this->teacher, $this->school, $request, 'change_due', ['due_on' => '2026-11-05', 'note' => 'TEXTO-LIVRE-IGNORADO'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('2026-11-05', $this->fresh($this->school, $request)->due_on?->toDateString());
        $this->assertSame(CollaborationRequestStatus::Sent, $this->fresh($this->school, $request)->status);

        $this->act($this->teacher, $this->school, $request, 'change_due', ['due_on' => null])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($this->fresh($this->school, $request)->due_on);

        $this->act($this->teacher, $this->school, $request, 'change_due', ['due_on' => '2026-10-15'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame('2026-10-15', $this->fresh($this->school, $request)->due_on?->toDateString());

        $this->assertSame(['created', 'due_changed', 'due_changed', 'due_changed'], $this->eventTypes($request));

        foreach ([$this->teacher, $this->specialist] as $party) {
            $events = $this->props($party, "/acompanhamento/pedidos/{$request->ulid}")['request']['events'];
            $this->assertSame([
                null,
                'Prazo alterado de 30/10/2026 para 05/11/2026.',
                'Prazo retirado (era 05/11/2026).',
                'Prazo definido: 15/10/2026.',
            ], array_column($events, 'note'));
            $this->assertSame('Prazo alterado', $events[1]['label']);
            // Não muda o estado.
            $this->assertNull($events[1]['to_status_label']);
        }

        // A auditoria tem o seu próprio código, sem datas nem texto.
        $audit = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'collaboration_request.due_changed')->orderBy('id')->get());
        $this->assertCount(3, $audit);
        $this->assertSame([true, false, true], $audit->map(fn (AuditEvent $event) => $event->properties['has_due_on'])->all());
        $this->assertFalse($audit[0]->properties['has_note']);
        $this->assertStringNotContainsString('TEXTO-LIVRE', (string) json_encode($audit->map(fn (AuditEvent $event) => [$event->summary, $event->properties])->all()));
    }

    #[Test]
    public function a_due_date_cannot_go_back_before_today_nor_be_changed_to_itself(): void
    {
        $request = $this->toSpecialist(['due_on' => '2026-10-30']);

        $this->act($this->teacher, $this->school, $request, 'change_due', ['due_on' => '2026-10-14'])->assertSessionHasErrors('due_on');
        $this->act($this->teacher, $this->school, $request, 'change_due', ['due_on' => '2026-10-30'])->assertSessionHasErrors('due_on');
        $this->act($this->teacher, $this->school, $request, 'change_due', ['due_on' => '30/10/2026'])->assertSessionHasErrors('due_on');

        $without = $this->toSpecialist();
        $this->act($this->teacher, $this->school, $without, 'change_due', ['due_on' => null])->assertSessionHasErrors('due_on');

        $this->assertSame('2026-10-30', $this->fresh($this->school, $request)->due_on?->toDateString());
        $this->assertSame(['created'], $this->eventTypes($request));
    }

    #[Test]
    public function only_the_requester_changes_the_due_date_and_only_while_the_request_is_open(): void
    {
        $request = $this->toSpecialist(['due_on' => '2026-10-30']);
        $data = ['due_on' => '2026-11-05'];

        // Quem recebe é parte: 403. Quem não é parte: 404, também com dados inválidos.
        $this->act($this->specialist, $this->school, $request, 'change_due', $data)->assertForbidden();
        $this->act($this->unrelated, $this->school, $request, 'change_due', $data)->assertNotFound();
        $this->act($this->unrelated, $this->school, $request, 'change_due', ['due_on' => 'ontem'])->assertNotFound();

        // Num compromisso assumido o prazo ainda é de quem pede.
        $this->act($this->specialist, $this->school, $request, 'accept')->assertRedirect();
        $this->act($this->teacher, $this->school, $request, 'change_due', $data)->assertRedirect();
        $this->assertSame('2026-11-05', $this->fresh($this->school, $request)->due_on?->toDateString());

        // Fechado (retirado): nada mais muda.
        $this->act($this->teacher, $this->school, $request, 'withdraw')->assertRedirect();
        $this->act($this->teacher, $this->school, $request, 'change_due', ['due_on' => '2026-11-10'])->assertForbidden();
        $this->assertSame('2026-11-05', $this->fresh($this->school, $request)->due_on?->toDateString());
    }

    #[Test]
    public function a_requester_who_no_longer_teaches_the_class_cannot_change_the_due_date(): void
    {
        $request = $this->toSpecialist(['due_on' => '2026-10-30']);
        $this->inTenant($this->school, fn () => $this->class->teachers()->detach($this->teacher->id));

        $this->act($this->teacher, $this->school, $request, 'change_due', ['due_on' => '2026-11-05'])->assertForbidden();
    }

    #[Test]
    public function the_due_date_of_an_external_request_changes_too(): void
    {
        [$owner, $personal] = $this->personalAccount('Professora Pessoal Fictícia');
        $class = $this->makeClass($personal, '7.º A', [$owner->id => 'owner']);
        $student = $this->enrolled($personal, $class, 'Aluno Pessoal Fictício', number: 3);
        $request = $this->sendRequest($owner, $personal, $student, $this->requestPayload($class, [
            'recipient_type' => 'external', 'external_recipient' => 'PARA-QUEM-FICTICIO',
        ]));

        $this->actAs($owner, $personal)->post("/acompanhamento/pedidos/{$request->ulid}/eventos", ['action' => 'change_due', 'due_on' => '2026-10-20'])->assertRedirect();

        $after = $this->inTenant($personal, fn () => CollaborationRequest::query()->whereKey($request->id)->firstOrFail());
        $this->assertSame('2026-10-20', $after->due_on?->toDateString());
        $this->assertSame(CollaborationRequestStatus::Prepared, $after->status);
    }

    // ------------------------------------------------------------ a etiqueta derivada

    #[Test]
    public function the_deadline_label_is_derived_from_the_organizations_day_and_only_on_open_requests(): void
    {
        $none = $this->toSpecialist();
        $far = $this->toSpecialist(['due_on' => '2026-10-23']);
        $week = $this->toSpecialist(['due_on' => '2026-10-22']);
        $five = $this->toSpecialist(['due_on' => '2026-10-20']);
        $tomorrow = $this->toSpecialist(['due_on' => '2026-10-16']);
        $today = $this->toSpecialist(['due_on' => '2026-10-15']);
        $closed = $this->toSpecialist(['due_on' => '2026-10-15']);
        $this->act($this->teacher, $this->school, $closed, 'withdraw')->assertRedirect();

        $rows = collect($this->props($this->teacher, '/acompanhamento/pedidos?separador=enviados')['requests'])->keyBy('ulid');

        $this->assertNull($rows[$none->ulid]['deadline']);
        $this->assertNull($rows[$far->ulid]['deadline']);
        $this->assertNull($rows[$closed->ulid]['deadline']);
        $this->assertSame(['state' => 'soon', 'days' => 7, 'label' => 'Prazo em 7 dias'], $rows[$week->ulid]['deadline']);
        $this->assertSame(['state' => 'soon', 'days' => 5, 'label' => 'Prazo em 5 dias'], $rows[$five->ulid]['deadline']);
        $this->assertSame(['state' => 'soon', 'days' => 1, 'label' => 'Prazo amanhã'], $rows[$tomorrow->ulid]['deadline']);
        $this->assertSame(['state' => 'today', 'days' => 0, 'label' => 'Prazo hoje'], $rows[$today->ulid]['deadline']);

        // Os que têm a etiqueta sobem ao topo, o prazo mais próximo primeiro; os outros ficam
        // pelos de movimento mais recente.
        $this->assertSame([$today->ulid, $tomorrow->ulid, $five->ulid, $week->ulid], $rows->keys()->take(4)->all());

        // Quem recebe vê a mesma etiqueta, na lista e na página.
        $received = collect($this->props($this->specialist, '/acompanhamento/pedidos')['requests'])->keyBy('ulid');
        $this->assertSame('Prazo hoje', $received[$today->ulid]['deadline']['label']);
        $page = $this->props($this->specialist, "/acompanhamento/pedidos/{$five->ulid}")['request'];
        $this->assertSame('Prazo em 5 dias', $page['deadline']['label']);
        $this->assertSame('2026-10-15', $page['today']);

        // O dia avança DEPOIS de os dados existirem: o prazo passa.
        $this->travelTo(Carbon::parse('2026-10-21 10:00:00'));

        $later = collect($this->props($this->teacher, '/acompanhamento/pedidos?separador=enviados')['requests'])->keyBy('ulid');
        $this->assertSame(['state' => 'overdue', 'days' => -1, 'label' => 'Prazo ultrapassado'], $later[$five->ulid]['deadline']);
        $this->assertSame('Prazo amanhã', $later[$week->ulid]['deadline']['label']);
        $this->assertSame('Prazo em 2 dias', $later[$far->ulid]['deadline']['label']);
        $this->assertNull($later[$closed->ulid]['deadline']);
        // O mais antigo à cabeça.
        $this->assertSame($today->ulid, $later->keys()->first());
    }

    #[Test]
    public function the_organizations_day_decides_the_label_not_the_servers(): void
    {
        $request = $this->toSpecialist(['due_on' => '2026-10-16']);

        // 23:30 UTC de dia 15 já é dia 16 em Lisboa (hora de verão): «Prazo hoje».
        $this->travelTo(Carbon::parse('2026-10-15 23:30:00', 'UTC'));

        $row = collect($this->props($this->teacher, '/acompanhamento/pedidos?separador=enviados')['requests'])->firstWhere('ulid', $request->ulid);
        $this->assertSame('Prazo hoje', $row['deadline']['label']);
    }

    // ------------------------------------------------------------ a Visão geral

    #[Test]
    public function the_overview_carries_only_counts_of_deadlines_and_nothing_is_sent(): void
    {
        Mail::fake();
        Notification::fake();

        // Um compromisso do especialista com o prazo a chegar; outro distante; um por assumir.
        $soon = $this->toSpecialist(['due_on' => '2026-10-20']);
        $far = $this->toSpecialist(['due_on' => '2026-11-30']);
        $this->toSpecialist(['due_on' => '2026-10-16']);
        $this->act($this->specialist, $this->school, $soon, 'accept')->assertRedirect();
        $this->act($this->specialist, $this->school, $far, 'accept')->assertRedirect();

        $specialist = $this->props($this->specialist, '/acompanhamento');
        $this->assertSame(1, $specialist['requestDeadlines']['commitments']);
        $this->assertSame(0, $specialist['requestDeadlines']['overdue_sent']);
        $this->assertSame(['commitments', 'overdue_sent', 'commitments_href', 'sent_href'], array_keys($specialist['requestDeadlines']));

        // Quem pede: nada ultrapassado ainda.
        $this->assertNull($this->props($this->teacher, '/acompanhamento')['requestDeadlines']);

        // A contagem da navegação não muda com os prazos: o único por assumir.
        $this->assertSame(1, $specialist['collaborationRequestsAwaiting']);

        $this->travelTo(Carbon::parse('2026-10-21 10:00:00'));

        $teacher = $this->actAs($this->teacher, $this->school)->get('/acompanhamento')->assertOk();
        $counts = AssertableInertia::fromTestResponse($teacher)->toArray()['props']['requestDeadlines'];
        // Dois pedidos seus abertos com o prazo ultrapassado (20/10 e 16/10); o de 30/11 não.
        $this->assertSame(2, $counts['overdue_sent']);
        $this->assertSame(0, $counts['commitments']);
        // Só números: nem o aluno, nem o texto.
        $json = (string) json_encode($counts, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('Aluna', $json);
        $this->assertStringNotContainsString('FINALIDADE', $json);
        $this->assertStringNotContainsString($this->student->ulid, $json);

        // O compromisso ultrapassado continua a contar para quem o assumiu.
        $this->assertSame(1, $this->props($this->specialist, '/acompanhamento')['requestDeadlines']['commitments']);

        // Um compromisso respondido também é um compromisso; concluído deixa de contar.
        $this->act($this->specialist, $this->school, $soon, 'answer', ['note' => 'Resposta fictícia.'])->assertRedirect();
        $this->assertSame(1, $this->props($this->specialist, '/acompanhamento')['requestDeadlines']['commitments']);
        $this->act($this->specialist, $this->school, $soon, 'complete')->assertRedirect();
        $this->assertNull($this->props($this->specialist, '/acompanhamento')['requestDeadlines']);

        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Notification::assertNothingSent();
    }

    #[Test]
    public function a_requester_who_left_the_class_no_longer_counts_overdue_requests(): void
    {
        $this->toSpecialist(['due_on' => '2026-10-16']);
        $this->travelTo(Carbon::parse('2026-10-21 10:00:00'));

        $this->assertSame(1, $this->props($this->teacher, '/acompanhamento')['requestDeadlines']['overdue_sent']);

        $this->inTenant($this->school, fn () => $this->class->teachers()->detach($this->teacher->id));

        $this->assertNull($this->props($this->teacher, '/acompanhamento')['requestDeadlines']);
    }
}
