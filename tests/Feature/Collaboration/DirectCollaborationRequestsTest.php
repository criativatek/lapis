<?php

namespace Tests\Feature\Collaboration;

use App\Mail\PersonalCollaborationNoticeMail;
use App\Models\CollaborationRelationship;
use App\Models\CollaborationRequestEventType;
use App\Models\CollaborationRequestStatus;
use App\Models\DirectCollaborationRequest;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\PersonalCollaborationSetting;
use App\Models\User;
use App\Support\Collaboration\PersonalCollaborationNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\Collaboration\Concerns\BuildsPersonalCollaborationFixtures;
use Tests\TestCase;

/**
 * PEDIDOS DIRETOS entre contas pessoais (docs/colaboracao-entre-contas-pessoais.md, secções 3 a
 * 6): o envelope fora das organizações, os mesmos estados e gestos dos pedidos internos, só as
 * duas partes leem (404 a todos os outros), a Base responde e propõe alternativas mas não
 * inicia, o aluno é opcional e editável, os emails não levam conteúdo, e a preferência
 * institucional propõe — sem impor — o pedido da instituição.
 *
 * O relógio fixa-se ANTES de criar dados. SÓ DADOS FICTÍCIOS.
 */
class DirectCollaborationRequestsTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use BuildsPersonalCollaborationFixtures;
    use RefreshDatabase;
    use SubscribesOrganizations;

    private User $pro;

    private User $base;

    private CollaborationRelationship $relationship;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableCollaboration();
        $this->withoutVite();
        Mail::fake();

        $this->pro = $this->proAccount('Professora Pro Fictícia', 'pro-ficticia@example.test');
        $this->base = $this->baseAccount('Professora Base Fictícia', 'base-ficticia@example.test');
        $this->relationship = $this->relate($this->pro, $this->base);
        Mail::fake();
    }

    /**
     * @return array<string, mixed>
     */
    private function page(User $user, string $uri): array
    {
        return AssertableInertia::fromTestResponse($this->asPersonal($user)->get($uri)->assertOk())->toArray()['props'];
    }

    #[Test]
    public function a_pro_account_sends_a_request_without_a_student_and_the_base_account_receives_it(): void
    {
        $request = $this->directRequest($this->pro, $this->relationship);

        $this->assertSame(CollaborationRequestStatus::Sent, $request->status);
        $this->assertNull($request->student_label);
        $this->assertSame((int) $this->base->id, (int) $request->recipient_id);
        // Cifrado em repouso.
        $this->assertStringNotContainsString('FINALIDADE', (string) DB::table('direct_collaboration_requests')->value('purpose'));

        $received = $this->page($this->base, '/colaboracao/pedidos')['requests'];
        $this->assertCount(1, $received);
        $this->assertSame('Sem aluno associado', $received[0]['student']);
        $this->assertSame('Professora Pro Fictícia', $received[0]['counterpart']);
        $this->assertTrue($received[0]['awaiting_me']);
        $this->assertTrue($received[0]['direct']);
        $this->assertStringNotContainsString('FINALIDADE', json_encode($received), 'A lista não leva texto livre.');

        $sent = $this->page($this->pro, '/colaboracao/pedidos?separador=enviados')['requests'];
        $this->assertSame('Professora Base Fictícia', $sent[0]['counterpart']);

        $detail = $this->page($this->base, "/colaboracao/diretos/{$request->ulid}")['request'];
        $this->assertSame('FINALIDADE-DIRETA-FICTICIA', $detail['purpose']);
        $this->assertSame(['accept', 'unavailable', 'propose_alternative'], $detail['actions']);
        $this->assertSame("/colaboracao/diretos/{$request->ulid}/eventos", parse_url($detail['endpoint'], PHP_URL_PATH));

        // A contagem da navegação (só um número) inclui-o.
        $this->assertSame(1, $this->page($this->base, '/dashboard')['personalCollaborationAwaiting']);
    }

    #[Test]
    public function only_the_two_parties_read_it_and_everyone_else_gets_404(): void
    {
        $request = $this->directRequest($this->pro, $this->relationship);

        $stranger = $this->proAccount('Terceira Fictícia', 'terceira@example.test');
        $this->asPersonal($stranger)->get("/colaboracao/diretos/{$request->ulid}")->assertNotFound();
        $this->asPersonal($stranger)->post("/colaboracao/diretos/{$request->ulid}/eventos", ['action' => 'accept'])->assertNotFound();

        // O responsável de uma instituição de que as duas são membros também não.
        $head = $this->plainUser('Responsável Fictícia');
        $school = $this->institution($head, [$this->pro, $this->base]);
        $this->actAs($head, $school)->get("/colaboracao/diretos/{$request->ulid}")->assertNotFound();

        // As partes leem também a partir da instituição (a relação é entre pessoas).
        $this->actAs($this->base, $school)->get("/colaboracao/diretos/{$request->ulid}")->assertOk();

        // Nem o suporte em sessão de acompanhamento.
        $this->asPersonal($this->base)->withSession(['impersonator_id' => $head->id])->get("/colaboracao/diretos/{$request->ulid}")->assertNotFound();
    }

    #[Test]
    public function the_recipient_accepts_answers_and_completes_and_the_requester_reads_each_step(): void
    {
        $request = $this->directRequest($this->pro, $this->relationship);

        $this->gesture($this->base, $request, 'accept', ['note' => 'Vejo isso na quinta.'])->assertRedirect();
        $this->gesture($this->base, $request, 'answer')->assertSessionHasErrors(['note' => 'Escreva a resposta.']);
        $this->gesture($this->base, $request, 'answer', ['note' => 'RESPOSTA-FICTICIA'])->assertRedirect();
        $this->gesture($this->pro, $request, 'follow_up', ['note' => 'Obrigada.'])->assertRedirect();
        $this->gesture($this->base, $request, 'complete', ['completed_on' => '2026-10-15'])->assertRedirect();

        $request->refresh();
        $this->assertSame(CollaborationRequestStatus::Completed, $request->status);
        $this->assertSame('2026-10-15', $request->completed_on?->toDateString());

        $detail = $this->page($this->pro, "/colaboracao/diretos/{$request->ulid}")['request'];
        $this->assertSame(['created', 'accepted', 'answered', 'follow_up', 'completed'], array_column($detail['events'], 'type'));
        $this->assertSame('RESPOSTA-FICTICIA', $detail['events'][2]['note']);
        $this->assertSame([], $detail['actions']);

        // A quem pediu chega um aviso por gesto de quem recebe (aceitar, responder, concluir) — sem conteúdo.
        Mail::assertSent(PersonalCollaborationNoticeMail::class, fn (PersonalCollaborationNoticeMail $mail): bool => $mail->hasTo('pro-ficticia@example.test') && $mail->notice === PersonalCollaborationNotice::Response);
        Mail::assertSent(PersonalCollaborationNoticeMail::class, 4); // o pedido + três respostas
    }

    #[Test]
    public function a_base_account_proposes_an_alternative_and_the_pro_account_accepts_it(): void
    {
        $request = $this->directRequest($this->pro, $this->relationship);

        $this->gesture($this->base, $request, 'propose_alternative')->assertSessionHasErrors('note');
        $this->gesture($this->base, $request, 'propose_alternative', ['note' => 'ALTERNATIVA-FICTICIA'])->assertRedirect();
        $this->assertSame(CollaborationRequestStatus::AlternativeProposed, $request->fresh()->status);
        $this->assertSame(1, $this->page($this->pro, '/dashboard')['personalCollaborationAwaiting']);

        // Quem recebeu não aceita a sua própria alternativa.
        $this->gesture($this->base, $request, 'accept_alternative')->assertForbidden();
        $this->gesture($this->pro, $request, 'accept_alternative')->assertRedirect();
        $this->assertSame(CollaborationRequestStatus::Accepted, $request->fresh()->status);

        $this->gesture($this->base, $request, 'cancel_commitment', ['note' => 'Afinal não posso.'])->assertRedirect();
        $this->assertSame(CollaborationRequestStatus::Unavailable, $request->fresh()->status);
    }

    #[Test]
    public function a_base_account_does_not_start_requests(): void
    {
        $this->asPersonal($this->base)->get('/colaboracao/diretos/novo')->assertForbidden();
        $this->asPersonal($this->base)->post('/colaboracao/diretos', [
            'relationship' => $this->relationship->ulid, 'kind' => 'reflection_advice', 'purpose' => 'X',
        ])->assertForbidden();
        $this->assertSame(0, DirectCollaborationRequest::query()->count());

        $this->assertFalse($this->page($this->base, '/colaboracao/pedidos')['direct']['canInitiate']);
        $this->assertTrue($this->page($this->pro, '/colaboracao/pedidos')['direct']['canInitiate']);
    }

    #[Test]
    public function a_request_needs_an_active_relationship_of_the_requester(): void
    {
        $stranger = $this->proAccount('Terceira Fictícia', 'terceira@example.test');
        $this->asPersonal($stranger)->post('/colaboracao/diretos', [
            'relationship' => $this->relationship->ulid, 'kind' => 'reflection_advice', 'purpose' => 'X',
        ])->assertNotFound();

        $this->asPersonal($this->pro)->post('/colaboracao/diretos', ['relationship' => 'inexistente', 'kind' => 'reflection_advice', 'purpose' => 'X'])->assertNotFound();
        $this->asPersonal($this->pro)->post('/colaboracao/diretos', ['relationship' => $this->relationship->ulid, 'kind' => 'reflection_advice', 'purpose' => ''])
            ->assertSessionHasErrors(['purpose' => 'Escreva a finalidade do pedido.']);
        $this->asPersonal($this->pro)->post('/colaboracao/diretos', ['relationship' => $this->relationship->ulid, 'kind' => 'reflection_advice', 'purpose' => 'X', 'due_on' => '2026-10-14'])
            ->assertSessionHasErrors(['due_on' => 'O prazo não pode ser anterior a hoje.']);
    }

    #[Test]
    public function the_student_is_optional_minimal_and_editable_by_the_requester_only(): void
    {
        $request = $this->directRequest($this->pro, $this->relationship, ['student_label' => 'A. B. · 7.º B']);
        $this->assertSame('A. B. · 7.º B', $request->student_label);
        $this->assertStringNotContainsString('A. B.', (string) DB::table('direct_collaboration_requests')->value('student_label'));

        $this->asPersonal($this->pro)->post('/colaboracao/diretos', [
            'relationship' => $this->relationship->ulid, 'kind' => 'reflection_advice', 'purpose' => 'X', 'student_label' => str_repeat('x', 61),
        ])->assertSessionHasErrors('student_label');

        $this->gesture($this->base, $request, 'change_student', ['student_label' => 'Outra'])->assertForbidden();

        $this->gesture($this->pro, $request, 'change_student', ['student_label' => 'Ref. combinada R'])->assertRedirect();
        $this->assertSame('Ref. combinada R', $request->fresh()->student_label);

        $this->gesture($this->pro, $request, 'change_student', ['student_label' => ''])->assertRedirect();
        $this->assertNull($request->fresh()->student_label);

        $events = $request->events()->orderBy('id')->get();
        $this->assertSame([CollaborationRequestEventType::StudentChanged, CollaborationRequestEventType::StudentChanged], $events->slice(1)->pluck('type')->values()->all());
        // A nota do evento é uma frase fixa: nunca o texto da identificação.
        $this->assertSame(['Identificação do aluno alterada.', 'Identificação do aluno retirada.'], $events->slice(1)->pluck('note')->values()->all());

        $this->assertSame('Sem aluno associado', $this->page($this->base, "/colaboracao/diretos/{$request->ulid}")['request']['student']['identification']);
    }

    #[Test]
    public function the_form_proposes_initials_of_the_requesters_own_students_and_nothing_crosses_to_the_other_account(): void
    {
        $personal = $this->personal($this->pro);
        $class = $this->makeClass($personal, '7.º B', [$this->pro->id => 'owner']);
        $this->enrolled($personal, $class, 'Ana Beatriz Costa', number: 3);

        $proposals = $this->page($this->pro, '/colaboracao/diretos/novo')['studentProposals'];
        $this->assertSame([['label' => 'Ana Beatriz Costa · 7.º B', 'proposal' => 'A. B. C. · 7.º B']], $proposals);

        $request = $this->directRequest($this->pro, $this->relationship, ['student_label' => 'A. B. C. · 7.º B']);

        $json = $this->propsJson($this->asPersonal($this->base)->get("/colaboracao/diretos/{$request->ulid}"));
        $this->assertStringNotContainsString('Ana Beatriz', $json);
        $this->assertStringNotContainsString($class->ulid, $json);
        // O envelope não tem nenhuma chave para alunos, turmas ou organizações.
        $this->assertSame([], array_values(array_filter(\Schema::getColumnListing('direct_collaboration_requests'), fn (string $column): bool => str_contains($column, 'student_id') || str_contains($column, 'organization') || str_contains($column, 'class'))));
    }

    #[Test]
    public function a_direct_request_takes_the_current_kinds_and_refuses_the_historical_ones(): void
    {
        foreach (['observation_monitoring', 'reflection_advice', 'direct_intervention', 'assessment_adaptations', 'communication_documentation'] as $kind) {
            $this->directRequest($this->pro, $this->relationship, ['kind' => $kind]);
        }

        foreach (['observation', 'consultation', 'support', 'collaboration', 'needs_appraisal'] as $kind) {
            $this->asPersonal($this->pro)->post('/colaboracao/diretos', ['relationship' => $this->relationship->ulid, 'kind' => $kind, 'purpose' => 'X'])
                ->assertSessionHasErrors('kind');
        }

        $this->assertSame(5, DirectCollaborationRequest::query()->count());
    }

    #[Test]
    public function other_needs_its_specification_which_the_notice_and_the_audit_never_carry(): void
    {
        $this->asPersonal($this->pro)->post('/colaboracao/diretos', ['relationship' => $this->relationship->ulid, 'kind' => 'other', 'purpose' => 'X'])
            ->assertSessionHasErrors(['kind_other' => 'Especifique o tipo de pedido.']);

        $request = $this->directRequest($this->pro, $this->relationship, ['kind' => 'other', 'kind_other' => 'Transição de ciclo']);

        $this->assertSame('Transição de ciclo', $request->kind_other);
        $this->assertSame('Outros', $request->kindLabel());
        $this->assertSame('Outros — Transição de ciclo', $request->kindFullLabel());

        // A página do pedido (as duas partes) mostra a forma completa.
        $json = $this->propsJson($this->asPersonal($this->base)->get("/colaboracao/diretos/{$request->ulid}"));
        $this->assertStringContainsString('Outros — Transição de ciclo', $json);

        // O aviso por email, a auditoria e os eventos nunca a levam.
        Mail::assertSent(PersonalCollaborationNoticeMail::class, function (PersonalCollaborationNoticeMail $mail): bool {
            $this->assertStringNotContainsString('Transição de ciclo', $mail->render());
            $this->assertStringNotContainsString('Outros', $mail->render());

            return true;
        });

        foreach (['audit_events', 'direct_collaboration_request_events', 'notifications'] as $table) {
            if (\Schema::hasTable($table)) {
                $this->assertStringNotContainsString('Transição de ciclo', (string) json_encode(DB::table($table)->get(), JSON_UNESCAPED_UNICODE), $table);
            }
        }
    }

    #[Test]
    public function the_emails_carry_no_pedagogical_content_and_respect_the_preference(): void
    {
        $this->directRequest($this->pro, $this->relationship, ['student_label' => 'ALUNO-FICTICIO', 'observations' => 'OBSERVACOES-FICTICIAS']);

        Mail::assertSent(PersonalCollaborationNoticeMail::class, function (PersonalCollaborationNoticeMail $mail): bool {
            $body = $mail->render();
            $this->assertTrue($mail->hasTo('base-ficticia@example.test'));
            $this->assertSame('Tem um pedido de colaboração no Lapispro', $mail->build()->subject);
            $this->assertStringContainsString('Tem um pedido de colaboração à espera na sua conta Lapispro.', $body);

            foreach (['FINALIDADE', 'ALUNO-FICTICIO', 'OBSERVACOES', 'Reflexão e aconselhamento', 'Professora Pro'] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $body);
            }

            return true;
        });

        Mail::fake();
        PersonalCollaborationSetting::query()->create(['user_id' => $this->base->id, 'email_notices' => false, 'accepts_invitations' => true]);
        $this->directRequest($this->pro, $this->relationship);
        Mail::assertNothingSent();
    }

    #[Test]
    public function after_the_relationship_ends_nothing_moves_forward_but_nothing_is_stuck(): void
    {
        $open = $this->directRequest($this->pro, $this->relationship);
        $committed = $this->directRequest($this->pro, $this->relationship);
        $this->gesture($this->base, $committed, 'accept')->assertRedirect();

        $this->asPersonal($this->base)->post("/colaboracao/colegas/{$this->relationship->ulid}/terminar")->assertRedirect();

        $this->assertSame(['withdraw'], $this->page($this->pro, "/colaboracao/diretos/{$open->ulid}")['request']['actions']);
        $this->assertSame([], $this->page($this->base, "/colaboracao/diretos/{$open->ulid}")['request']['actions']);
        $this->assertSame(['cancel_commitment'], $this->page($this->base, "/colaboracao/diretos/{$committed->ulid}")['request']['actions']);
        $this->gesture($this->base, $open, 'accept')->assertForbidden();

        // Novo pedido: a relação já não serve.
        $this->asPersonal($this->pro)->post('/colaboracao/diretos', ['relationship' => $this->relationship->ulid, 'kind' => 'reflection_advice', 'purpose' => 'X'])->assertNotFound();

        $this->gesture($this->pro, $open, 'withdraw')->assertRedirect();
        $this->gesture($this->base, $committed, 'cancel_commitment', ['note' => 'Terminou.'])->assertRedirect();
        $this->assertSame(CollaborationRequestStatus::Withdrawn, $open->fresh()->status);
        $this->assertSame(CollaborationRequestStatus::Unavailable, $committed->fresh()->status);
    }

    #[Test]
    public function a_downgraded_account_keeps_its_requests_but_cannot_start_new_ones(): void
    {
        $request = $this->directRequest($this->pro, $this->relationship);
        $this->subscribeOrganizationTo($this->personal($this->pro), 'base');

        $this->asPersonal($this->pro)->get('/colaboracao/diretos/novo')->assertForbidden();
        $this->gesture($this->pro, $request, 'follow_up', ['note' => 'Continua.'])->assertRedirect();
        $this->gesture($this->pro, $request, 'withdraw')->assertRedirect();
    }

    #[Test]
    public function the_due_date_changes_with_a_fixed_sentence(): void
    {
        $request = $this->directRequest($this->pro, $this->relationship, ['due_on' => '2026-10-20']);

        $this->gesture($this->pro, $request, 'change_due', ['due_on' => '2026-10-22'])->assertRedirect();
        $this->gesture($this->base, $request, 'change_due', ['due_on' => '2026-10-23'])->assertForbidden();

        $this->assertSame('Prazo alterado de 20/10/2026 para 22/10/2026.', $request->events()->latest('id')->value('note'));
    }

    #[Test]
    public function the_institutional_mechanism_is_proposed_when_both_belong_to_the_same_institution_without_being_imposed(): void
    {
        $this->assertSame([], $this->page($this->pro, '/colaboracao/diretos/novo')['relationships'][0]['shared_institutions']);

        $head = $this->plainUser('Responsável Fictícia');
        $school = $this->institution($head, [$this->pro, $this->base]);

        $shared = $this->page($this->pro, '/colaboracao/diretos/novo')['relationships'][0]['shared_institutions'];
        $this->assertSame([['ulid' => $school->ulid, 'name' => $school->name]], $shared);
        $this->assertSame($school->name, $this->page($this->pro, '/colaboracao/colegas')['relationships'][0]['shared_institutions'][0]['name']);

        // Não é uma proibição: o pedido pessoal continua possível.
        $this->directRequest($this->pro, $this->relationship);
        $this->assertSame(1, DirectCollaborationRequest::query()->count());

        // A trabalhar na instituição, a página di-lo.
        $props = AssertableInertia::fromTestResponse($this->actAs($this->pro, $school)->get('/colaboracao/colegas')->assertOk())->toArray()['props'];
        $this->assertSame(['name' => $school->name], $props['institution']);

        // Uma instituição só de um deles não conta.
        $other = $this->institution($this->plainUser('Outra Responsável'), [$this->pro]);
        $this->assertNotContains($other->ulid, array_column($this->page($this->pro, '/colaboracao/diretos/novo')['relationships'][0]['shared_institutions'], 'ulid'));
        $this->assertSame(OrganizationType::Institutional, Organization::query()->find($other->id)?->type);
    }

    #[Test]
    public function in_an_institution_the_list_stays_as_it_was_and_the_count_is_not_shared(): void
    {
        $this->directRequest($this->pro, $this->relationship);
        $head = $this->plainUser('Responsável Fictícia');
        $school = $this->institution($head, [$this->base]);

        // As props partilhadas acumulam-se entre pedidos no mesmo processo de teste.
        Inertia::flushShared();
        $props = AssertableInertia::fromTestResponse($this->actAs($this->base, $school)->get('/colaboracao/pedidos')->assertOk())->toArray()['props'];
        $this->assertArrayNotHasKey('direct', $props);
        $this->assertArrayNotHasKey('personalCollaborationAwaiting', $props);
        $this->assertSame([], $props['requests']);
    }
}
