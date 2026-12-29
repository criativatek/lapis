<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestEvent;
use App\Models\CollaborationRequestStatus;
use App\Models\InterventionType;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\User;
use App\Support\Accompaniment\StudentReadingTable;
use App\Support\Privacy\MeasureDisclosure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Accompaniment\Concerns\BuildsCollaborationRequestFixtures;
use Tests\TestCase;

/**
 * O CICLO DE VIDA de um pedido de colaboração (E14): criar (com o contexto e o destinatário
 * validados no servidor), as transições — aceitar, indisponível, alternativa, responder,
 * concluir, retirar, nota de seguimento —, cada uma como evento com autor e nota cifrada;
 * a notificação que é só uma contagem; a conta pessoal (pedido externo preparado, sem envio).
 * SÓ DADOS FICTÍCIOS.
 */
class CollaborationRequestLifecycleTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsCollaborationRequestFixtures;
    use RefreshDatabase;

    private User $head;

    private User $teacher;

    private User $observer;

    private User $specialist;

    private User $support;

    private User $tutor;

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
        $this->observer = $this->plainUser('Observador Fictício');
        $this->specialist = $this->plainUser('Professora de Educação Especial Fictícia');
        $this->support = $this->plainUser('Profissional de Apoio Fictício');
        $this->tutor = $this->plainUser('Tutora Fictícia');

        $this->school = $this->institution($this->head, [$this->teacher, $this->observer, $this->specialist, $this->support, $this->tutor]);
        $this->class = $this->makeClass($this->school, '8.º B', [$this->teacher->id => 'owner', $this->observer->id => 'observer']);
        $this->student = $this->enrolled($this->school, $this->class, 'Aluna Fictícia Pedidos', number: 7);
        $this->supporting = $this->accompany($this->school, $this->student, $this->support, $this->head);
        $this->accompany($this->school, $this->student, $this->tutor, $this->head, ['responsibility' => 'tutoring']);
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

    // ---------------------------------------------------------------- criar

    #[Test]
    public function a_class_teacher_sends_a_request_to_a_named_member_and_the_first_event_is_recorded(): void
    {
        $request = $this->toSpecialist(['due_on' => '2026-10-30']);

        $this->assertSame(CollaborationRequestStatus::Sent, $request->status);
        $this->assertSame($this->class->id, $request->context_class_id);
        $this->assertNull($request->context_accompaniment_id);
        $this->assertSame('2026-10-30', $request->due_on?->toDateString());

        $events = $this->inTenant($this->school, fn () => CollaborationRequestEvent::query()->where('collaboration_request_id', $request->id)->get());
        $this->assertCount(1, $events);
        $this->assertSame('created', $events[0]->type->value);
        $this->assertSame($this->teacher->id, $events[0]->actor_id);
    }

    #[Test]
    public function the_free_text_is_encrypted_at_rest_and_the_audit_carries_ids_and_codes_only(): void
    {
        $request = $this->toSpecialist();
        $this->act($this->specialist, $this->school, $request, 'accept', ['note' => 'NOTA-DO-COMPROMISSO-FICTICIA'])->assertRedirect();

        $raw = (array) DB::table('collaboration_requests')->where('id', $request->id)->first();
        foreach (['purpose' => 'FINALIDADE-DO-PEDIDO-FICTICIA', 'observations' => 'OBSERVACOES-RELEVANTES-FICTICIAS', 'strategies_tried' => 'ESTRATEGIAS-JA-TENTADAS-FICTICIAS'] as $column => $plain) {
            $this->assertNotSame($plain, $raw[$column]);
            $this->assertStringNotContainsString($plain, (string) $raw[$column]);
        }
        $this->assertStringNotContainsString('NOTA-DO-COMPROMISSO', (string) DB::table('collaboration_request_events')->pluck('note')->implode('|'));

        $audit = $this->inTenant($this->school, fn () => AuditEvent::query()->where('event', 'like', 'collaboration_request.%')->get());
        $this->assertSame(['collaboration_request.created', 'collaboration_request.transitioned'], $audit->pluck('event')->all());
        $dump = (string) json_encode($audit->map(fn (AuditEvent $event) => [$event->summary, $event->properties])->all(), JSON_UNESCAPED_UNICODE);
        foreach (['FINALIDADE', 'OBSERVACOES', 'ESTRATEGIAS', 'NOTA-DO-COMPROMISSO', 'Aluna Fictícia'] as $marker) {
            $this->assertStringNotContainsString($marker, $dump);
        }
    }

    #[Test]
    public function an_observer_cannot_request_and_an_unrelated_recipient_or_oneself_is_refused(): void
    {
        $this->actAs($this->observer, $this->school)
            ->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->requestPayload($this->class, ['recipient_id' => $this->specialist->id]))
            ->assertNotFound();

        [$outsider] = $this->personalAccount('Pessoa de Outra Conta');

        $this->actAs($this->teacher, $this->school)
            ->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->requestPayload($this->class, ['recipient_id' => $outsider->id]))
            ->assertSessionHasErrors('recipient_id');
        $this->actAs($this->teacher, $this->school)
            ->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->requestPayload($this->class, ['recipient_id' => $this->teacher->id]))
            ->assertSessionHasErrors('recipient_id');
        $this->actAs($this->teacher, $this->school)
            ->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->requestPayload($this->class, ['recipient_type' => 'external', 'external_recipient' => 'Alguém de fora']))
            ->assertSessionHasErrors('recipient_type');
        $this->actAs($this->teacher, $this->school)
            ->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->requestPayload($this->class, ['recipient_id' => $this->specialist->id, 'due_on' => '2026-10-01']))
            ->assertSessionHasErrors('due_on');
        $this->actAs($this->teacher, $this->school)
            ->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->requestPayload('class:01JZZZZZZZZZZZZZZZZZZZZZZZ', ['recipient_id' => $this->specialist->id]))
            ->assertSessionHasErrors('context');
        $this->actAs($this->teacher, $this->school)
            ->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->requestPayload($this->class, ['recipient_type' => 'accompaniers', 'recipient_responsibility' => 'class_direction']))
            ->assertSessionHasErrors('recipient_responsibility');

        $this->assertSame(0, $this->inTenant($this->school, fn () => CollaborationRequest::query()->count()));
    }

    #[Test]
    public function someone_who_accompanies_the_student_requests_with_the_accompaniment_as_context(): void
    {
        $request = $this->sendRequest($this->support, $this->school, $this->student, $this->requestPayload('accompaniment:'.$this->supporting->ulid, [
            'recipient_id' => $this->specialist->id, 'kind' => 'reflection_advice',
        ]));

        $this->assertSame($this->supporting->id, $request->context_accompaniment_id);
        $this->assertNull($request->context_class_id);

        $page = $this->props($this->specialist, "/colaboracao/pedidos/{$request->ulid}");
        $this->assertSame('Acompanhamento — Apoio direto', $page['request']['context_label']);
    }

    // --------------------------------------------------------- transições

    #[Test]
    public function accept_answer_and_complete_is_the_full_path_and_each_step_is_an_event(): void
    {
        $request = $this->toSpecialist();

        $this->act($this->specialist, $this->school, $request, 'accept')->assertRedirect();
        $this->assertSame(CollaborationRequestStatus::Accepted, $this->fresh($this->school, $request)->status);
        $this->assertSame($this->specialist->id, $this->fresh($this->school, $request)->assignee_id);

        // A answer needs its text.
        $this->act($this->specialist, $this->school, $request, 'answer')->assertSessionHasErrors('note');
        $this->act($this->specialist, $this->school, $request, 'answer', ['note' => 'Resposta fictícia com o que se observou.'])->assertRedirect();
        $this->assertSame(CollaborationRequestStatus::Answered, $this->fresh($this->school, $request)->status);

        // Only the one who took it on completes it; the requester cannot.
        $this->act($this->teacher, $this->school, $request, 'complete')->assertForbidden();
        $this->act($this->specialist, $this->school, $request, 'complete')->assertRedirect();
        $this->assertSame(CollaborationRequestStatus::Completed, $this->fresh($this->school, $request)->status);

        $types = $this->inTenant($this->school, fn () => CollaborationRequestEvent::query()->where('collaboration_request_id', $request->id)->orderBy('id')->get()->map(fn ($event) => $event->type->value)->all());
        $this->assertSame(['created', 'accepted', 'answered', 'completed'], $types);

        // Completed is closed: nobody can do anything else, not even withdraw.
        $this->act($this->teacher, $this->school, $request, 'withdraw')->assertForbidden();
        $this->act($this->teacher, $this->school, $request, 'follow_up', ['note' => 'Tarde demais.'])->assertForbidden();
    }

    #[Test]
    public function an_alternative_is_proposed_with_its_text_and_the_requester_accepts_it(): void
    {
        $request = $this->toSpecialist();

        $this->act($this->specialist, $this->school, $request, 'propose_alternative')->assertSessionHasErrors('note');
        $this->act($this->specialist, $this->school, $request, 'propose_alternative', ['note' => 'Proponho uma observação na semana seguinte.'])->assertRedirect();
        $this->assertSame(CollaborationRequestStatus::AlternativeProposed, $this->fresh($this->school, $request)->status);

        // The proposer cannot accept their own alternative; the requester can.
        $this->act($this->specialist, $this->school, $request, 'accept_alternative')->assertForbidden();
        $this->act($this->teacher, $this->school, $request, 'accept_alternative')->assertRedirect();

        $fresh = $this->fresh($this->school, $request);
        $this->assertSame(CollaborationRequestStatus::Accepted, $fresh->status);
        $this->assertSame($this->specialist->id, $fresh->assignee_id);

        $this->act($this->specialist, $this->school, $request, 'answer', ['note' => 'Resposta fictícia.'])->assertRedirect();
    }

    #[Test]
    public function unavailable_needs_a_reason_and_closes_the_request_for_the_recipient(): void
    {
        $request = $this->toSpecialist();

        $this->act($this->specialist, $this->school, $request, 'unavailable')->assertSessionHasErrors('note');
        $this->act($this->specialist, $this->school, $request, 'unavailable', ['note' => 'Sem horário disponível este mês.'])->assertRedirect();

        $this->assertSame(CollaborationRequestStatus::Unavailable, $this->fresh($this->school, $request)->status);
        $this->act($this->specialist, $this->school, $request, 'accept')->assertForbidden();
    }

    #[Test]
    public function the_requester_adds_follow_up_notes_without_changing_the_state_and_withdraws_while_not_completed(): void
    {
        $request = $this->toSpecialist();
        $this->act($this->specialist, $this->school, $request, 'accept')->assertRedirect();

        $this->act($this->teacher, $this->school, $request, 'follow_up')->assertSessionHasErrors('note');
        $this->act($this->teacher, $this->school, $request, 'follow_up', ['note' => 'O aluno voltou a ter dificuldades na leitura.'])->assertRedirect();
        $this->assertSame(CollaborationRequestStatus::Accepted, $this->fresh($this->school, $request)->status);

        // Only the requester writes follow-ups.
        $this->act($this->specialist, $this->school, $request, 'follow_up', ['note' => 'Não.'])->assertForbidden();

        $this->act($this->teacher, $this->school, $request, 'withdraw')->assertRedirect();
        $this->assertSame(CollaborationRequestStatus::Withdrawn, $this->fresh($this->school, $request)->status);
        $this->act($this->specialist, $this->school, $request, 'answer', ['note' => 'Tarde.'])->assertForbidden();

        $page = $this->props($this->teacher, "/colaboracao/pedidos/{$request->ulid}");
        $this->assertSame('O aluno voltou a ter dificuldades na leitura.', collect($page['request']['events'])->firstWhere('type', 'follow_up')['note']);
        $this->assertSame([], $page['request']['actions']);
    }

    // -------------------------------------------- a responsabilidade competente

    #[Test]
    public function a_request_to_a_responsibility_reaches_only_its_current_holders_and_the_first_to_answer_takes_it(): void
    {
        $toSupport = $this->sendRequest($this->teacher, $this->school, $this->student, $this->requestPayload($this->class, [
            'recipient_type' => 'accompaniers', 'recipient_responsibility' => 'direct_support',
        ]));
        $toAny = $this->sendRequest($this->teacher, $this->school, $this->student, $this->requestPayload($this->class, [
            'recipient_type' => 'accompaniers',
        ]));

        $this->actAs($this->support, $this->school)->get("/colaboracao/pedidos/{$toSupport->ulid}")->assertOk();
        $this->actAs($this->tutor, $this->school)->get("/colaboracao/pedidos/{$toSupport->ulid}")->assertNotFound();

        $this->actAs($this->support, $this->school)->get("/colaboracao/pedidos/{$toAny->ulid}")->assertOk();
        $this->actAs($this->tutor, $this->school)->get("/colaboracao/pedidos/{$toAny->ulid}")->assertOk();

        $this->act($this->tutor, $this->school, $toAny, 'accept')->assertRedirect();
        $this->assertSame($this->tutor->id, $this->fresh($this->school, $toAny)->assignee_id);
        // Taken on: the other holder no longer reads it.
        $this->actAs($this->support, $this->school)->get("/colaboracao/pedidos/{$toAny->ulid}")->assertNotFound();
    }

    #[Test]
    public function completion_may_reference_an_accompaniment_the_recipient_holds_and_never_creates_one(): void
    {
        $request = $this->sendRequest($this->teacher, $this->school, $this->student, $this->requestPayload($this->class, [
            'recipient_type' => 'accompaniers', 'recipient_responsibility' => 'direct_support',
        ]));
        $this->act($this->support, $this->school, $request, 'accept')->assertRedirect();
        $this->act($this->support, $this->school, $request, 'answer', ['note' => 'Resposta fictícia.'])->assertRedirect();

        $before = $this->inTenant($this->school, fn () => Accompaniment::query()->count());
        $others = $this->inTenant($this->school, fn () => Accompaniment::query()->where('user_id', $this->tutor->id)->firstOrFail());

        $this->act($this->support, $this->school, $request, 'complete', ['accompaniment' => $others->ulid])->assertSessionHasErrors('accompaniment');
        $this->act($this->support, $this->school, $request, 'complete', ['accompaniment' => $this->supporting->ulid])->assertRedirect();

        $fresh = $this->fresh($this->school, $request);
        $this->assertSame(CollaborationRequestStatus::Completed, $fresh->status);
        $this->assertSame($this->supporting->id, $fresh->completed_accompaniment_id);
        $this->assertSame($before, $this->inTenant($this->school, fn () => Accompaniment::query()->count()));
    }

    // ---------------------------------------------- a medida como ponto de partida

    #[Test]
    public function a_request_can_start_from_a_measure_and_only_the_requester_sees_which(): void
    {
        $measure = $this->measureFor($this->school, $this->class, $this->student, $this->teacher, ['evaluation_adaptation_code' => 'extra_time', 'support_measure_level' => null, 'support_measure_code' => null]);

        $form = $this->props($this->teacher, "/colaboracao/alunos/{$this->student->ulid}/pedidos/novo?turma={$this->class->ulid}&medida={$measure->ulid}");
        $this->assertSame('assessment_adaptations', $form['defaults']['kind']);
        $this->assertSame($measure->ulid, $form['defaults']['intervention_ulid']);
        // Uma adaptação à avaliação é reservada: a finalidade não a nomeia.
        $this->assertSame('A propósito de uma medida: ', $form['defaults']['purpose']);

        $request = $this->toSpecialist(['intervention_ulid' => $measure->ulid]);
        $this->assertSame($measure->id, $request->intervention_id);

        $this->assertNotNull($this->props($this->teacher, "/colaboracao/pedidos/{$request->ulid}")['request']['measure']);
        $this->assertNull($this->props($this->specialist, "/colaboracao/pedidos/{$request->ulid}")['request']['measure']);

        // A measure of another student is refused as if it did not exist.
        $other = $this->enrolled($this->school, $this->class, 'Outro Aluno Fictício', number: 8);
        $foreign = $this->measureFor($this->school, $this->class, $other, $this->teacher);
        $this->actAs($this->teacher, $this->school)
            ->post("/colaboracao/alunos/{$this->student->ulid}/pedidos", $this->requestPayload($this->class, ['recipient_id' => $this->specialist->id, 'intervention_ulid' => $foreign->ulid]))
            ->assertSessionHasErrors('intervention_ulid');
    }

    #[Test]
    public function the_purpose_names_the_measure_only_when_it_is_not_reserved(): void
    {
        $url = fn ($measure): string => "/colaboracao/alunos/{$this->student->ulid}/pedidos/novo?turma={$this->class->ulid}&medida={$measure->ulid}";

        // Uma medida seletiva (o enquadramento por omissão do fixture): reservada.
        $selective = $this->measureFor($this->school, $this->class, $this->student, $this->teacher, ['intervention_type' => InterventionType::TutorialSupport]);
        $form = $this->props($this->teacher, $url($selective));
        $this->assertSame('A propósito de uma medida: ', $form['defaults']['purpose']);
        $this->assertStringNotContainsString('TITULO-LIVRE-DA-MEDIDA', json_encode($form['defaults'], JSON_UNESCAPED_UNICODE) ?: '');
        $this->assertSame($selective->ulid, $form['defaults']['intervention_ulid']);
        // Quem pede continua a ver de que medida parte, fora da finalidade enviada.
        $this->assertSame(['title' => 'TITULO-LIVRE-DA-MEDIDA'], $form['measure']);

        // Só um título escrito pelo docente, sem nada estruturado: também não se nomeia.
        $untyped = $this->measureFor($this->school, $this->class, $this->student, $this->teacher, ['support_measure_level' => null, 'support_measure_code' => null]);
        $this->assertSame('A propósito de uma medida: ', $this->props($this->teacher, $url($untyped))['defaults']['purpose']);

        // Uma medida universal, de um tipo que pode ser dito: vai o rótulo generalizado, nunca o título escrito.
        $universal = $this->measureFor($this->school, $this->class, $this->student, $this->teacher, [
            'intervention_type' => InterventionType::LearningReinforcement, 'support_measure_level' => null, 'support_measure_code' => null,
        ]);
        $form = $this->props($this->teacher, $url($universal));
        $this->assertSame('A propósito da medida «'.MeasureDisclosure::SUPPORT.'»: ', $form['defaults']['purpose']);
        $this->assertSame(['title' => 'TITULO-LIVRE-DA-MEDIDA'], $form['measure']);
    }

    // --------------------------------------- leitura (StudentReadingTable)

    #[Test]
    public function the_reading_table_declares_that_requests_are_read_by_their_parties_only(): void
    {
        foreach ([StudentReadingTable::COLLABORATION_REQUESTS, StudentReadingTable::COLLABORATION_NO_NEW_ACCESS] as $row) {
            $this->assertArrayHasKey($row, StudentReadingTable::TABLE);
            $this->assertFalse(StudentReadingTable::accompanyingMayRead($row), "{$row}: acompanhar não dá a leitura.");
            $this->assertFalse(StudentReadingTable::classTeacherMayRead($row), "{$row}: lecionar não dá a leitura.");
        }
    }

    #[Test]
    public function collaboration_requests_the_recipient_reads_the_request_the_identification_and_the_context_label_and_nothing_else(): void
    {
        $measure = $this->measureFor($this->school, $this->class, $this->student, $this->teacher);
        $request = $this->toSpecialist(['intervention_ulid' => $measure->ulid]);

        $page = $this->props($this->specialist, "/colaboracao/pedidos/{$request->ulid}");
        $json = (string) json_encode($page, JSON_UNESCAPED_UNICODE);

        $this->assertSame('Aluna Fictícia Pedidos', $page['request']['student']['identification']);
        $this->assertNull($page['request']['student']['href'], 'No new way to the student.');
        $this->assertStringContainsString('8.º B', $page['request']['context_label']);
        $this->assertStringContainsString('FINALIDADE-DO-PEDIDO-FICTICIA', $json);
        // Nothing of the measure (COLLABORATION_NO_NEW_ACCESS).
        foreach (['TITULO-LIVRE-DA-MEDIDA', 'DESCRICAO-LIVRE-DA-MEDIDA', 'MOTIVO-LIVRE-DA-MEDIDA', 'OBJETIVO-LIVRE-DA-MEDIDA'] as $marker) {
            $this->assertStringNotContainsString($marker, $json);
        }
    }

    #[Test]
    public function collaboration_requests_a_teacher_or_an_accompanier_who_is_not_a_party_does_not_read_it(): void
    {
        $request = $this->toSpecialist();

        // The tutor accompanies the student and reads OTHER_ASSIGNMENTS — not the request.
        $this->actAs($this->tutor, $this->school)->get("/colaboracao/pedidos/{$request->ulid}")->assertNotFound();
        $this->actAs($this->observer, $this->school)->get("/colaboracao/pedidos/{$request->ulid}")->assertNotFound();
        $this->actAs($this->head, $this->school)->get("/colaboracao/pedidos/{$request->ulid}")->assertNotFound();
    }

    // ------------------------------------------- listas e notificação

    #[Test]
    public function the_lists_carry_no_free_text_and_split_received_from_sent(): void
    {
        $request = $this->toSpecialist();

        $received = $this->props($this->specialist, '/colaboracao/pedidos');
        $this->assertSame('received', $received['tab']);
        $this->assertSame([$request->ulid], array_column($received['requests'], 'ulid'));
        $this->assertTrue($received['requests'][0]['awaiting_me']);
        $this->assertSame('request', $received['requests'][0]['phase']);
        $this->assertStringNotContainsString('FINALIDADE', (string) json_encode($received['requests'], JSON_UNESCAPED_UNICODE));

        $sent = $this->props($this->teacher, '/colaboracao/pedidos?separador=enviados');
        $this->assertSame([$request->ulid], array_column($sent['requests'], 'ulid'));
        $this->assertSame([], $this->props($this->teacher, '/colaboracao/pedidos')['requests']);

        $this->act($this->specialist, $this->school, $request, 'accept')->assertRedirect();
        $this->assertSame('commitment', $this->props($this->specialist, '/colaboracao/pedidos')['requests'][0]['phase']);
    }

    #[Test]
    public function the_notification_is_only_a_count_in_the_navigation_and_nothing_is_mailed(): void
    {
        Mail::fake();
        Notification::fake();

        $request = $this->toSpecialist();
        $this->sendRequest($this->teacher, $this->school, $this->student, $this->requestPayload($this->class, ['recipient_type' => 'accompaniers', 'recipient_responsibility' => 'tutoring']));

        $this->assertSame(1, $this->props($this->specialist, '/dashboard')['collaborationRequestsAwaiting']);
        $this->assertSame(1, $this->props($this->tutor, '/dashboard')['collaborationRequestsAwaiting']);
        $this->assertSame(0, $this->props($this->support, '/dashboard')['collaborationRequestsAwaiting']);
        $this->assertSame(0, $this->props($this->teacher, '/dashboard')['collaborationRequestsAwaiting']);

        // An alternative waits for the requester; accepting it clears the count.
        $this->act($this->specialist, $this->school, $request, 'propose_alternative', ['note' => 'Alternativa fictícia.'])->assertRedirect();
        $this->assertSame(0, $this->props($this->specialist, '/dashboard')['collaborationRequestsAwaiting']);
        $this->assertSame(1, $this->props($this->teacher, '/dashboard')['collaborationRequestsAwaiting']);

        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
    }

    #[Test]
    public function without_the_capability_the_shared_props_do_not_carry_the_count(): void
    {
        // Desde a 0.242.0 a contagem acompanha a capacidade «Colaboração», não a área
        // «Educação Especial e Inclusão»: sem a área continua a existir; sem a capacidade, não.
        $this->grantAccompaniment($this->school, false);
        $props = AssertableInertia::fromTestResponse($this->actAs($this->teacher, $this->school)->get('/dashboard')->assertOk())->toArray()['props'];
        $this->assertArrayHasKey('collaborationRequestsAwaiting', $props);

        $this->overrideModule($this->school, 'collaboration', false);
        Inertia::flushShared();

        $props = AssertableInertia::fromTestResponse($this->actAs($this->teacher, $this->school)->get('/dashboard')->assertOk())->toArray()['props'];
        $this->assertArrayNotHasKey('collaborationRequestsAwaiting', $props);
        $this->actAs($this->teacher, $this->school)->get('/colaboracao/pedidos')->assertForbidden();
    }

    #[Test]
    public function the_class_teacher_finds_the_way_to_request_on_the_students_page_and_the_observer_does_not(): void
    {
        $enrollment = $this->inTenant($this->school, fn () => $this->student->enrollments()->firstOrFail());
        $uri = "/classes/{$this->class->ulid}/evolucao/{$enrollment->ulid}";

        $this->assertStringContainsString("/colaboracao/alunos/{$this->student->ulid}/pedidos/novo", (string) $this->props($this->teacher, $uri)['collaborationRequestHref']);
        $this->assertArrayNotHasKey('collaborationRequestHref', $this->props($this->observer, $uri));
    }

    // ---------------------------------------------------------- conta pessoal

    #[Test]
    public function in_a_personal_account_the_request_is_prepared_for_someone_outside_and_tracked_by_hand(): void
    {
        [$owner, $personal] = $this->personalAccount('Professora Pessoal Fictícia');
        $class = $this->makeClass($personal, '5.º C', [$owner->id => 'owner']);
        $student = $this->enrolled($personal, $class, 'Aluno Pessoal Fictício', number: 2);

        // No member to address: a member recipient is refused.
        $this->actAs($owner, $personal)
            ->post("/colaboracao/alunos/{$student->ulid}/pedidos", $this->requestPayload($class, ['recipient_id' => $owner->id]))
            ->assertSessionHasErrors('recipient_type');

        $request = $this->sendRequest($owner, $personal, $student, $this->requestPayload($class, [
            'recipient_type' => 'external', 'external_recipient' => 'DESTINATARIO-EXTERNO-FICTICIO',
        ]));

        $this->assertSame(CollaborationRequestStatus::Prepared, $request->status);
        $this->assertStringNotContainsString('DESTINATARIO-EXTERNO', (string) DB::table('collaboration_requests')->where('id', $request->id)->value('external_recipient'));

        $page = AssertableInertia::fromTestResponse($this->actAs($owner, $personal)->get("/colaboracao/pedidos/{$request->ulid}")->assertOk())->toArray()['props'];
        $this->assertTrue($page['request']['external']);
        $this->assertSame('DESTINATARIO-EXTERNO-FICTICIO', $page['request']['recipient_label']);
        $this->assertSame(['mark_sent', 'follow_up', 'change_due', 'change_moment', 'withdraw'], $page['request']['actions']);

        $this->actAs($owner, $personal)->post("/colaboracao/pedidos/{$request->ulid}/eventos", ['action' => 'mark_sent'])->assertRedirect();
        $this->actAs($owner, $personal)->post("/colaboracao/pedidos/{$request->ulid}/eventos", ['action' => 'mark_answered', 'note' => 'Respondeu por telefone.'])->assertRedirect();
        $this->actAs($owner, $personal)->post("/colaboracao/pedidos/{$request->ulid}/eventos", ['action' => 'mark_completed'])->assertRedirect();

        $this->assertSame(CollaborationRequestStatus::Completed, $this->fresh($personal, $request)->status);

        $list = AssertableInertia::fromTestResponse($this->actAs($owner, $personal)->get('/colaboracao/pedidos')->assertOk())->toArray()['props'];
        $this->assertTrue($list['personal']);
        $this->assertSame('sent', $list['tab']);
        $this->assertSame([$request->ulid], array_column($list['requests'], 'ulid'));
    }

    #[Test]
    public function the_migration_refuses_to_go_with_requests_and_goes_when_empty(): void
    {
        $migration = require base_path('database/migrations/2026_12_24_000100_create_collaboration_requests_tables.php');

        $this->toSpecialist();

        try {
            $migration->down();
            $this->fail('A reversão devia recusar-se com pedidos gravados.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('não é reversível com dados', $exception->getMessage());
        }

        DB::table('collaboration_request_events')->delete();
        DB::table('collaboration_requests')->delete();
        $migration->down();
        $this->assertFalse(Schema::hasTable('collaboration_requests'));
        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasTable('collaboration_request_events'));
    }
}
