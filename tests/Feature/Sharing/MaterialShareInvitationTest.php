<?php

namespace Tests\Feature\Sharing;

use App\Actions\Sharing\CrossAccountShares;
use App\Actions\Sharing\MaterialShareInvitations;
use App\Http\Controllers\InstrumentAccountShareController;
use App\Mail\MaterialShareInvitationMail;
use App\Mail\PersonalCollaborationNoticeMail;
use App\Models\AcademicYear;
use App\Models\AuditEvent;
use App\Models\CollaborationBlock;
use App\Models\CollaborationInvitationStatus;
use App\Models\CrossAccountShare;
use App\Models\Domain;
use App\Models\Instrument;
use App\Models\InstrumentType;
use App\Models\MaterialShareOptOut;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PersonalCollaborationSetting;
use App\Models\Scale;
use App\Models\SchoolClass;
use App\Models\Subject;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Services\Assessment\ActivateProfileVersion;
use App\Services\Assessment\InstrumentBuilder;
use App\Services\Assessment\ProfileBuilder;
use App\Support\Legal\TransversalAcceptance;
use App\Support\Privacy\BlindIndex;
use App\Support\Sharing\MaterialSharing;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * CONVITES DE PARTILHA A QUEM NÃO TEM CONTA (docs/partilha-de-materiais-entre-contas.md, «Convites a
 * quem não tem conta»): um único email transacional por partilha, atrás da segunda data legal
 * (`lapis.legal.material_sharing_invitations_effective_from`); o token de uso único guardado em hash; a
 * página pública; o registo pelo convite (conta Base, sem ensaio, só o email de verificação); a recusa e
 * o pedido para não receber mais; os limites e a suspensão, sem efeito visível para quem envia.
 *
 * SÓ DADOS FICTÍCIOS. NENHUM EMAIL REAL SAI: `Mail::fake` e `Notification::fake` em todos os testes.
 */
class MaterialShareInvitationTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private const TITLE = 'Ficha marcadora do título fictício';

    private const MESSAGE = 'Mensagem marcadora para a colega';

    private const INVITED = 'convidada.sem.conta@example.test';

    private User $author;

    /** O ulid e o endereço da última página do convite aberta (openInvitation). */
    private string $openedShare = '';

    private string $openedUrl = '/partilhas/convite';

    private Organization $authorOrg;

    private Instrument $instrument;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        config([
            'app.url' => 'https://lapispro.example.test',
            'lapis.personal_collaboration_enabled' => true,
            'lapis.material_sharing_enabled' => true,
            'lapis.legal.material_sharing_effective_from' => '2026-10-01',
            'lapis.legal.material_sharing_invitations_effective_from' => '2026-10-01',
        ]);
        Mail::fake();
        Notification::fake();

        $this->author = User::factory()->create(['name' => 'Autora Fictícia', 'email' => 'autora@example.test']);
        $this->authorOrg = $this->author->personalOrganization();
        $this->authorOrg->forceFill(['name' => 'Escola Fictícia do Alto Marcador'])->save();
        $this->subscribeOrganizationTo($this->authorOrg, 'pro');
        $this->instrument = $this->instrumentOf($this->authorOrg, $this->author, self::TITLE);
    }

    // ------------------------------------------------------------------ fixtures

    private function instrumentOf(Organization $organization, User $owner, string $title): Instrument
    {
        return $this->inTenant($organization, function () use ($organization, $owner, $title): Instrument {
            $year = AcademicYear::create(['label' => '2026/2027', 'starts_on' => '2026-09-14', 'ends_on' => '2027-06-30', 'status' => 'active', 'country_code' => 'PT']);
            $period = $year->periods()->create(['label' => '1.º Semestre', 'kind' => 'term', 'sequence' => 1, 'starts_on' => '2026-09-14', 'ends_on' => '2027-01-29', 'status' => 'open']);
            $subject = Subject::factory()->recycle($organization)->create(['name' => 'Português']);
            $profile = app(ProfileBuilder::class)->create(
                ['academic_year_id' => $year->id, 'subject_id' => $subject->id, 'name' => 'Perfil fictício', 'description' => 'Teste'],
                Scale::where('name', 'Escala 1 a 5')->firstOrFail()->id,
                [['name' => 'Oralidade', 'weight' => 100]],
                ['7.º'],
            );
            $version = app(ActivateProfileVersion::class)->activate($profile->draftVersion(), $owner);
            Domain::query()->where('name', 'Oralidade')->update(['code' => 'OR']);

            $class = SchoolClass::create([
                'academic_year_id' => $year->id, 'subject_id' => $subject->id, 'label' => '7.º A',
                'grade_level' => '7.º', 'status' => 'active', 'assessment_profile_version_id' => $version->id,
            ]);
            $class->teachers()->attach($owner, ['role' => 'owner']);

            return app(InstrumentBuilder::class)->create($class, [
                'academic_period_id' => $period->id,
                'instrument_type_id' => InstrumentType::where('code', 'TEST')->firstOrFail()->id,
                'title' => $title,
                'applied_on' => '2026-10-15',
                'status' => 'prepared',
                'counts_toward_classification' => true,
                'purpose' => 'summative',
                'total_points' => 20,
            ], [
                ['code' => 'Q1', 'label' => 'Leitura em voz alta', 'points_possible' => 20, 'domains' => [['domain_id' => (int) Domain::query()->where('code', 'OR')->value('id'), 'allocation_percent' => 100]]],
            ]);
        });
    }

    /**
     * Pré-visualiza e envia, como a interface.
     *
     * @return TestResponse<Response>
     */
    private function send(string $email, ?string $message = self::MESSAGE, ?User $as = null, ?Instrument $instrument = null): TestResponse
    {
        $as ??= $this->author;
        $instrument ??= $this->instrument;
        $organization = $as->is($this->author) ? $this->authorOrg : $as->personalOrganization();

        $hash = $this->actAs($as, $organization)->postJson("/instruments/{$instrument->ulid}/partilhas-externas/pre-visualizacao", ['message' => $message])->json('snapshot_hash');

        return $this->actAs($as, $organization)
            ->from("/instruments/{$instrument->ulid}")
            ->post("/instruments/{$instrument->ulid}/partilhas-externas", ['email' => $email, 'message' => $message, 'snapshot_hash' => is_string($hash) ? $hash : str_repeat('0', 64)]);
    }

    private function lastShare(): CrossAccountShare
    {
        return CrossAccountShare::query()->orderByDesc('id')->firstOrFail();
    }

    private function sentInvitation(?string $to = self::INVITED): MaterialShareInvitationMail
    {
        $mails = Mail::sent(MaterialShareInvitationMail::class, fn (MaterialShareInvitationMail $mail): bool => $mail->hasTo((string) $to));
        $this->assertCount(1, $mails, 'Devia ter saído exatamente um convite para '.$to);

        /** @var MaterialShareInvitationMail $mail */
        $mail = $mails->first();

        return $mail;
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>
     */
    private function props(TestResponse $response): array
    {
        return AssertableInertia::fromTestResponse($response->assertOk())->toArray()['props'];
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, mixed>|null
     */
    private function toast(TestResponse $response): ?array
    {
        $flash = session(SessionKey::FLASH_DATA);

        return is_array($flash) && is_array($flash['toast'] ?? null) ? $flash['toast'] : null;
    }

    private function sweep(): void
    {
        $this->artisan('collaboration:sweep-invitations')->assertSuccessful();
    }

    /**
     * Uma partilha com convite já entregue, como `deliver` a deixa.
     *
     * @return array{CrossAccountShare, string}
     */
    private function invitedShare(string $email = self::INVITED): array
    {
        $this->send($email)->assertSessionHasNoErrors();
        $this->asGuest();

        return [$this->lastShare()->refresh(), $this->sentInvitation($email)->token];
    }

    /** Sai da sessão de quem enviou: os pedidos seguintes são de quem recebeu o convite, sem conta. */
    private function asGuest(): void
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
    }

    // ------------------------------------------------------------------ sem a data, nada muda

    #[Test]
    public function without_the_invitations_date_nothing_is_sent_and_the_public_routes_do_not_exist(): void
    {
        config(['lapis.legal.material_sharing_invitations_effective_from' => null]);

        $response = $this->send(self::INVITED)->assertSessionHasNoErrors();

        $this->assertSame(['type' => 'success', 'message' => 'Enviado. Se o endereço for de uma conta do Lapispro com o e-mail confirmado e a pessoa receber convites, vê a partilha em «Colaboração › Materiais», no separador «Convites».'], $this->toast($response));
        Mail::assertNothingSent();
        $share = $this->lastShare();
        $this->assertNull($share->token_hash);
        $this->assertNull($share->invited_at);

        $this->get('/partilhas/convite/'.str_repeat('a', 40))->assertNotFound();
        $this->get('/partilhas/convite')->assertNotFound();
        $this->post('/partilhas/convite/recusar')->assertNotFound();

        // A página do elemento fica como era: a contagem, sem a chave dos convites.
        $props = $this->props($this->actAs($this->author, $this->authorOrg)->get("/instruments/{$this->instrument->ulid}"));
        $this->assertSame(['count' => 1], $props['accountSharingSummary']);
    }

    #[Test]
    public function with_a_future_invitations_date_nothing_is_sent_either(): void
    {
        config(['lapis.legal.material_sharing_invitations_effective_from' => '2026-12-01']);

        $this->send(self::INVITED)->assertSessionHasNoErrors();

        Mail::assertNothingSent();
        $this->assertNull($this->lastShare()->token_hash);
    }

    // ------------------------------------------------------------------ o envio

    #[Test]
    public function an_address_without_account_gets_one_invitation_and_the_answer_is_the_same_whatever_the_address(): void
    {
        $existing = User::factory()->create(['email' => 'colega.com.conta@example.test']);
        $unverified = User::factory()->unverified()->create(['email' => 'por.confirmar@example.test']);

        $answers = [];
        foreach ([self::INVITED, $existing->email, $unverified->email] as $email) {
            $response = $this->send($email)->assertSessionHasNoErrors()->assertRedirect("/instruments/{$this->instrument->ulid}");
            $answers[] = [$response->getStatusCode(), $this->toast($response)];
        }

        $this->assertCount(1, array_unique(array_map('serialize', $answers)), 'A resposta não pode dizer se o endereço tem conta.');
        $this->assertSame(InstrumentAccountShareController::sentMessage(), $answers[0][1]['message']);
        $this->assertTrue($answers[0][1]['persistent']);
        $this->assertSame('Enviado. A pessoa pode ver a partilha na conta desse endereço; se não a tiver, pode receber um convite. Avise-a também: se criar conta com este endereço e o confirmar até 29/10/2026, a partilha aparece-lhe.', $answers[0][1]['message']);

        // Um convite, só para o endereço sem conta; o aviso habitual, só para a conta confirmada; nada à por confirmar.
        $mail = $this->sentInvitation();
        Mail::assertSent(PersonalCollaborationNoticeMail::class, fn (PersonalCollaborationNoticeMail $notice): bool => $notice->hasTo($existing->email));
        Mail::assertNotSent(MaterialShareInvitationMail::class, fn (MaterialShareInvitationMail $sent): bool => ! $sent->hasTo(self::INVITED));
        Mail::assertNotSent(PersonalCollaborationNoticeMail::class, fn (PersonalCollaborationNoticeMail $notice): bool => $notice->hasTo($unverified->email));

        // O token só existe no email: na base de dados, o hash.
        $share = CrossAccountShare::query()->where('email_hash', BlindIndex::of('material-share:'.self::INVITED))->sole();
        $this->assertSame(40, strlen($mail->token));
        $this->assertSame(hash('sha256', $mail->token), $share->token_hash);
        $this->assertNotNull($share->invited_at);
        foreach (DB::table('cross_account_shares')->get() as $row) {
            $this->assertStringNotContainsString($mail->token, json_encode($row, JSON_THROW_ON_ERROR));
        }

        // Quem enviou nunca vê se saiu convite: nada do token nem da data do convite no que lê.
        $listing = $this->actAs($this->author, $this->authorOrg)->get('/colaboracao/materiais?separador=por-mim');
        $json = json_encode($this->props($listing), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('invited', $json);
        $this->assertStringNotContainsString('token', $json);
    }

    #[Test]
    public function the_invitation_is_sent_after_the_response_and_says_what_article_14_asks_without_content(): void
    {
        $this->send(self::INVITED)->assertSessionHasNoErrors();
        $mail = $this->sentInvitation();
        $html = $mail->render();

        $this->assertSame('Um material pedagógico partilhado consigo no Lapispro', $mail->subject);
        $this->assertStringContainsString('Autora Fictícia partilhou consigo um material pedagógico no Lapispro', $html);
        // Porque recebe, de onde veio o endereço, que é a única mensagem.
        $this->assertStringContainsString('indicou o seu endereço de e-mail para lhe fazer chegar esta partilha', $html);
        $this->assertStringContainsString('É a única mensagem que lhe enviamos sobre ela.', $html);
        // Quem trata os dados, a oposição com o contacto, a Política e a recusa.
        $this->assertStringContainsString('Responsável pelo tratamento dos dados: '.e((string) config('lapis.legal.controller_name')), $html);
        $this->assertStringContainsString('Pode opor-se a este tratamento', $html);
        $this->assertStringContainsString((string) config('lapis.legal.privacy_email'), $html);
        $this->assertStringContainsString('https://lapispro.example.test/privacidade', $html);
        $this->assertStringContainsString('https://lapispro.example.test/partilhas/convite/'.$mail->token, $html);
        $this->assertStringContainsString('https://lapispro.example.test/partilhas/convite/'.$mail->token.'#recusar', $html);
        $this->assertStringContainsString('https://lapispro.example.test/partilhas/convite/'.$mail->token.'#nao-receber', $html);
        $this->assertStringContainsString('válido até 29/10/2026', $html);

        // Nunca a mensagem, o título, o conteúdo, a escola nem conteúdo comercial.
        foreach ([self::MESSAGE, self::TITLE, 'Leitura em voz alta', $this->authorOrg->name, 'Pro', 'experimental', 'preço', 'desconto'] as $absent) {
            $this->assertStringNotContainsString($absent, $html, 'O convite não pode levar: '.$absent);
        }
    }

    #[Test]
    public function the_links_come_from_app_url_never_from_the_request_host(): void
    {
        $hash = $this->actAs($this->author, $this->authorOrg)->postJson("/instruments/{$this->instrument->ulid}/partilhas-externas/pre-visualizacao", [])->json('snapshot_hash');
        $this->actAs($this->author, $this->authorOrg)
            ->withHeader('Host', 'atacante.example.test')
            ->post("http://atacante.example.test/instruments/{$this->instrument->ulid}/partilhas-externas", ['email' => self::INVITED, 'snapshot_hash' => $hash])
            ->assertSessionHasNoErrors();

        $html = $this->sentInvitation()->render();

        $this->assertStringNotContainsString('atacante', $html);
        $this->assertStringContainsString('https://lapispro.example.test/partilhas/convite/', $html);
    }

    #[Test]
    public function a_sender_name_with_contact_details_is_replaced(): void
    {
        $this->author->forceFill(['name' => 'Ana ligue 912 345 678'])->save();

        $this->send(self::INVITED)->assertSessionHasNoErrors();
        $html = $this->sentInvitation()->render();

        $this->assertStringContainsString('Um utilizador do Lapispro partilhou consigo', $html);
        $this->assertStringNotContainsString('912', $html);
        $this->assertSame('Um utilizador do Lapispro', MaterialShareInvitations::displayName('Rui www.exemplo.pt'));
        $this->assertSame('Rui Fictício', MaterialShareInvitations::displayName('  Rui   Fictício '));
        foreach (['Ana premio.xyz', 'Ana lapispro-seguro.info', 'bit.co/abc', 'exemplo[.]com', 'Ana (escola)', 'Ana_2', str_repeat('Ana ', 21)] as $name) {
            $this->assertSame('Um utilizador do Lapispro', MaterialShareInvitations::displayName($name), $name);
        }
        $this->assertSame('Prof.ª Ana M. Sá-Costa', MaterialShareInvitations::displayName('Prof.ª Ana M. Sá-Costa'));
    }

    #[Test]
    public function a_second_share_to_the_same_address_does_not_send_a_second_invitation(): void
    {
        $other = $this->inTenant($this->authorOrg, fn () => app(InstrumentBuilder::class)->create($this->instrument->schoolClass, [
            'academic_period_id' => $this->instrument->academic_period_id,
            'instrument_type_id' => $this->instrument->instrument_type_id,
            'title' => 'Outra ficha fictícia', 'applied_on' => '2026-10-16', 'status' => 'prepared',
            'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
        ], [['code' => 'Q1', 'label' => 'Uma questão', 'points_possible' => 10, 'domains' => []]]));

        $this->send(self::INVITED)->assertSessionHasNoErrors();
        $this->send(self::INVITED, null, null, $other)->assertSessionHasNoErrors();

        $this->sentInvitation();
        $this->assertSame(1, CrossAccountShare::query()->whereNotNull('invited_at')->count());
    }

    // ------------------------------------------------------------------ a página pública

    /**
     * Como a ligação do email: valida o token, guarda o hash na sessão e redireciona para a página sem
     * token, que se devolve.
     *
     * @return TestResponse<Response>
     */
    private function openInvitation(string $token): TestResponse
    {
        $response = $this->get('/partilhas/convite/'.$token)->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringNotContainsString($token, $location);
        $query = (string) parse_url($location, PHP_URL_QUERY);
        parse_str($query, $parameters);
        $this->openedShare = is_string($parameters['partilha'] ?? null) ? $parameters['partilha'] : '';
        $this->openedUrl = '/partilhas/convite'.($query === '' ? '' : '?'.$query);

        return $this->get($this->openedUrl);
    }

    /**
     * Recusa (e, com `$optOut`, opõe-se) na página aberta, como o formulário: com o ulid da partilha mostrada.
     *
     * @return TestResponse<Response>
     */
    private function declineOpened(bool $optOut = false, ?string $share = null): TestResponse
    {
        return $this->post('/partilhas/convite/recusar', ['opt_out' => $optOut ? '1' : '0', 'share' => $share ?? $this->openedShare]);
    }

    /** @return array<string, mixed> */
    private function stateOf(string $token, bool $asGuest = true): array
    {
        if ($asGuest) {
            $this->asGuest();
        }

        return array_intersect_key($this->props($this->openInvitation($token)), ['state' => true, 'viewer' => true, 'optedOut' => true, 'canOptOut' => true]);
    }

    /** @return array<string, mixed> */
    private function currentState(): array
    {
        return array_intersect_key($this->props($this->get($this->openedUrl)), ['state' => true, 'optedOut' => true, 'canOptOut' => true]);
    }

    #[Test]
    public function a_guest_sees_who_invites_and_the_validity_never_the_title_the_message_or_the_address(): void
    {
        [, $token] = $this->invitedShare();

        $response = $this->openInvitation($token)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $props = $this->props($response);

        $this->assertSame('open', $props['state']);
        $this->assertSame('Autora Fictícia', $props['senderName']);
        $this->assertSame('29/10/2026', $props['expiresOn']);
        $this->assertTrue($props['canJoin']);
        $this->assertSame('guest', $props['viewer']);
        $json = json_encode($props, JSON_THROW_ON_ERROR);
        foreach ([self::TITLE, self::MESSAGE, self::INVITED, $this->authorOrg->name, $token] as $absent) {
            $this->assertStringNotContainsString($absent, $json);
        }

        // Para depois do registo: só o destino. O endereço NÃO fica escrito no registo (reencaminhamentos).
        $this->assertSame('/colaboracao/materiais?separador=convites', session('url.intended'));
        $this->assertNull(session('invitation_email'));
        $this->get(route('register'))->assertInertia(fn ($page) => $page->where('prefillEmail', null));
    }

    #[Test]
    public function the_token_is_not_left_in_the_session_nor_in_the_page(): void
    {
        [, $token] = $this->invitedShare();

        $this->openInvitation($token)->assertOk();

        $this->assertSame([$this->openedShare => hash('sha256', $token)], session('material_share_invitations'));
        $this->assertStringNotContainsString($token, (string) json_encode(session()->all()));
        $this->assertStringNotContainsString($token, (string) session('_previous.url'));
    }

    #[Test]
    public function an_unknown_used_revoked_accepted_or_expired_token_shows_the_same_page(): void
    {
        $this->assertSame(['state' => 'invalid'], $this->stateOf(str_repeat('Z', 40)));
        $this->assertSame(['state' => 'invalid'], $this->stateOf('curto'));

        // Retirada por quem enviou.
        [$revoked, $token] = $this->invitedShare();
        $this->actAs($this->author, $this->authorOrg)->post("/colaboracao/materiais/{$revoked->ulid}/retirar")->assertSessionHasNoErrors();
        $this->assertNull($revoked->refresh()->token_hash);
        $this->assertSame(['state' => 'invalid'], $this->stateOf($token));

        // Expirada (a rotina apaga o token).
        [$expiring, $second] = $this->invitedShare('outra.sem.conta@example.test');
        $this->travel(15)->days();
        $this->assertSame(['state' => 'invalid'], $this->stateOf($second));
        $this->sweep();
        $this->assertNull($expiring->refresh()->token_hash);
        $this->assertSame(CollaborationInvitationStatus::Expired, $expiring->status);
    }

    #[Test]
    public function a_support_session_cannot_open_nor_decline_an_invitation(): void
    {
        [, $token] = $this->invitedShare();

        $this->withSession(['impersonator_id' => $this->author->id])->get('/partilhas/convite/'.$token)->assertForbidden();
        $map = [$this->lastShare()->ulid => hash('sha256', $token)];
        $this->withSession(['impersonator_id' => $this->author->id, 'material_share_invitations' => $map])->get('/partilhas/convite?partilha='.$this->lastShare()->ulid)->assertForbidden();
        $this->withSession(['impersonator_id' => $this->author->id, 'material_share_invitations' => $map])->post('/partilhas/convite/recusar', ['share' => $this->lastShare()->ulid])->assertForbidden();
        $this->assertSame(CollaborationInvitationStatus::Pending, $this->lastShare()->status);
    }

    #[Test]
    public function the_public_routes_have_their_own_throttle_counters(): void
    {
        $open = Route::getRoutes()->getByName('material-sharing.invitation.show');
        $current = Route::getRoutes()->getByName('material-sharing.invitation.current');
        $decline = Route::getRoutes()->getByName('material-sharing.invitation.decline');

        $this->assertNotNull($open);
        $this->assertNotNull($current);
        $this->assertNotNull($decline);
        $this->assertContains('throttle:60,1,material-share-invitation', $open->gatherMiddleware());
        $this->assertContains('throttle:60,1,material-share-invitation', $current->gatherMiddleware());
        $this->assertContains('throttle:6,1,material-share-invitation-decline', $decline->gatherMiddleware());
        $this->assertNotContains('auth', $open->gatherMiddleware());
        $this->assertSame('partilhas/convite/{token}', $open->uri());
        $this->assertSame('partilhas/convite', $current->uri());
        $this->assertSame('partilhas/convite/recusar', $decline->uri());
    }

    // ------------------------------------------------------------------ registar-se pelo convite

    #[Test]
    public function registering_through_the_invitation_gives_a_base_account_and_the_share_waits_in_invitations(): void
    {
        [$share, $token] = $this->invitedShare();
        Mail::fake();

        $this->openInvitation($token)->assertOk();
        $this->post(route('register.store'), [
            'name' => 'Convidada Fictícia',
            'email' => self::INVITED,
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertRedirect('/colaboracao/materiais?separador=convites');

        $user = User::query()->where('email', self::INVITED)->sole();
        $organization = $user->personalOrganization();

        // Base, sem ensaio do Pro, sem nenhum email além da verificação (nenhuma comunicação comercial).
        $subscriptions = OrganizationSubscription::withoutGlobalScopes()->where('organization_id', $organization->id)->with('plan')->get();
        $this->assertCount(1, $subscriptions);
        $this->assertSame('base', $subscriptions->sole()->plan->key);
        $this->assertNotSame(SubscriptionStatus::Trial, $subscriptions->sole()->status);
        Notification::assertSentTo($user, VerifyEmail::class);
        Notification::assertSentTimes(VerifyEmail::class, 1);
        Notification::assertCount(1);
        Mail::assertNothingSent();

        // Sem confirmar o email, não vê o convite (o `verified` manda-a para a confirmação); a página do
        // convite diz-lhe que confirme o endereço.
        $this->actAs($user, $organization)->get('/colaboracao/materiais?separador=convites')->assertRedirect(route('verification.notice'));
        $this->assertSame(0, app(CrossAccountShares::class)->pendingFor($user)->count());
        $this->assertSame('unverified', $this->props($this->actAs($user, $organization)->get($this->openedUrl))['viewer']);
        $resent = $this->props($this->actAs($user, $organization)->withSession(['status' => 'verification-link-sent'])->get($this->openedUrl));
        $this->assertTrue($resent['verificationSent']);

        // Confirmado o email (no mesmo navegador), volta à lista dos convites e vê a partilha.
        $verify = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1(self::INVITED)]);
        $this->actAs($user, $organization)->get($verify)->assertRedirect('/colaboracao/materiais?separador=convites');

        $user->refresh();
        $props = $this->props($this->actAs($user, $organization)->get('/colaboracao/materiais?separador=convites'));
        $this->assertSame(1, $props['materialSharesAwaiting']);

        // Aceita: o endereço e o token apagam-se, e a partilha passa a «Partilhados comigo».
        $this->actAs($user, $organization)->post("/colaboracao/materiais/{$share->ulid}/resposta", ['decision' => 'accept'])
            ->assertRedirect("/colaboracao/materiais/{$share->ulid}");
        $share->refresh();
        $this->assertSame(CollaborationInvitationStatus::Accepted, $share->status);
        $this->assertSame($user->id, $share->recipient_id);
        $this->assertNull($share->email);
        $this->assertNull($share->token_hash);
        $this->assertSame(1, app(CrossAccountShares::class)->acceptedFor($user)->count());

        // Conta nova, sem turmas: a página da partilha aceite não tem turmas para onde copiar.
        $material = $this->props($this->actAs($user, $organization)->get("/colaboracao/materiais/{$share->ulid}"));
        $this->assertSame('accepted', $material['share']['state']);
        $this->assertSame([], $material['classes']);

        // A ligação do email já não serve (a página diz que pode ter sido aceite).
        $this->assertSame(['state' => 'invalid'], $this->stateOf($token));
    }

    #[Test]
    public function confirming_the_email_in_another_browser_still_leads_to_the_invitations(): void
    {
        $this->invitedShare();

        // A conta criada pelo registo, sem o destino na sessão (outro navegador ou aparelho).
        $this->post(route('register.store'), [
            'name' => 'Convidada Fictícia',
            'email' => self::INVITED,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);
        $user = User::query()->where('email', self::INVITED)->sole();
        $this->flushSession();

        $verify = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $user->id, 'hash' => sha1(self::INVITED)]);
        $this->actAs($user, $user->personalOrganization())->get($verify)
            ->assertRedirect('/colaboracao/materiais?separador=convites');
    }

    #[Test]
    public function without_a_pending_share_or_without_the_date_the_confirmation_goes_where_it_always_went(): void
    {
        $this->invitedShare();
        $home = config('fortify.home').'?verified=1';

        $other = User::factory()->unverified()->create(['email' => 'outra.pessoa@example.test']);
        $verify = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $other->id, 'hash' => sha1($other->email)]);
        $this->actingAs($other)->get($verify)->assertRedirect($home);

        config(['lapis.legal.material_sharing_invitations_effective_from' => null]);
        $this->flushSession();
        $invited = User::factory()->unverified()->create(['email' => self::INVITED]);
        $verify = URL::temporarySignedRoute('verification.verify', now()->addHour(), ['id' => $invited->id, 'hash' => sha1(self::INVITED)]);
        $this->actingAs($invited)->get($verify)->assertRedirect($home);
    }

    #[Test]
    public function with_the_single_acceptance_of_the_terms_the_invited_person_still_registers_and_reaches_the_share(): void
    {
        // A Declaração de Responsabilidade só pode vigorar a partir de 2027-01-01.
        $this->freezeToday('2027-01-10');
        // Convida antes de a data valer: a partir dela, quem envia teria primeiro de aceitar as condições.
        [, $token] = $this->invitedShare();
        config(['lapis.legal.terms_responsibility_effective_from' => '2027-01-08']);
        $this->assertTrue(TransversalAcceptance::required());
        $this->post(route('logout'));
        $this->flushSession();

        $this->openInvitation($token)->assertOk();
        $this->post(route('register.store'), [
            'name' => 'Convidada Fictícia',
            'email' => self::INVITED,
            'password' => 'password',
            'password_confirmation' => 'password',
            'accept_conditions' => '1',
            'conditions_text_hash' => TransversalAcceptance::form()['text_hash'],
        ])->assertRedirect('/colaboracao/materiais?separador=convites');
    }

    #[Test]
    public function a_signed_in_account_of_the_invited_address_goes_straight_to_the_share(): void
    {
        [$share, $token] = $this->invitedShare();
        // A conta é criada depois do convite (por exemplo, sem passar pela ligação).
        $user = User::factory()->create(['email' => self::INVITED]);

        $this->actAs($user, $user->personalOrganization())->get('/partilhas/convite/'.$token)->assertRedirect('/partilhas/convite?partilha='.$share->ulid);
        $this->actAs($user, $user->personalOrganization())->get('/partilhas/convite?partilha='.$share->ulid)
            ->assertRedirect("/colaboracao/materiais/{$share->ulid}");
    }

    #[Test]
    public function signed_in_the_page_says_why_the_share_does_not_show(): void
    {
        [$share, $token] = $this->invitedShare();

        // Outra conta: só que é outra (e «Terminar sessão» na página).
        $other = User::factory()->create(['email' => 'outra.pessoa@example.test']);
        $this->actAs($other, $other->personalOrganization());
        $this->assertSame(['state' => 'open', 'viewer' => 'other'], $this->stateOf($token, false));
        $this->assertSame(0, app(CrossAccountShares::class)->pendingFor($other)->count());
        $this->actAs($other, $other->personalOrganization())->get("/colaboracao/materiais/{$share->ulid}")->assertNotFound();
        $this->assertNull(session('url.intended'));

        // A conta do endereço, que bloqueou quem enviou.
        $this->asGuest();
        $invited = User::factory()->create(['email' => self::INVITED]);
        CollaborationBlock::query()->forceCreate(['blocker_id' => $invited->id, 'blocked_id' => $this->author->id]);
        $this->actAs($invited, $invited->personalOrganization());
        $this->assertSame(['state' => 'open', 'viewer' => 'blocked'], $this->stateOf($token, false));

        // A conta do endereço, com a receção de convites desligada.
        CollaborationBlock::query()->delete();
        PersonalCollaborationSetting::query()->forceCreate(['user_id' => $invited->id, 'accepts_invitations' => false]);
        $this->assertSame(['state' => 'open', 'viewer' => 'not-accepting'], $this->stateOf($token, false));
    }

    // ------------------------------------------------------------------ recusar e não receber mais

    #[Test]
    public function declining_by_the_link_keeps_only_the_opt_out_until_the_end_of_the_validity(): void
    {
        [$share, $token] = $this->invitedShare();
        $this->openInvitation($token);

        $this->declineOpened()->assertRedirect($this->openedUrl)->assertStatus(303);
        $this->assertSame(['state' => 'declined', 'optedOut' => false, 'canOptOut' => true], $this->currentState());

        $share->refresh();
        $this->assertSame(CollaborationInvitationStatus::Declined, $share->status);
        $this->assertSame(0, MaterialShareOptOut::query()->count());
        // Para quem enviou, continua «À espera de resposta» até ao fim da validade.
        $this->assertSame('À espera de resposta', $share->labelForSender());
        $this->assertSame(self::INVITED, $share->email);

        // A mesma ligação, depois: ainda permite opor-se (e só isso).
        $this->assertSame(['state' => 'declined', 'optedOut' => false, 'canOptOut' => true], $this->stateOf($token));
        $this->declineOpened(true)->assertRedirect($this->openedUrl);
        $this->assertSame(['state' => 'declined', 'optedOut' => true, 'canOptOut' => false], $this->currentState());
        $this->assertNull($share->refresh()->token_hash);
        $this->assertSame(1, MaterialShareOptOut::query()->count());

        // Depois de se opor, a ligação já não serve.
        $this->assertSame(['state' => 'invalid'], $this->stateOf($token));
        $this->assertTrue(AuditEvent::withoutGlobalScope('organization')->where('event', 'cross_account_share.declined')->exists());
    }

    #[Test]
    public function after_the_validity_a_declined_invitation_no_longer_allows_anything(): void
    {
        [, $token] = $this->invitedShare();
        $this->openInvitation($token);
        $this->declineOpened();

        $this->travel(15)->days();
        $this->assertSame(['state' => 'invalid'], $this->stateOf($token));
        $this->sweep();
        $this->assertNull($this->lastShare()->token_hash);
    }

    #[Test]
    public function opting_out_keeps_only_the_blind_index_of_the_canonical_address_and_stops_future_invitations(): void
    {
        [, $token] = $this->invitedShare('ana.convidada+escola@gmail.com');
        $this->openInvitation($token);

        $this->declineOpened(true)->assertRedirect($this->openedUrl);
        $this->assertSame(['state' => 'declined', 'optedOut' => true, 'canOptOut' => false], $this->currentState());

        $optOut = MaterialShareOptOut::query()->sole();
        $this->assertSame(MaterialSharing::invitationAddressHash('anaconvidada@gmail.com'), $optOut->address_hash);
        $this->assertSame(['id', 'address_hash', 'created_at'], Schema::getColumnListing('material_share_opt_outs'));

        // Outra pessoa partilha com uma variante do mesmo endereço: a resposta é a mesma, e nada sai.
        $colleague = User::factory()->create(['name' => 'Colega Fictício', 'email' => 'colega@example.test']);
        $this->subscribeOrganizationTo($colleague->personalOrganization(), 'pro');
        $instrument = $this->instrumentOf($colleague->personalOrganization(), $colleague, 'Ficha do colega');
        Mail::fake();

        $response = $this->send('Ana.Convidada@googlemail.com', null, $colleague, $instrument)->assertSessionHasNoErrors();
        $this->assertSame(InstrumentAccountShareController::sentMessage(), $this->toast($response)['message']);
        Mail::assertNothingSent();
        $this->assertNull($this->lastShare()->invited_at);
        $this->assertSame('opted_out', AuditEvent::withoutGlobalScope('organization')->where('event', 'cross_account_share.invitation_withheld')->sole()->properties['reason'] ?? null);
    }

    #[Test]
    public function the_privacy_contact_records_and_withdraws_an_opt_out_from_a_hidden_question(): void
    {
        $question = 'Endereço de e-mail da pessoa (não é mostrado nem guardado)';

        $this->artisan('lapis:material-share-opt-out')
            ->expectsQuestion($question, 'Pessoa.Ficticia+x@Gmail.com')
            ->expectsOutput('Pedido registado: este endereço deixa de receber convites de partilha de materiais.')
            ->doesntExpectOutputToContain('ficticia')
            ->assertSuccessful();
        $this->assertSame(MaterialSharing::invitationAddressHash('pessoaficticia@gmail.com'), MaterialShareOptOut::query()->sole()->address_hash);

        $this->artisan('lapis:material-share-opt-out')->expectsQuestion($question, 'pessoaficticia@gmail.com')
            ->expectsOutput('O pedido já estava registado para este endereço. Nada foi alterado.')->assertSuccessful();

        // Nada sai para esse endereço.
        $this->send('pessoa.ficticia@gmail.com')->assertSessionHasNoErrors();
        Mail::assertNothingSent();

        $this->artisan('lapis:material-share-opt-out', ['--retirar' => true])->expectsQuestion($question, 'pessoaficticia@gmail.com')
            ->expectsOutput('Pedido retirado: este endereço pode voltar a receber convites de partilha.')->assertSuccessful();
        $this->assertSame(0, MaterialShareOptOut::query()->count());

        // Os endereços que o envio aceita (`email:rfc`), também com acentos; não um texto qualquer.
        $this->artisan('lapis:material-share-opt-out')->expectsQuestion($question, 'joão@escola.pt')->assertSuccessful();
        $this->assertSame(MaterialSharing::invitationAddressHash('joão@escola.pt'), MaterialShareOptOut::query()->sole()->address_hash);
        $this->artisan('lapis:material-share-opt-out')->expectsQuestion($question, 'não é um email')->assertFailed();
    }

    #[Test]
    public function the_invitation_address_index_is_cleared_once_it_no_longer_serves(): void
    {
        [$share] = $this->invitedShare();
        $this->assertNotNull($share->invitation_address_hash);

        $this->travel(29)->days();
        $this->sweep();
        $this->assertNotNull(CrossAccountShare::query()->whereKey($share->getKey())->value('invitation_address_hash'));

        $this->travel(2)->days();
        $this->sweep();
        $this->assertNull(CrossAccountShare::query()->whereKey($share->getKey())->value('invitation_address_hash'));
    }

    #[Test]
    public function the_canonical_address_ignores_the_plus_suffix_and_the_gmail_dots(): void
    {
        $this->assertSame(MaterialSharing::invitationAddressHash('ana@escola.pt'), MaterialSharing::invitationAddressHash('Ana+turma7@Escola.PT'));
        $this->assertSame(MaterialSharing::invitationAddressHash('anasilva@gmail.com'), MaterialSharing::invitationAddressHash('ana.silva+x@googlemail.com'));
        // Fora do Gmail os pontos contam.
        $this->assertNotSame(MaterialSharing::invitationAddressHash('anasilva@escola.pt'), MaterialSharing::invitationAddressHash('ana.silva@escola.pt'));
        $this->assertNotSame(MaterialSharing::emailHash('ana@escola.pt'), MaterialSharing::invitationAddressHash('ana@escola.pt'));
        // Um `+` no início da parte local não é um sufixo.
        $this->assertNotSame(MaterialSharing::invitationAddressHash('ana@escola.pt'), MaterialSharing::invitationAddressHash('+ana@escola.pt'));
        $this->assertSame(MaterialSharing::invitationAddressHash('+ana@escola.pt'), MaterialSharing::invitationAddressHash('+ana+x@escola.pt'));
        $this->assertSame(64, strlen(MaterialSharing::invitationAddressHash('@escola.pt')));
        $this->assertSame(64, strlen(MaterialSharing::invitationAddressHash('+@escola.pt')));
    }

    // ------------------------------------------------------------------ limites e suspensão

    #[Test]
    public function the_limits_and_the_suspension_never_change_the_answer(): void
    {
        config(['lapis.material_sharing.invitations' => ['per_day' => 2, 'pending' => 20, 'per_address' => 3, 'refusals' => 5, 'window_days' => 30]]);
        $instruments = [$this->instrument, $this->extraInstrument('Ficha fictícia 1'), $this->extraInstrument('Ficha fictícia 2')];

        $answers = [];
        foreach ($instruments as $index => $instrument) {
            $answers[] = $this->toast($this->send("sem.conta.{$index}@example.test", null, null, $instrument)->assertSessionHasNoErrors());
        }

        $this->assertCount(1, array_unique(array_map('serialize', $answers)));
        Mail::assertSentCount(2);
        $this->assertSame('per_day', AuditEvent::withoutGlobalScope('organization')->where('event', 'cross_account_share.invitation_withheld')->sole()->properties['reason'] ?? null);
    }

    /**
     * Sem oráculo pelos limites: os convites que os endereços da própria pessoa recebem são os mesmos
     * quer o alvo tenha conta, quer não — os limites de quem convida contam todas as partilhas.
     */
    #[Test]
    public function the_invitations_to_ones_own_addresses_are_the_same_whether_the_target_has_an_account(): void
    {
        config(['lapis.material_sharing.invitations' => ['per_day' => 2, 'pending' => 2, 'per_address' => 3, 'refusals' => 5, 'window_days' => 30]]);
        User::factory()->create(['email' => 'alvo.com.conta@example.test']);

        $outcomes = [];
        foreach (['alvo.com.conta@example.test', 'alvo.sem.conta@example.test'] as $index => $target) {
            $sender = User::factory()->create(['name' => 'Remetente '.($index === 0 ? 'Um' : 'Dois'), 'email' => "remetente{$index}@example.test"]);
            $this->subscribeOrganizationTo($sender->personalOrganization(), 'pro');
            $first = $this->instrumentOf($sender->personalOrganization(), $sender, "Ficha {$index}-0");
            $instruments = [$first, $this->extraInstrument("Ficha {$index}-1", $first), $this->extraInstrument("Ficha {$index}-2", $first)];

            $this->send($target, null, $sender, $instruments[0])->assertSessionHasNoErrors();
            $this->send("propria.{$index}.a@example.test", null, $sender, $instruments[1])->assertSessionHasNoErrors();
            $this->send("propria.{$index}.b@example.test", null, $sender, $instruments[2])->assertSessionHasNoErrors();

            $outcomes[] = [
                Mail::sent(MaterialShareInvitationMail::class, fn (MaterialShareInvitationMail $mail): bool => $mail->hasTo("propria.{$index}.a@example.test"))->count(),
                Mail::sent(MaterialShareInvitationMail::class, fn (MaterialShareInvitationMail $mail): bool => $mail->hasTo("propria.{$index}.b@example.test"))->count(),
            ];
        }

        $this->assertSame($outcomes[0], $outcomes[1], 'Os convites aos próprios endereços não podem depender de o alvo ter conta.');
        $this->assertSame([1, 0], $outcomes[0]);
    }

    #[Test]
    public function an_address_receives_at_most_the_configured_invitations_from_all_accounts_and_its_variants(): void
    {
        config(['lapis.material_sharing.invitations.per_address' => 1]);
        $this->send('ana.convidada@gmail.com')->assertSessionHasNoErrors();

        $colleague = User::factory()->create(['name' => 'Colega Fictício', 'email' => 'colega@example.test']);
        $this->subscribeOrganizationTo($colleague->personalOrganization(), 'pro');
        $instrument = $this->instrumentOf($colleague->personalOrganization(), $colleague, 'Ficha do colega');
        $this->send('anaconvidada+outra@gmail.com', null, $colleague, $instrument)->assertSessionHasNoErrors();

        Mail::assertSentCount(1);
        $this->assertSame('per_address', AuditEvent::withoutGlobalScope('organization')->where('event', 'cross_account_share.invitation_withheld')->sole()->properties['reason'] ?? null);
    }

    #[Test]
    public function a_withheld_invitation_does_not_stop_the_next_one_to_the_same_address(): void
    {
        config(['lapis.material_sharing.invitations.per_day' => 1]);
        // Uma partilha a uma conta gasta a vaga do dia: o convite seguinte é retido.
        $existing = User::factory()->create(['email' => 'com.conta@example.test']);
        $this->send($existing->email)->assertSessionHasNoErrors();
        $this->send(self::INVITED, null, null, $this->extraInstrument('Primeira'))->assertSessionHasNoErrors();
        $this->assertSame(0, Mail::sent(MaterialShareInvitationMail::class)->count());

        // No dia seguinte, outra partilha ao mesmo endereço: o convite sai (o anterior nunca saiu).
        $this->travel(1)->days();
        $this->send(self::INVITED, null, null, $this->extraInstrument('Segunda'))->assertSessionHasNoErrors();
        $this->sentInvitation();
    }

    #[Test]
    public function repeated_refusals_suspend_invitations_only_after_the_validity_and_not_sharing_with_existing_accounts(): void
    {
        config(['lapis.material_sharing.invitations.refusals' => 2]);

        foreach (['primeira@example.test', 'segunda@example.test'] as $email) {
            [, $token] = $this->invitedShareOf($email);
            $this->openInvitation($token);
            $this->declineOpened();
        }
        Mail::fake();

        // Antes do fim da validade, uma recusa não se distingue de uma partilha à espera: não suspende.
        $this->send('antes@example.test', null, null, $this->extraInstrument('Ainda na validade'))->assertSessionHasNoErrors();
        $this->sentInvitation('antes@example.test');
        Mail::fake();

        // Passada a validade, as duas contam (como quaisquer partilhas que terminaram sem resposta).
        $this->travel(15)->days();
        $instrument = $this->extraInstrument('Ficha depois das recusas');
        $this->send('terceira@example.test', null, null, $instrument)->assertSessionHasNoErrors();
        Mail::assertNotSent(MaterialShareInvitationMail::class);
        $this->assertSame('suspended', AuditEvent::withoutGlobalScope('organization')->where('event', 'cross_account_share.invitation_withheld')->sole()->properties['reason'] ?? null);

        // Com contas existentes continua a partilhar (e o aviso habitual sai).
        $existing = User::factory()->create(['email' => 'com.conta@example.test']);
        $this->send($existing->email, null, null, $instrument)->assertSessionHasNoErrors();
        Mail::assertSent(PersonalCollaborationNoticeMail::class, fn (PersonalCollaborationNoticeMail $notice): bool => $notice->hasTo($existing->email));

        // Passada a janela (as recusas e as partilhas sem resposta, também as a contas, saíram dela),
        // volta a convidar.
        $this->travel(45)->days();
        $this->sweep();
        $this->send('quarta@example.test', null, null, $this->extraInstrument('Mais tarde'))->assertSessionHasNoErrors();
        $this->sentInvitation('quarta@example.test');
    }

    #[Test]
    public function a_declined_invitation_keeps_counting_as_waiting_until_the_end_of_the_validity(): void
    {
        config(['lapis.material_sharing.invitations.pending' => 1]);

        [, $token] = $this->invitedShareOf('primeira@example.test');
        $this->openInvitation($token);
        $this->declineOpened();
        Mail::fake();

        // A recusa não liberta a vaga mais cedo: o convite seguinte é retido como se ainda esperasse resposta.
        $this->send('segunda@example.test', null, null, $this->extraInstrument('Segunda'))->assertSessionHasNoErrors();
        Mail::assertNotSent(MaterialShareInvitationMail::class);
        $this->assertSame('pending', AuditEvent::withoutGlobalScope('organization')->where('event', 'cross_account_share.invitation_withheld')->sole()->properties['reason'] ?? null);
    }

    #[Test]
    public function withdrawing_does_not_erase_refusals_nor_free_the_account(): void
    {
        config(['lapis.material_sharing.invitations.refusals' => 2]);

        // Uma recusada e depois retirada por quem enviou, e uma retirada sem resposta: contam as duas, já.
        [$declined, $token] = $this->invitedShareOf('primeira@example.test');
        $this->openInvitation($token);
        $this->declineOpened();
        [$unanswered] = $this->invitedShareOf('segunda@example.test');
        foreach ([$declined, $unanswered] as $share) {
            $this->actAs($this->author, $this->authorOrg)->post("/colaboracao/materiais/{$share->ulid}/retirar")->assertSessionHasNoErrors();
        }
        $this->assertSame(CollaborationInvitationStatus::Revoked, $declined->refresh()->status);
        Mail::fake();

        $this->send('terceira@example.test', null, null, $this->extraInstrument('Depois de retirar'))->assertSessionHasNoErrors();
        Mail::assertNotSent(MaterialShareInvitationMail::class);
        $this->assertSame('suspended', AuditEvent::withoutGlobalScope('organization')->where('event', 'cross_account_share.invitation_withheld')->sole()->properties['reason'] ?? null);
    }

    #[Test]
    public function the_invitations_ended_by_leaving_an_institution_do_not_count_as_refusals(): void
    {
        config(['lapis.material_sharing.invitations.refusals' => 2]);
        [$first] = $this->invitedShareOf('primeira@example.test');
        $this->invitedShareOf('segunda@example.test');

        app(CrossAccountShares::class)->endPendingFromDepartingMember($this->author, $this->authorOrg->id);
        $this->assertTrue($first->refresh()->ended_on_departure);
        Mail::fake();

        $this->send('terceira@example.test', null, null, $this->extraInstrument('Depois da saída'))->assertSessionHasNoErrors();
        $this->sentInvitation('terceira@example.test');
    }

    #[Test]
    public function an_account_suspended_by_refusals_stays_suspended_after_leaving_the_institution(): void
    {
        config(['lapis.material_sharing.invitations.refusals' => 2]);
        [$first] = $this->invitedShareOf('primeira@example.test');
        [$second] = $this->invitedShareOf('segunda@example.test');

        // Terminaram sem resposta (validade passada, ainda sem a rotina): já contam como recusas.
        $this->travel(15)->days();
        app(CrossAccountShares::class)->endPendingFromDepartingMember($this->author, $this->authorOrg->id);
        $this->assertFalse($first->refresh()->ended_on_departure);
        $this->assertFalse($second->refresh()->ended_on_departure);
        $this->assertSame(CollaborationInvitationStatus::Revoked, $first->status);
        Mail::fake();

        $this->send('terceira@example.test', null, null, $this->extraInstrument('Depois da saída'))->assertSessionHasNoErrors();
        Mail::assertNotSent(MaterialShareInvitationMail::class);
        $this->assertSame('suspended', AuditEvent::withoutGlobalScope('organization')->where('event', 'cross_account_share.invitation_withheld')->sole()->properties['reason'] ?? null);
    }

    #[Test]
    public function without_the_invitation_in_the_session_the_page_asks_to_open_the_link_again(): void
    {
        [$share, $token] = $this->invitedShare();
        $this->openInvitation($token);
        $ulid = $this->openedShare;

        // A sessão expira: o mesmo endereço, e a recusa, pedem para abrir de novo a ligação do email.
        $this->asGuest();
        $this->assertSame(['state' => 'reopen'], array_intersect_key($this->props($this->get('/partilhas/convite?partilha='.$ulid)), ['state' => true, 'optedOut' => true]));
        $this->post('/partilhas/convite/recusar', ['share' => $ulid])->assertRedirect('/partilhas/convite?partilha='.$ulid);
        $afterDecline = $this->props($this->get('/partilhas/convite?partilha='.$ulid));
        $this->assertSame('reopen', $afterDecline['state']);
        $this->assertTrue($afterDecline['nothingDeclined']);
        $this->assertSame(CollaborationInvitationStatus::Pending, $share->refresh()->status);
    }

    #[Test]
    public function a_failed_delivery_logs_only_ids_and_the_exception_class(): void
    {
        Mail::shouldReceive('to')->andThrow(new RuntimeException('Falha ao entregar a '.self::INVITED));
        Log::spy();

        $this->send(self::INVITED)->assertSessionHasNoErrors();

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            return str_contains($message, 'falha no envio')
                && $context === ['share_id' => $this->lastShare()->getKey(), 'exception' => RuntimeException::class];
        })->once();
        Log::shouldNotHaveReceived('error');

        // O convite que não saiu não conta nem trava o seguinte.
        $share = $this->lastShare()->refresh();
        $this->assertNull($share->invited_at);
        $this->assertNull($share->token_hash);
        $this->assertNull($share->invitation_address_hash);
    }

    #[Test]
    public function an_opt_out_asked_after_the_share_was_withdrawn_says_it_was_not_recorded(): void
    {
        [$share, $token] = $this->invitedShare();
        $this->openInvitation($token)->assertOk();
        $share->forceFill(['status' => CollaborationInvitationStatus::Revoked, 'revoked_at' => now(), 'token_hash' => null])->save();

        $this->post('/partilhas/convite/recusar', ['share' => $this->openedShare, 'opt_out' => true]);
        $props = $this->props($this->get($this->openedUrl));

        $this->assertSame('invalid', $props['state']);
        $this->assertTrue($props['notRecorded']);
        $this->assertNotEmpty($props['privacyEmail']);
        $this->assertSame(0, MaterialShareOptOut::query()->count());
    }

    #[Test]
    public function with_the_sender_closing_the_account_the_invited_person_can_still_oppose(): void
    {
        [, $token] = $this->invitedShare();
        $this->author->forceFill(['closure_requested_at' => now()])->save();

        $this->openInvitation($token)->assertOk();
        $props = $this->props($this->get($this->openedUrl));
        $this->assertSame('invalid', $props['state']);
        $this->assertTrue($props['canOptOut']);
        $this->assertArrayNotHasKey('senderName', $props);

        $this->post('/partilhas/convite/recusar', ['share' => $this->openedShare, 'opt_out' => true]);
        $this->assertSame(1, MaterialShareOptOut::query()->count());
    }

    #[Test]
    public function an_error_looking_up_the_address_logs_only_ids_and_the_exception_class(): void
    {
        $this->send(self::INVITED)->assertSessionHasNoErrors();
        Mail::fake();
        $share = $this->lastShare();
        $share->forceFill(['token_hash' => null, 'invited_at' => null])->save();
        Log::spy();
        // A procura da conta falha (por exemplo, a base de dados): o registo não leva o endereço.
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'LOWER(email)')) {
                throw new RuntimeException('Falha com '.self::INVITED);
            }
        });

        app(MaterialShareInvitations::class)->deliver($share->id, $this->author->id, self::INVITED);

        Mail::assertNothingSent();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'erro ao preparar')
            && $context === ['share_id' => $share->id, 'exception' => RuntimeException::class])->once();
    }

    #[Test]
    public function an_error_looking_up_the_address_after_the_answer_logs_only_ids_and_the_class(): void
    {
        Log::spy();
        // A procura da conta, já depois da resposta (no `defer` do envio), falha: a resposta a quem enviou
        // é a de sempre, nada sai, e o registo não leva o endereço.
        // Só depois de a partilha estar gravada: o próprio envio também procura endereços
        // (a conta de demonstração interna) antes disso.
        $stored = false;
        DB::listen(function ($query) use (&$stored): void {
            // Sem as aspas do motor: `"` em SQLite, `` ` `` em MySQL.
            $stored = $stored || (str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'cross_account_shares'));

            if ($stored && str_contains($query->sql, 'LOWER(email)')) {
                throw new RuntimeException('Falha com '.self::INVITED);
            }
        });

        $response = $this->send(self::INVITED)->assertSessionHasNoErrors();

        $this->assertSame(InstrumentAccountShareController::sentMessage(), $this->toast($response)['message']);
        Mail::assertNothingSent();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => str_contains($message, 'erro ao procurar a conta')
            && $context === ['share_id' => $this->lastShare()->getKey(), 'exception' => RuntimeException::class])->once();
    }

    #[Test]
    public function with_two_invitations_open_each_page_declines_only_its_own(): void
    {
        [$first, $firstToken] = $this->invitedShareOf('primeira@example.test');
        [$second, $secondToken] = $this->invitedShareOf('segunda@example.test');

        // O mesmo navegador abre as duas ligações; a primeira página continua aberta noutro separador.
        $this->openInvitation($firstToken);
        $firstUlid = $this->openedShare;
        $this->openInvitation($secondToken);

        $this->declineOpened(false, $firstUlid)->assertRedirect('/partilhas/convite?partilha='.$firstUlid);
        $this->assertSame(CollaborationInvitationStatus::Declined, $first->refresh()->status);
        $this->assertSame(CollaborationInvitationStatus::Pending, $second->refresh()->status);

        // Um ulid que a sessão não abriu não faz nada.
        $this->declineOpened(false, $this->lastShare()->ulid === $second->ulid ? str_repeat('0', 26) : $second->ulid);
        $this->assertSame(CollaborationInvitationStatus::Pending, $second->refresh()->status);
    }

    /** @return array{CrossAccountShare, string} */
    private function invitedShareOf(string $email): array
    {
        $instrument = $this->extraInstrument('Ficha para '.$email);
        $this->send($email, null, null, $instrument)->assertSessionHasNoErrors();
        $this->asGuest();

        return [$this->lastShare(), $this->sentInvitation($email)->token];
    }

    private function extraInstrument(string $title, ?Instrument $base = null): Instrument
    {
        $base ??= $this->instrument;

        return $this->inTenant($base->organization()->firstOrFail(), fn () => app(InstrumentBuilder::class)->create($base->schoolClass, [
            'academic_period_id' => $base->academic_period_id,
            'instrument_type_id' => $base->instrument_type_id,
            'title' => $title, 'applied_on' => '2026-10-16', 'status' => 'prepared',
            'counts_toward_classification' => true, 'purpose' => 'summative', 'total_points' => 10,
        ], [['code' => 'Q1', 'label' => 'Uma questão', 'points_possible' => 10, 'domains' => []]]));
    }

    // ------------------------------------------------------------------ fim de vida

    #[Test]
    public function the_closure_of_the_sender_ends_the_invitation(): void
    {
        [$share, $token] = $this->invitedShare();

        // Durante o período de recuperação, o convite deixa de servir (e volta se o encerramento for cancelado).
        $this->author->forceFill(['closure_requested_at' => now()])->save();
        // Não se aceita nem se cria conta por ele; a oposição continua à mão.
        $this->assertSame(['state' => 'invalid', 'canOptOut' => true], $this->stateOf($token));

        // Terminado o período, sai tudo, também o token e o índice do endereço do convite.
        app(CrossAccountShares::class)->eraseFor($this->author);
        $share->refresh();
        $this->assertNull($share->token_hash);
        $this->assertNull($share->email);
        $this->assertNull($share->email_hash);
        $this->assertNull($share->invitation_address_hash);
    }

    #[Test]
    public function leaving_an_institution_ends_the_pending_invitations_of_its_materials(): void
    {
        [$share] = $this->invitedShare();

        app(CrossAccountShares::class)->endPendingFromDepartingMember($this->author, $this->authorOrg->id);

        $share->refresh();
        $this->assertSame(CollaborationInvitationStatus::Revoked, $share->status);
        $this->assertNull($share->token_hash);
    }

    // ------------------------------------------------------------------ migrações

    #[Test]
    public function the_migrations_are_reversible_without_data_and_refuse_with_it(): void
    {
        $optOuts = require base_path('database/migrations/2027_04_06_000100_create_material_share_opt_outs_table.php');
        $invitedAt = require base_path('database/migrations/2027_04_06_000200_add_invited_at_to_cross_account_shares.php');

        $invitedAt->down();
        $optOuts->down();
        $this->assertFalse(Schema::hasTable('material_share_opt_outs'));
        $this->assertFalse(Schema::hasColumn('cross_account_shares', 'invited_at'));
        $this->assertFalse(Schema::hasColumn('cross_account_shares', 'invitation_address_hash'));

        $optOuts->up();
        $invitedAt->up();
        $this->assertTrue(Schema::hasColumn('cross_account_shares', 'invited_at'));

        [, $token] = $this->invitedShare();
        $this->openInvitation($token);
        $this->declineOpened(true);

        try {
            $invitedAt->down();
            $this->fail('A reversão devia recusar-se com convites registados.');
        } catch (RuntimeException) {
            $this->assertTrue(Schema::hasColumn('cross_account_shares', 'invited_at'));
        }

        try {
            $optOuts->down();
            $this->fail('A reversão devia recusar-se com pedidos para não receber convites.');
        } catch (RuntimeException) {
            $this->assertTrue(Schema::hasTable('material_share_opt_outs'));
        }
    }
}
