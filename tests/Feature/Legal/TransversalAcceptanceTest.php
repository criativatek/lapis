<?php

namespace Tests\Feature\Legal;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Actions\Accounts\RequestPersonalAccountClosure;
use App\Actions\Organizations\CreateOrRenewOrganizationInvitation;
use App\Http\Middleware\HandleInertiaRequests;
use App\Mail\OrganizationInvitationMail;
use App\Models\AuditEvent;
use App\Models\LegalAcceptance;
use App\Models\LegalAcceptanceText;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Support\Legal\LegalDocuments;
use App\Support\Legal\TransversalAcceptance;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Inertia\Inertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O MODELO TRANSVERSAL DE ACEITAÇÃO: uma caixa no registo, uma reconfirmação para quem já tinha conta, a prova do
 * que se aceitou, e a validação no servidor. Dados fictícios.
 */
class TransversalAcceptanceTest extends TestCase
{
    use RefreshDatabase;

    private const DATE = '2027-01-08';

    protected function setUp(): void
    {
        parent::setUp();
        // Sem depender de um build do frontend (manifest) nem de `public/hot`.
        $this->withoutVite();
        config(['lapis.legal.terms_responsibility_effective_from' => self::DATE]);
        $this->travelTo(CarbonImmutable::parse('2027-01-08 21:30:00', (string) config('app.timezone')));
    }

    /** @param  array<string, mixed>  $overrides */
    private function register(array $overrides = []): TestResponse
    {
        return $this->post(route('register.store'), [
            'name' => 'Professora Ensaio',
            'email' => 'professora.ensaio@escola.test',
            'password' => 'password',
            'password_confirmation' => 'password',
            'accept_conditions' => '1',
            'conditions_text_hash' => TransversalAcceptance::hash(),
            ...$overrides,
        ]);
    }

    private function accept(): TestResponse
    {
        return $this->post(route('legal-acceptance.store'), ['accept_conditions' => '1', 'conditions_text_hash' => TransversalAcceptance::hash()]);
    }

    #[Test]
    public function the_register_page_offers_one_unticked_box_with_the_four_links(): void
    {
        $this->get(route('register'))->assertOk()->assertInertia(fn ($page) => $page
            ->component('auth/Register')
            ->where('acceptance.label', TransversalAcceptance::LABEL)
            ->where('acceptance.text_hash', TransversalAcceptance::hash())
            ->where('acceptance.versions.declaration_version', self::DATE));

        $segments = TransversalAcceptance::labelSegments();
        $this->assertSame(TransversalAcceptance::LABEL, implode('', array_column($segments, 'text')));
        $this->assertSame(
            ['/termos', '/tratamento-de-dados', '/termos#declaracao-de-responsabilidade', '/privacidade'],
            array_values(array_filter(array_column($segments, 'href'))),
        );
        $this->assertSame(
            'Li e aceito os Termos de Utilização, o Acordo de Tratamento de Dados, quando aplicável, e a Declaração de Responsabilidade do Utilizador. Tomei conhecimento da Política de Privacidade.',
            TransversalAcceptance::LABEL,
        );
    }

    #[Test]
    public function without_the_date_the_register_page_and_the_flow_are_as_they_were(): void
    {
        config(['lapis.legal.terms_responsibility_effective_from' => null]);

        $this->get(route('register'))->assertOk()->assertInertia(fn ($page) => $page->missing('acceptance'));

        $this->post(route('register.store'), [
            'name' => 'Professora Ensaio',
            'email' => 'antes@escola.test',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, LegalAcceptance::query()->count());
        $this->assertNotNull(User::where('email', 'antes@escola.test')->first()?->terms_version);
    }

    #[Test]
    public function registering_without_the_box_is_refused_with_a_message(): void
    {
        $this->register(['accept_conditions' => null])
            ->assertSessionHasErrors(['accept_conditions' => 'Para continuar, assinale a caixa de aceitação das condições de utilização.']);

        $this->assertGuest();
        $this->assertSame(0, User::query()->where('email', 'professora.ensaio@escola.test')->count());
        $this->assertSame(0, LegalAcceptance::query()->count());
    }

    #[Test]
    public function registering_with_the_box_and_without_opening_any_document_is_allowed_and_proved(): void
    {
        // Nenhum documento foi aberto: o servidor não pede prova de leitura, só a caixa e o texto visto.
        $this->register()->assertSessionHasNoErrors();

        $user = User::where('email', 'professora.ensaio@escola.test')->firstOrFail();
        $acceptance = LegalAcceptance::query()->where('user_id', $user->id)->sole();
        $text = LegalAcceptanceText::query()->where('text_hash', $acceptance->text_hash)->sole();

        $this->assertSame(LegalAcceptance::CONTEXT_REGISTRATION, $acceptance->context);
        $this->assertSame(TransversalAcceptance::versions(), [
            'terms_version' => $acceptance->terms_version,
            'processing_version' => $acceptance->processing_version,
            'privacy_version' => $acceptance->privacy_version,
            'declaration_version' => $acceptance->declaration_version,
        ]);
        $this->assertSame(self::DATE, $acceptance->declaration_version);
        $this->assertSame(hash('sha256', $text->content), $acceptance->text_hash);
        $this->assertSame(TransversalAcceptance::hash(), $acceptance->text_hash);
        $this->assertSame(TransversalAcceptance::LABEL, $text->decoded()['acceptance']);
        $this->assertSame('Declaração de Responsabilidade do Utilizador', collect($text->decoded()['documents']['terms']['sections'])->firstWhere('id', 'declaracao-de-responsabilidade')['heading']);
        $this->assertSame([$user->personalOrganization()?->id, 'personal', 'owner'], [$acceptance->organization_id, $acceptance->organization_type, $acceptance->organization_role]);
        $this->assertTrue(TransversalAcceptance::isCurrent($user));
        // A prova é a aceitação; não se duplica no registo de atividade (que impediria apagar a conta).
        $this->assertSame(0, AuditEvent::query()->withoutGlobalScope('organization')->where('causer_id', $user->id)->count());

        // A coluna antiga continua a dizer a versão dos Termos aceite no registo.
        $this->assertSame(LegalDocuments::termsVersion(), $user->terms_version);
    }

    #[Test]
    public function the_record_carries_no_ip_and_no_user_agent(): void
    {
        foreach (['legal_acceptances', 'legal_acceptance_texts'] as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertDoesNotMatchRegularExpression('/ip|agent|browser/i', $column, "{$table}.{$column}");
            }
        }
    }

    #[Test]
    public function a_document_change_between_opening_and_submitting_is_refused_and_the_new_version_shown(): void
    {
        $seen = TransversalAcceptance::hash();

        // Os Termos mudam com o formulário aberto (uma versão nova, por exemplo).
        config(['lapis.legal.terms_effective_from' => '2027-01-08', 'lapis.legal.privacy_effective_from' => '2027-01-08']);
        $this->travelTo(CarbonImmutable::parse('2027-01-08 21:31:00', (string) config('app.timezone')));
        config(['lapis.legal.controller_address' => 'Morada de ensaio, 1000-001 Lisboa']);
        $this->assertNotSame($seen, TransversalAcceptance::hash());

        $this->register(['conditions_text_hash' => $seen])
            ->assertSessionHasErrors(['conditions_text_hash' => 'Os documentos foram atualizados entretanto. Reveja a versão atual antes de aceitar.']);
        $this->assertSame(0, LegalAcceptance::query()->count());

        // O formulário volta com o texto novo, e é esse que se aceita.
        $this->get(route('register'))->assertInertia(fn ($page) => $page->where('acceptance.text_hash', TransversalAcceptance::hash()));
        $this->register()->assertSessionHasNoErrors();
        $this->assertSame(TransversalAcceptance::hash(), LegalAcceptance::query()->sole()->text_hash);
    }

    #[Test]
    public function versions_supplied_by_the_client_are_ignored(): void
    {
        $this->register([
            'terms_version' => '1999-01-01',
            'declaration_version' => '1999-01-01',
            'processing_version' => '1999-01-01',
            'privacy_version' => '1999-01-01',
            'accepted_at' => '1999-01-01 00:00:00',
        ])->assertSessionHasNoErrors();

        $acceptance = LegalAcceptance::query()->sole();
        $this->assertSame(self::DATE, $acceptance->declaration_version);
        $this->assertNotSame('1999-01-01', $acceptance->terms_version);
        $this->assertTrue($acceptance->accepted_at->isSameDay(now()));
    }

    #[Test]
    public function an_existing_account_is_asked_once_and_then_never_again(): void
    {
        $user = User::factory()->create(['terms_version' => '2026-09-03', 'terms_accepted_at' => now()->subMonths(3)]);

        // Nada se atribui retroativamente: a conta antiga fica com a aceitação pendente.
        $this->assertFalse(TransversalAcceptance::isCurrent($user));
        $this->assertSame(0, LegalAcceptance::query()->count());

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('legal-acceptance.show'));
        $this->get(route('legal-acceptance.show'))->assertOk()->assertInertia(fn ($page) => $page
            ->component('auth/ConditionsUpdate')
            ->where('acceptance.label', TransversalAcceptance::LABEL)
            ->where('supportSession', false));

        // Sem a caixa, não.
        $this->post(route('legal-acceptance.store'), ['conditions_text_hash' => TransversalAcceptance::hash()])
            ->assertSessionHasErrors('accept_conditions');
        $this->assertSame(0, LegalAcceptance::query()->count());

        $this->accept()->assertRedirect('/dashboard');
        $acceptance = LegalAcceptance::query()->sole();
        $this->assertSame(LegalAcceptance::CONTEXT_RECONFIRMATION, $acceptance->context);
        $this->assertSame($user->id, $acceptance->user_id);
        // Aceitar não cala a faixa de outras versões anunciadas.
        $this->assertNull($user->fresh()?->privacy_notice_dismissed_at);
        // A coluna do registo não é reescrita: diz o que se aceitou ao criar a conta.
        $this->assertSame('2026-09-03', $user->fresh()?->terms_version);

        // A versão em vigor aceite: nenhum pedido repetido, nem um segundo registo com outro clique.
        $this->flushHeaders()->get('/dashboard')->assertOk();
        $this->get(route('legal-acceptance.show'))->assertRedirect();
        $this->accept()->assertRedirect();
        $this->assertSame(1, LegalAcceptance::query()->count());
    }

    /**
     * COM A DATA NA PRIMEIRA ADMISSÍVEL (2027-01-01), no calendário de produção: a partilha e a Educação Especial no
     * mesmo dia, a versão geral do superior a 04/01. Na véspera nada é pedido; desde as 00:00 quem já tem conta aceita
     * uma vez, e a versão de 04/01, que muda a data dos Termos sem mudar a declaração, não volta a pedir.
     */
    #[Test]
    public function on_the_first_admissible_date_an_existing_account_is_asked_once_and_not_again_on_the_fourth(): void
    {
        config([
            'lapis.legal.terms_responsibility_effective_from' => '2027-01-01',
            'lapis.legal.material_sharing_effective_from' => '2027-01-01',
            'lapis.legal.special_education_effective_from' => '2027-01-01',
            'lapis.legal.higher_education_effective_from' => '2027-01-04',
            'lapis.legal.higher_education_conditions_published_on' => '2026-12-28',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-31 23:59:59', (string) config('app.timezone')));
        $user = User::factory()->create(['terms_version' => '2026-09-03', 'terms_accepted_at' => now()->subMonths(3)]);

        $this->assertFalse(TransversalAcceptance::required());
        $this->actingAs($user)->get('/dashboard')->assertOk();

        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:00:01', (string) config('app.timezone')));
        $this->assertTrue(TransversalAcceptance::required());
        $this->assertSame('2027-01-01', LegalDocuments::declarationVersion());
        $this->flushHeaders()->get('/dashboard')->assertRedirect(route('legal-acceptance.show'));
        $this->accept()->assertRedirect('/dashboard');
        $this->assertSame('2027-01-01', LegalAcceptance::query()->sole()->declaration_version);
        $this->flushHeaders()->get('/dashboard')->assertOk();

        $this->travelTo(CarbonImmutable::parse('2027-01-04 12:00:00', (string) config('app.timezone')));
        $this->assertNotSame(LegalAcceptance::query()->sole()->terms_version, LegalDocuments::termsVersion());
        $this->assertTrue(TransversalAcceptance::isCurrent($user));
        $this->flushHeaders()->get('/dashboard')->assertOk();
        $this->assertSame(1, LegalAcceptance::query()->count());
    }

    #[Test]
    public function a_later_version_of_the_terms_that_keeps_the_declaration_asks_nothing(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->accept()->assertRedirect();

        // Uma versão posterior dos Termos (por exemplo, condições comerciais) que não muda a declaração.
        config(['lapis.legal.terms_effective_from' => '2027-02-01']);
        $this->travelTo(CarbonImmutable::parse('2027-02-02 10:00:00', (string) config('app.timezone')));

        $this->assertNotSame(LegalAcceptance::query()->sole()->terms_version, LegalDocuments::termsVersion());
        $this->assertTrue(TransversalAcceptance::isCurrent($user));
        $this->flushHeaders()->get('/dashboard')->assertOk();
    }

    /** Uma alteração futura dos Termos que exija aceitação pede-a outra vez, uma vez, na mesma caixa. */
    #[Test]
    public function a_future_change_that_requires_acceptance_asks_once_more(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->accept()->assertRedirect();

        // A exigência com data futura não pede nada antes de a versão existir.
        config(['lapis.legal.terms_acceptance_required_from' => '2027-02-01']);
        $this->assertTrue(TransversalAcceptance::isCurrent($user));

        config(['lapis.legal.terms_effective_from' => '2027-02-01']);
        $this->travelTo(CarbonImmutable::parse('2027-02-02 10:00:00', (string) config('app.timezone')));

        $this->assertFalse(TransversalAcceptance::isCurrent($user));
        $this->get('/dashboard')->assertRedirect(route('legal-acceptance.show'));
        $this->accept()->assertRedirect('/dashboard');
        $this->assertSame(['2027-02-01'], LegalAcceptance::query()->where('terms_version', '2027-02-01')->pluck('terms_version')->all());
        $this->assertSame(2, LegalAcceptance::query()->count());
        $this->get('/dashboard')->assertOk();
    }

    #[Test]
    public function continuing_read_only_with_an_invitation_waiting_does_not_loop(): void
    {
        $this->actingAs(User::factory()->create());
        $this->withSession(['url.intended' => url('/invitations/token-ficticio')]);

        $this->post(route('legal-acceptance.defer'))->assertRedirect(route('dashboard'));
    }

    #[Test]
    public function a_partial_reload_or_a_prefetch_of_an_open_page_is_not_redirected(): void
    {
        $this->actingAs(User::factory()->create());
        // Com a versão dos recursos, como o navegador a envia: sem ela, um build presente dá 409.
        $version = (string) app(HandleInertiaRequests::class)->version(request());

        $this->get('/dashboard', ['X-Inertia' => 'true', 'X-Inertia-Version' => $version, 'X-Inertia-Partial-Data' => 'nav', 'X-Inertia-Partial-Component' => 'Dashboard'])->assertOk();
        $this->flushHeaders()->get('/dashboard', ['Purpose' => 'prefetch', 'X-Inertia' => 'true', 'X-Inertia-Version' => $version])->assertOk();
        // Uma navegação Inertia completa leva ao ecrã.
        $this->flushHeaders()->get('/dashboard', ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])->assertRedirect(route('legal-acceptance.show'));
    }

    #[Test]
    public function an_account_that_does_not_accept_keeps_reading_exporting_and_closing_but_not_writing(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->post(route('legal-acceptance.defer'))->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk()->assertInertia(fn ($page) => $page->where('legalAcceptancePending', true));
        $this->get('/settings/profile')->assertOk();
        $this->get('/data-exports')->assertOk();
        $this->get(route('settings.legal-acceptances.index'))->assertOk();

        // Criar ou alterar informação: suspenso, sem perder a página (Inertia volta atrás com o aviso).
        $this->withHeader('X-Inertia', 'true')
            ->post('/classes', ['name' => 'Turma de ensaio'])
            ->assertRedirect()
            ->assertSessionHasErrors(['conditions' => 'Para criar ou alterar informação, aceite primeiro as condições de utilização atualizadas.']);
        $this->assertSame(0, SchoolClass::query()->withoutGlobalScopes()->count());

        // O que nunca fica preso: retificar o perfil, exportar, pedir o encerramento, terminar sessão.
        $this->patch('/settings/profile', ['name' => 'Nome corrigido', 'email' => $user->email])->assertSessionHasNoErrors();
        $this->assertSame('Nome corrigido', $user->fresh()?->name);
        $this->post(route('account.closure.request'))->assertSessionHasNoErrors();
        $this->assertNotNull($user->fresh()?->closure_requested_at);

        // Nada foi apagado nem retirado.
        $this->assertNotNull($user->fresh()?->personalOrganization());
    }

    /**
     * Um separador já aberto quando a data chega: a gravação recusada volta à página com 303 (também num PUT, que com
     * 302 o navegador repetiria), e o regresso não é encaminhado para o ecrã — o que se escreveu fica. Apagar passa.
     */
    #[Test]
    public function a_refused_write_from_an_open_page_keeps_the_page_and_its_method_safe(): void
    {
        Route::middleware(['web', 'auth'])->match(['put', 'patch', 'delete', 'post'], '/_ensaio/gravar', fn () => 'gravado');
        $user = User::factory()->create();
        $this->actingAs($user);

        foreach (['put', 'patch', 'post'] as $method) {
            $this->withHeaders(['X-Inertia' => 'true', 'referer' => url('/settings/profile')])
                ->{$method}('/_ensaio/gravar', ['name' => 'Turma de ensaio'])
                ->assertStatus(303)
                ->assertRedirect('/settings/profile');
        }

        // Apagar nunca fica preso.
        $this->flushHeaders()->delete('/_ensaio/gravar')->assertOk()->assertSee('gravado');

        // O regresso à página (e o resto da sessão) não é encaminhado para o ecrã.
        $this->flushHeaders()->get('/dashboard')->assertOk();
    }

    /** Nenhuma gravação falha sem resposta: a segunda e a terceira recusa também avisam, com o mesmo identificador. */
    #[Test]
    public function every_refused_write_is_announced_and_the_notices_replace_each_other(): void
    {
        Route::middleware(['web', 'auth'])->post('/_ensaio/sumario', fn () => 'gravado');
        $this->actingAs(User::factory()->create());

        foreach ([1, 2, 3] as $attempt) {
            session()->forget('inertia.flash_data');
            $this->withHeaders(['X-Inertia' => 'true', 'referer' => url('/dashboard')])
                ->post('/_ensaio/sumario', ['content' => 'Sumário fictício'])
                ->assertStatus(303);

            $toast = session('inertia.flash_data')['toast'] ?? null;
            $this->assertNotNull($toast, "A recusa n.º {$attempt} não avisou.");
            $this->assertSame('legal-acceptance-refusal', $toast['id']);
            $this->assertSame('Para criar ou alterar informação, aceite primeiro as condições de utilização atualizadas.', $toast['message']);
            $this->assertSame(route('legal-acceptance.show'), $toast['action']['href']);
        }
    }

    /** Uma recusa por JSON também passa a sessão a «só consulta», e diz onde se aceita. */
    #[Test]
    public function a_json_refusal_marks_the_session_read_only_and_points_to_the_screen(): void
    {
        Route::middleware(['web', 'auth'])->post('/_ensaio/etiqueta', fn () => 'gravado');
        $this->actingAs(User::factory()->create());

        $this->postJson('/_ensaio/etiqueta', ['label' => 'Etiqueta fictícia'])
            ->assertForbidden()
            ->assertJsonPath('reason', 'legal_acceptance')
            ->assertJsonPath('action.href', route('legal-acceptance.show'));

        $this->flushHeaders()->get('/dashboard')->assertOk();
    }

    /** Uma página aberta que grava com `only: […]` recebe a indicação da aceitação pendente (prop sempre enviada). */
    #[Test]
    public function a_partial_reload_carries_the_pending_acceptance(): void
    {
        $this->actingAs(User::factory()->create());
        $this->post(route('legal-acceptance.defer'));
        $version = Inertia::getVersion();

        $this->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $version,
            'X-Inertia-Partial-Component' => 'Dashboard',
            'X-Inertia-Partial-Data' => 'nav',
        ])->get('/dashboard')->assertOk()->assertJsonPath('props.legalAcceptancePending', true);

        // Aceite, o recarregamento parcial seguinte diz que já não há nada por aceitar: a faixa sai.
        $this->flushHeaders()->accept()->assertRedirect();
        $this->withHeaders([
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $version,
            'X-Inertia-Partial-Component' => 'Dashboard',
            'X-Inertia-Partial-Data' => 'nav',
        ])->get('/dashboard')->assertOk()->assertJsonPath('props.legalAcceptancePending', false);
    }

    #[Test]
    public function restoring_an_archived_class_is_not_an_exit_and_waits_for_the_acceptance(): void
    {
        Route::middleware(['web', 'auth'])->delete('/_ensaio/arquivo', fn () => 'reposto')->name('classes.restore');
        Route::middleware(['web', 'auth'])->delete('/_ensaio/apagar', fn () => 'apagado')->name('records.destroy');
        $this->actingAs(User::factory()->create());

        $this->delete('/_ensaio/arquivo')->assertRedirect(route('legal-acceptance.show'));
        $this->delete('/_ensaio/apagar')->assertOk();
    }

    #[Test]
    public function declining_passes_without_the_acceptance_but_accepting_a_share_or_an_invitation_does_not(): void
    {
        Route::middleware(['web', 'auth'])->post('/_ensaio/partilha/resposta', fn () => 'chegou')->name('material-sharing.respond');
        Route::middleware(['web', 'auth'])->post('/_ensaio/convite/resposta', fn () => 'chegou')->name('personal-collaboration.invitations.respond');
        $this->actingAs(User::factory()->create());

        $this->post('/_ensaio/partilha/resposta', ['decision' => 'decline'])->assertOk();
        $this->post('/_ensaio/partilha/resposta', ['decision' => 'accept'])->assertRedirect(route('legal-acceptance.show'));
        $this->post('/_ensaio/convite/resposta', ['response' => 'block'])->assertOk();
        $this->post('/_ensaio/convite/resposta', ['response' => 'accept'])->assertRedirect(route('legal-acceptance.show'));
    }

    #[Test]
    public function an_image_or_a_file_requested_by_an_open_page_is_not_redirected(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/dashboard', ['Sec-Fetch-Dest' => 'image'])->assertOk();
        $this->get('/dashboard', ['Sec-Fetch-Dest' => 'document'])->assertRedirect(route('legal-acceptance.show'));
    }

    #[Test]
    public function an_institutional_invitation_waits_for_the_acceptance(): void
    {
        Mail::fake();
        $owner = User::factory()->withoutOrganization()->create();
        $school = Organization::factory()->institutional()->create(['owner_id' => $owner->id]);
        $school->members()->attach($owner, ['joined_at' => now()]);
        $teacher = User::factory()->create(['email' => 'convidada@escola.test']);
        app(CurrentOrganization::class)->runFor($school, fn () => app(CreateOrRenewOrganizationInvitation::class)->invite($school, $owner, $teacher->email));
        $token = null;
        Mail::assertSent(OrganizationInvitationMail::class, function ($mail) use (&$token) {
            $token = $mail->token;

            return true;
        });

        $this->actingAs($teacher)->get(route('invitations.show', $token))->assertRedirect(route('legal-acceptance.show'));
        $this->assertFalse($school->members()->whereKey($teacher->id)->exists());

        // Aceite, volta ao convite, que então se aceita.
        $this->accept()->assertRedirect(route('invitations.show', $token));
        $this->get(route('invitations.show', $token))->assertRedirect(route('dashboard'));
        $this->assertTrue($school->members()->whereKey($teacher->id)->exists());
    }

    #[Test]
    public function public_pages_and_json_reads_are_never_redirected(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->get('/termos')->assertOk();
        $this->get('/privacidade')->assertOk();
        $this->get('/tratamento-de-dados')->assertOk();
        $this->getJson('/dashboard')->assertStatus(200);
    }

    #[Test]
    public function an_account_in_closure_is_not_interrupted(): void
    {
        $user = User::factory()->create(['closure_requested_at' => now()->subDay(), 'scheduled_deletion_at' => now()->addDays(59)]);

        $this->actingAs($user)->get('/settings/profile')->assertOk();
    }

    #[Test]
    public function a_support_session_is_never_redirected_and_never_accepts_for_the_holder(): void
    {
        $technician = User::factory()->create();
        $technician->forceFill(['is_platform_admin' => true, 'is_support_technician' => true])->save();
        $teacher = User::factory()->create();

        $this->actingAs($teacher)->withSession(['impersonator_id' => $technician->id, 'support_access_id' => 'acesso-de-ensaio']);

        $this->flushHeaders()->get('/dashboard')->assertOk();
        $this->get(route('legal-acceptance.show'))->assertOk()->assertInertia(fn ($page) => $page->where('supportSession', true));
        $this->accept()->assertForbidden();
        $this->post(route('legal-acceptance.defer'))->assertForbidden();
        $this->get(route('settings.legal-acceptances.index'))->assertForbidden();
        $this->post('/classes', ['name' => 'Turma de ensaio'])->assertForbidden();

        $this->assertSame(0, LegalAcceptance::query()->count());
        $this->assertFalse(TransversalAcceptance::isCurrent($teacher));
    }

    #[Test]
    public function in_an_institution_the_context_is_recorded_and_no_powers_are_claimed(): void
    {
        $teacher = User::factory()->create();
        $school = Organization::factory()->institutional()->withMember($teacher)->create();

        $this->actingAs($teacher)->withSession(['organization_id' => $school->id]);
        $this->accept()->assertRedirect();

        $acceptance = LegalAcceptance::query()->sole();
        $this->assertSame([$school->id, 'institutional', 'member'], [$acceptance->organization_id, $acceptance->organization_type, $acceptance->organization_role]);

        // A caixa é a mesma para todos, sem declaração de poderes: o «quando aplicável» resolve-se nos Termos.
        $this->assertSame(TransversalAcceptance::LABEL, LegalAcceptanceText::query()->sole()->decoded()['acceptance']);
        $this->assertStringNotContainsString('poderes', TransversalAcceptance::LABEL);
        $this->assertNotContains('represents', array_keys($acceptance->getAttributes()));
        $declaration = implode(' ', collect(LegalDocuments::terms()['sections'])->firstWhere('id', 'declaracao-de-responsabilidade')['body']);
        $this->assertStringContainsString('a sua aceitação do Acordo não vincula essa entidade', $declaration);
    }

    #[Test]
    public function the_history_shows_the_versions_actually_accepted_and_their_exact_text(): void
    {
        $user = User::factory()->create(['terms_version' => '2026-09-03', 'terms_accepted_at' => now()->subMonths(3)]);
        $this->actingAs($user)->accept();
        $acceptance = LegalAcceptance::query()->sole();

        $this->get(route('settings.legal-acceptances.index'))->assertOk()->assertInertia(fn ($page) => $page
            ->component('settings/LegalAcceptances')
            ->where('current', true)
            ->where('registration.terms_version', '2026-09-03')
            ->has('acceptances', 1)
            ->where('acceptances.0.declaration_version', self::DATE)
            ->where('acceptances.0.terms_version', $acceptance->terms_version)
            ->where('acceptances.0.text_hash', $acceptance->text_hash));

        $this->get(route('settings.legal-acceptances.show', [$acceptance, 'terms']))->assertOk()->assertInertia(fn ($page) => $page
            ->component('legal/Document')
            ->where('document.accepted_copy', true)
            ->where('document.title', 'Termos de Utilização'));

        // O texto mostrado é o guardado, mesmo depois de os documentos mudarem.
        config(['lapis.legal.controller_address' => 'Outra morada de ensaio']);
        $this->get(route('settings.legal-acceptances.show', [$acceptance, 'privacy']))->assertOk()
            ->assertInertia(fn ($page) => $page->where('controller.address', 'Rua do Verde Pinho, n.º 133, 2415-609 Leiria, Portugal'));

        // De outra pessoa é como se não existisse.
        $this->actingAs(User::factory()->create())->get(route('settings.legal-acceptances.show', [$acceptance, 'terms']))->assertNotFound();
    }

    #[Test]
    public function the_profile_card_only_exists_with_the_date(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->accept();
        $this->get('/settings/profile')->assertInertia(fn ($page) => $page->where('legalAcceptances.current', true));

        config(['lapis.legal.terms_responsibility_effective_from' => null]);
        $other = User::factory()->create();
        $this->actingAs($other)->get('/settings/profile')->assertInertia(fn ($page) => $page->missing('legalAcceptances'));
    }

    #[Test]
    public function the_backoffice_shows_the_record_only_with_its_own_permission_and_never_in_a_support_session(): void
    {
        $teacher = User::factory()->create();
        $this->actingAs($teacher)->accept();
        $hash = LegalAcceptance::query()->sole()->text_hash;
        $organization = $teacher->personalOrganization();

        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        $this->actingAs($admin)->accept();

        $this->get(route('admin.accounts.show', $organization))->assertOk()->assertInertia(fn ($page) => $page->missing('legal_acceptances'));
        $this->get(route('admin.legal-acceptances.text', [$hash, 'terms']))->assertForbidden();

        $admin->forceFill(['can_view_legal_acceptances' => true])->save();
        $this->actingAs($admin->fresh())->get(route('admin.accounts.show', $organization))->assertOk()->assertInertia(fn ($page) => $page
            ->has('legal_acceptances.acceptances', 1)
            ->where('legal_acceptances.acceptances.0.text_hash', $hash));
        $this->get(route('admin.legal-acceptances.text', [$hash, 'processing']))->assertOk()
            ->assertInertia(fn ($page) => $page->where('document.title', 'Acordo de Tratamento de Dados'));

        // A autorização não vai no payload de ninguém.
        $this->get('/settings/profile')->assertInertia(fn ($page) => $page->missing('auth.user.can_view_legal_acceptances'));
    }

    /** Uma conta que só aceitou as condições continua a poder ser apagada — pela própria e no backoffice. */
    #[Test]
    public function an_account_with_an_acceptance_can_still_be_deleted_by_its_owner(): void
    {
        $this->register()->assertSessionHasNoErrors();
        $user = User::where('email', 'professora.ensaio@escola.test')->firstOrFail();
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->assertSame(1, LegalAcceptance::query()->where('user_id', $user->id)->count());

        $this->actingAs($user->fresh())->withSession(['auth.password_confirmed_at' => time()])
            ->delete('/settings/profile', ['password' => 'password'])
            ->assertSessionHasNoErrors();

        $this->assertFalse(User::query()->whereKey($user->id)->exists());
        $this->assertSame(0, LegalAcceptance::query()->where('user_id', $user->id)->count());
        // O texto apresentado não é de ninguém e fica para as outras aceitações.
        $this->assertSame(1, LegalAcceptanceText::query()->count());
    }

    #[Test]
    public function an_empty_account_with_an_acceptance_can_be_deleted_in_the_backoffice(): void
    {
        $this->register()->assertSessionHasNoErrors();
        $user = User::where('email', 'professora.ensaio@escola.test')->firstOrFail();
        $organization = $user->personalOrganization();
        auth()->logout();

        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        $this->actingAs($admin)->accept()->assertRedirect();

        $this->actingAs($admin)->from('/admin')->delete(route('admin.accounts.destroy', $organization))->assertSessionHasNoErrors();

        $this->assertFalse(User::query()->whereKey($user->id)->exists());
        $this->assertSame(0, LegalAcceptance::query()->where('user_id', $user->id)->count());
    }

    /** No encerramento, a prova fica — ligada à conta anonimizada, sem dados pessoais. */
    #[Test]
    public function closing_an_account_keeps_the_acceptance_without_personal_data(): void
    {
        $this->register()->assertSessionHasNoErrors();
        $user = User::where('email', 'professora.ensaio@escola.test')->firstOrFail();
        $acceptance = LegalAcceptance::query()->where('user_id', $user->id)->sole();

        app(RequestPersonalAccountClosure::class)->request($user);
        $this->travel(61)->days();
        app(AnonymiseClosedAccount::class)->execute($user->fresh());

        $anonymised = User::query()->whereKey($user->id)->firstOrFail();
        $this->assertNotSame('professora.ensaio@escola.test', $anonymised->email);
        $this->assertNotSame('Professora Ensaio', $anonymised->name);
        $kept = LegalAcceptance::query()->whereKey($acceptance->id)->sole();
        $this->assertSame([$user->id, $acceptance->text_hash, $acceptance->declaration_version], [$kept->user_id, $kept->text_hash, $kept->declaration_version]);
        $this->assertStringNotContainsString('professora.ensaio', json_encode($kept->getAttributes(), JSON_THROW_ON_ERROR));
    }

    #[Test]
    public function the_record_cannot_be_rewritten_or_deleted(): void
    {
        $this->actingAs(User::factory()->create())->accept();
        $acceptance = LegalAcceptance::query()->sole();

        $this->expectException(\LogicException::class);
        $acceptance->forceFill(['declaration_version' => '1999-01-01'])->save();
    }
}
