<?php

namespace Tests\Feature\Collaboration;

use App\Actions\Collaboration\ReportCollaborationAbuse;
use App\Models\CollaborationInvitation;
use App\Models\CollaborationRelationship;
use App\Models\SupportCategory;
use App\Models\SupportMessage;
use App\Models\SupportRequest;
use App\Models\User;
use App\Support\Collaboration\PersonalCollaboration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SubscribesOrganizations;
use Tests\Feature\Collaboration\Concerns\BuildsPersonalCollaborationFixtures;
use Tests\TestCase;

/**
 * O QUE FALTAVA PARA LIGAR a colaboração direta entre contas pessoais (0.259.0;
 * docs/colaboracao-entre-contas-pessoais.md, secções 8, 9 e 13):
 *
 *  - a frase de minimização no convite, no formulário do pedido direto, na página de um pedido
 *    direto e em «Colegas» — vinda do servidor, por isso um teste do servidor lê-a;
 *  - a denúncia de um convite recebido e de um pedido direto, pela Central de Suporte, com SÓ
 *    metadados opacos (o tipo e o ULID) — nunca a apresentação, o texto do pedido, a
 *    identificação do aluno, notas ou endereços; 404 a quem não é parte; 404 com a chave
 *    desligada; o suporte não ganha leitura do pedido;
 *  - o comando com que o suporte identifica as contas envolvidas, sem o conteúdo.
 *
 * O relógio fixa-se ANTES de criar dados. SÓ DADOS FICTÍCIOS.
 */
class PersonalCollaborationActivationTest extends TestCase
{
    use BuildsPersonalCollaborationFixtures;
    use RefreshDatabase;
    use SubscribesOrganizations;

    private const INTRODUCTION = 'APRESENTACAO-FICTICIA-DO-CONVITE';

    private User $pro;

    private User $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enableCollaboration();
        $this->withoutVite();
        Mail::fake();

        $this->pro = $this->proAccount('Professora Pro Fictícia', 'pro-ficticia@example.test');
        $this->base = $this->baseAccount('Professora Base Fictícia', 'base-ficticia@example.test');
    }

    /**
     * @return array<string, mixed>
     */
    private function props(User $user, string $uri): array
    {
        Inertia::flushShared();

        return AssertableInertia::fromTestResponse($this->asPersonal($user)->get($uri)->assertOk())->toArray()['props'];
    }

    private function pendingInvitation(): CollaborationInvitation
    {
        $this->asPersonal($this->pro)->post('/colaboracao/colegas/convites', [
            'email' => $this->base->email,
            'introduction' => self::INTRODUCTION,
        ])->assertRedirect('/colaboracao/colegas');

        return CollaborationInvitation::query()->where('inviter_id', $this->pro->id)->latest('id')->firstOrFail();
    }

    /** Tudo o que o suporte guarda de um pedido, numa só cadeia, para procurar o que não pode lá estar. */
    private function everythingTheSupportKeeps(SupportRequest $support): string
    {
        return json_encode([
            $support->fresh()->getAttributes(),
            SupportMessage::query()->where('support_request_id', $support->id)->get()->map->getAttributes()->all(),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    // ------------------------------------------------------------ a frase

    #[Test]
    public function the_minimisation_sentence_reaches_colleagues_the_invitation_the_form_and_the_direct_request(): void
    {
        $this->assertSame(
            'Comunique apenas os dados necessários, a profissionais autorizados a intervir no percurso do aluno, e de acordo com as regras e instruções da sua escola.',
            PersonalCollaboration::DATA_NOTICE,
        );

        $this->assertSame(PersonalCollaboration::DATA_NOTICE, $this->props($this->pro, '/colaboracao/colegas')['dataNotice']);
        $this->assertSame(PersonalCollaboration::DATA_NOTICE, $this->props($this->base, '/colaboracao/colegas')['dataNotice'], 'Também a quem só recebe.');

        $relationship = $this->relate($this->pro, $this->base);
        $this->assertSame(PersonalCollaboration::DATA_NOTICE, $this->props($this->pro, '/colaboracao/diretos/novo')['dataNotice']);

        $request = $this->directRequest($this->pro, $relationship);
        foreach ([$this->pro, $this->base] as $party) {
            $personal = $this->props($party, "/colaboracao/diretos/{$request->ulid}")['personal'];
            $this->assertSame(PersonalCollaboration::DATA_NOTICE, $personal['dataNotice']);
            $this->assertSame("/colaboracao/diretos/{$request->ulid}/denunciar", $personal['reportEndpoint']);
        }
    }

    // ------------------------------------------------------------ a denúncia

    #[Test]
    public function reporting_a_received_invitation_opens_a_support_request_with_only_opaque_metadata(): void
    {
        $invitation = $this->pendingInvitation();

        $response = $this->asPersonal($this->base)->post("/colaboracao/colegas/convites/{$invitation->ulid}/denunciar", [
            'note' => 'Não conheço esta pessoa.',
        ]);

        $support = SupportRequest::query()->sole();
        $response->assertRedirect("/support/{$support->ulid}");

        $this->assertSame($this->base->id, $support->user_id);
        $this->assertSame(SupportCategory::Other, $support->category);
        $this->assertSame(ReportCollaborationAbuse::SUBJECT, $support->subject);
        $this->assertSame('colaboracao-convite:'.$invitation->ulid, $support->technical_reference);
        $this->assertSame($this->base->personalOrganization()->id, $support->organization_id);
        $this->assertStringContainsString('Não conheço esta pessoa.', (string) $support->description);

        $kept = $this->everythingTheSupportKeeps($support);
        foreach ([self::INTRODUCTION, 'pro-ficticia@example.test', 'Professora Pro Fictícia', $invitation->ulid.'/'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $kept);
        }
        $this->assertStringNotContainsString($invitation->ulid, (string) $support->technical_route, 'A rota entra mascarada.');

        // A denúncia não mexe no convite: recusar e bloquear continuam a ser gestos da pessoa.
        $this->assertSame('pending', $invitation->fresh()->status->value);

        $audit = DB::table('audit_events')->where('event', 'collaboration.reported')->sole();
        $this->assertNull($audit->organization_id);
        $this->assertSame('invitation', json_decode((string) $audit->properties, true)['subject']);
        $this->assertStringNotContainsString($support->reference, (string) $audit->properties.$audit->summary);
        $this->assertStringNotContainsString('APRESENTACAO', (string) $audit->properties.$audit->summary);
    }

    #[Test]
    public function the_reports_have_their_own_throttle_counter_with_the_same_numbers(): void
    {
        // Os números do suporte (6 por minuto), com prefixo próprio: falha se faltar.
        foreach (['personal-collaboration.invitations.report', 'personal-collaboration.requests.report'] as $name) {
            $this->assertContains('throttle:6,1,collaboration-report', Route::getRoutes()->getByName($name)?->gatherMiddleware() ?? [], $name);
        }

        $relationship = $this->relate($this->pro, $this->base);
        $request = $this->directRequest($this->pro, $relationship);
        $other = $this->proAccount('Outra Professora Fictícia', 'outra-ficticia@example.test');
        $this->asPersonal($other)->post('/colaboracao/colegas/convites', ['email' => $this->base->email])->assertRedirect('/colaboracao/colegas');
        $invitation = CollaborationInvitation::query()->where('inviter_id', $other->id)->latest('id')->firstOrFail();

        // Com o contador SEM prefixo do utilizador esgotado (o de `support.store`), denunciar continua a passar.
        for ($hit = 0; $hit < 100; $hit++) {
            RateLimiter::hit(sha1((string) $this->base->getAuthIdentifier()), 60);
        }
        $this->asPersonal($this->base)->post('/support', [])->assertStatus(429);

        $this->asPersonal($this->base)->post("/colaboracao/colegas/convites/{$invitation->ulid}/denunciar", ['note' => ''])->assertRedirect();
        $this->asPersonal($this->base)->post("/colaboracao/diretos/{$request->ulid}/denunciar", ['note' => ''])->assertRedirect();
        $this->assertSame(2, SupportRequest::query()->count());
    }

    #[Test]
    public function reporting_a_direct_request_never_copies_its_content_and_either_party_may_report(): void
    {
        $relationship = $this->relate($this->pro, $this->base);
        $request = $this->directRequest($this->pro, $relationship, [
            'student_label' => 'A. B. · 7.º B',
            'observations' => 'OBSERVACOES-FICTICIAS',
            'strategies_tried' => 'ESTRATEGIAS-FICTICIAS',
        ]);
        $this->gesture($this->base, $request, 'propose_alternative', ['note' => 'NOTA-DA-ALTERNATIVA'])->assertRedirect();

        $this->asPersonal($this->base)->post("/colaboracao/diretos/{$request->ulid}/denunciar")->assertRedirect();
        $this->asPersonal($this->pro)->post("/colaboracao/diretos/{$request->ulid}/denunciar", ['note' => ''])->assertRedirect();

        $this->assertSame(2, SupportRequest::query()->count());

        foreach (SupportRequest::query()->get() as $support) {
            $this->assertSame('colaboracao-pedido:'.$request->ulid, $support->technical_reference);
            $this->assertSame('/colaboracao/diretos/:id', $support->technical_route);
            $kept = $this->everythingTheSupportKeeps($support);
            // O nome e o endereço de quem denuncia estão lá (é a quem o suporte responde); os da outra parte não.
            $counterpart = $support->user_id === $this->base->id ? $this->pro : $this->base;
            foreach (['FINALIDADE-DIRETA-FICTICIA', 'OBSERVACOES-FICTICIAS', 'ESTRATEGIAS-FICTICIAS', 'A. B.', 'NOTA-DA-ALTERNATIVA', $counterpart->email, $counterpart->name] as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $kept);
            }
            $this->assertStringNotContainsString('Comentário de quem denuncia', (string) $support->description, 'Sem comentário, só a frase fixa.');
        }
    }

    #[Test]
    public function only_a_party_may_report_and_the_note_is_bounded(): void
    {
        $outsider = $this->proAccount('Terceira Fictícia', 'terceira@example.test');
        $invitation = $this->pendingInvitation();

        // Quem convidou não «recebeu» o convite; um terceiro também não.
        $this->asPersonal($this->pro)->post("/colaboracao/colegas/convites/{$invitation->ulid}/denunciar")->assertNotFound();
        $this->asPersonal($outsider)->post("/colaboracao/colegas/convites/{$invitation->ulid}/denunciar")->assertNotFound();
        $this->asPersonal($outsider)->post('/colaboracao/colegas/convites/01aaaaaaaaaaaaaaaaaaaaaaaa/denunciar')->assertNotFound();

        $this->asPersonal($this->base)->post("/colaboracao/colegas/convites/{$invitation->ulid}/resposta", ['response' => 'accept'])->assertRedirect();
        $relationship = CollaborationInvitation::query()->sole()->status->value === 'accepted'
            ? $this->relationshipBetween($this->pro, $this->base)
            : $this->fail('O convite não foi aceite.');
        $request = $this->directRequest($this->pro, $relationship);

        $this->asPersonal($outsider)->post("/colaboracao/diretos/{$request->ulid}/denunciar")->assertNotFound();
        $this->asPersonal($this->base)->post("/colaboracao/diretos/{$request->ulid}/denunciar", ['note' => str_repeat('x', ReportCollaborationAbuse::NOTE_MAX + 1)])
            ->assertSessionHasErrors('note');

        // Um convite aceite continua a poder ser denunciado por quem o aceitou.
        $this->asPersonal($this->base)->post("/colaboracao/colegas/convites/{$invitation->ulid}/denunciar")->assertRedirect();
        $this->assertSame(1, SupportRequest::query()->count());
    }

    #[Test]
    public function switched_off_the_report_routes_answer_404(): void
    {
        $relationship = $this->relate($this->pro, $this->base);
        $request = $this->directRequest($this->pro, $relationship);
        $invitation = CollaborationInvitation::query()->sole();

        config(['lapis.personal_collaboration_enabled' => false]);

        $this->asPersonal($this->base)->post("/colaboracao/diretos/{$request->ulid}/denunciar")->assertNotFound();
        $this->asPersonal($this->base)->post("/colaboracao/colegas/convites/{$invitation->ulid}/denunciar")->assertNotFound();
        $this->assertSame(0, SupportRequest::query()->count());
    }

    #[Test]
    public function the_support_lookup_names_the_accounts_and_nothing_of_the_content(): void
    {
        $relationship = $this->relate($this->pro, $this->base);
        $request = $this->directRequest($this->pro, $relationship, ['student_label' => 'A. B.', 'observations' => 'OBSERVACOES-FICTICIAS']);
        $invitation = CollaborationInvitation::query()->sole();

        $this->artisan('collaboration:report-lookup', ['reference' => 'colaboracao-pedido:'.$request->ulid])
            ->expectsOutputToContain('Professora Pro Fictícia · organização pessoal '.$this->pro->personalOrganization()->ulid)
            ->expectsOutputToContain('Professora Base Fictícia · organização pessoal '.$this->base->personalOrganization()->ulid)
            ->doesntExpectOutputToContain('FINALIDADE-DIRETA-FICTICIA')
            ->doesntExpectOutputToContain('OBSERVACOES-FICTICIAS')
            ->doesntExpectOutputToContain('A. B.')
            ->assertSuccessful();

        $this->artisan('collaboration:report-lookup', ['reference' => 'colaboracao-convite:'.strtoupper($invitation->ulid)])
            ->expectsOutputToContain('Professora Pro Fictícia')
            ->doesntExpectOutputToContain('base-ficticia@example.test')
            ->assertSuccessful();

        $this->artisan('collaboration:report-lookup', ['reference' => 'qualquer-coisa'])->assertExitCode(2);
        $this->artisan('collaboration:report-lookup', ['reference' => 'colaboracao-pedido:01aaaaaaaaaaaaaaaaaaaaaaaa'])->assertFailed();
    }

    #[Test]
    public function a_support_session_in_the_account_still_cannot_read_the_request_nor_report_on_its_behalf(): void
    {
        $relationship = $this->relate($this->pro, $this->base);
        $request = $this->directRequest($this->pro, $relationship);
        $operator = User::factory()->create(['is_platform_admin' => true]);

        $this->actingAs($this->base)->withSession([
            'organization_id' => $this->base->personalOrganization()->id,
            'impersonator_id' => $operator->id,
        ])->post("/colaboracao/diretos/{$request->ulid}/denunciar")->assertNotFound();

        $this->assertSame(0, SupportRequest::query()->count());
    }

    private function relationshipBetween(User $one, User $two): CollaborationRelationship
    {
        return CollaborationRelationship::activeBetween($one->id, $two->id) ?? $this->fail('Sem relação.');
    }
}
