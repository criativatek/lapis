<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Actions\ExperimentalAreas\DecideExperimentalAccessRequest;
use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\CapabilityGrant;
use App\Models\DataExport;
use App\Models\ExperimentalAccessRequest;
use App\Models\ExperimentalAccessRequestStatus;
use App\Models\ExperimentalAreaConditionAcceptance;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\Entitlements\AccessState;
use App\Support\Entitlements\Entitlements;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaActivation;
use App\Support\ExperimentalAreas\ExperimentalAreaConditions;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\Legal\LegalDocuments;
use App\Support\Trial\TrialEligibility;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Condições específicas e pedido de acesso experimental da Educação Especial e Inclusão (módulo
 * `accompaniment`). Tudo DESLIGADO por omissão: com `off` nada muda. Com `request`, o dono de uma
 * conta pessoal aceita as condições e pede no mesmo passo; a plataforma aprova (concessão até à data
 * comum), recusa ou anula, um a um ou em lote.
 *
 * SÓ DADOS FICTÍCIOS. As datas são fictícias e servem só o teste.
 */
class ExperimentalAccessRequestTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private const UNTIL = '2027-06-30';

    /**
     * O dia fictício dos testes: depois da data legal da Educação Especial (que não pode ser anterior a
     * `PrivacyVersion::SPECIAL_EDUCATION_FIRST_DATE`). Sem essa data alcançada a área está fechada —
     * ver `ExperimentalAreaLegalDateTest`.
     */
    private const TODAY = '2027-01-04';

    private const LEGAL_DATE = '2027-01-01';

    private const REQUEST_URL = '/areas-experimentais/educacao-especial';

    private User $teacher;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday(self::TODAY);
        $this->withoutVite();
        config([
            'lapis.experimental_areas.accompaniment' => ['activation' => 'off', 'until' => null, 'conditions_from' => null],
            'lapis.legal.special_education_effective_from' => self::LEGAL_DATE,
        ]);

        $this->teacher = User::factory()->create(['name' => 'Professora Fictícia do Pedido']);
        $this->organization = $this->teacher->personalOrganization();

        $this->admin = User::factory()->create(['name' => 'Operadora Fictícia']);
        $this->admin->forceFill(['is_platform_admin' => true])->save();
    }

    private function area(): ExperimentalArea
    {
        return ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT);
    }

    private function open(string $activation = ExperimentalArea::REQUEST, ?string $until = self::UNTIL, ?string $conditionsFrom = null): void
    {
        config(['lapis.experimental_areas.accompaniment' => ['activation' => $activation, 'until' => $until, 'conditions_from' => $conditionsFrom]]);
    }

    /** @return TestResponse<Response> */
    private function requestAs(User $user, Organization $organization, bool $accept = true, ?string $version = null, string|false|null $until = false): TestResponse
    {
        return $this->actAs($user, $organization)->post(self::REQUEST_URL.'/pedido', [
            'accept' => $accept ? '1' : '0',
            'version' => $version ?? ExperimentalAreaConditions::version($this->area()),
            // Por omissão, a data que o ecrã mostra agora.
            'until' => $until === false ? ExperimentalAreaConditions::until($this->area(), $organization->timezone) : $until,
        ]);
    }

    private function requests(?Organization $organization = null): int
    {
        return ExperimentalAccessRequest::query()->withoutGlobalScope('organization')
            ->when($organization !== null, fn ($query) => $query->where('organization_id', $organization?->getKey()))
            ->count();
    }

    private function acceptances(): int
    {
        return ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->count();
    }

    private function grants(Organization $organization): int
    {
        return CapabilityGrant::query()->withoutGlobalScope('organization')->where('organization_id', $organization->getKey())->count();
    }

    private function pendingOf(Organization $organization): ExperimentalAccessRequest
    {
        return ExperimentalAccessRequest::query()->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('status', ExperimentalAccessRequestStatus::Pending->value)
            ->sole();
    }

    private function state(?Organization $organization = null): AccessState
    {
        app(Entitlements::class)->flush();

        return app(Entitlements::class)->accessStateFor($organization ?? $this->organization, 'accompaniment');
    }

    private function newTeacher(string $name, ?string $plan = null): User
    {
        $user = User::factory()->create(['name' => $name]);

        if ($plan !== null) {
            $this->subscribeOrganizationTo($user->personalOrganization(), $plan);
        }

        return $user;
    }

    // ================================================================= desligado

    #[Test]
    public function with_the_area_off_nothing_changes(): void
    {
        $this->get('/condicoes-educacao-especial')->assertNotFound();
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertNotFound();
        $this->requestAs($this->teacher, $this->organization)->assertNotFound();

        // O ecrã de área indisponível tem exatamente as props de antes.
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ModuleUnavailable')
                ->where('experimental', true)
                ->missing('experimentalArea'));

        $this->assertSame(0, $this->requests());
        $this->assertSame(0, $this->acceptances());
        $this->assertSame(0, AuditEvent::query()->withoutGlobalScopes()->where('event', 'like', 'experimental_area.%')->count());
    }

    #[Test]
    public function with_self_service_there_are_conditions_and_activation_but_no_new_requests(): void
    {
        $this->open(ExperimentalArea::SELF_SERVICE);

        $this->get('/condicoes-educacao-especial')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('legal/Document')
                ->where('requestAccess', ['area' => 'accompaniment', 'label' => 'Ativar o acesso experimental', 'activation' => 'self_service'])
                ->where('document.version', ExperimentalAreaConditions::version($this->area())));

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.activation', ExperimentalArea::SELF_SERVICE)
                ->where('area.requestWindow', 'open')
                ->where('area.canRequest', true)
                ->where('area.endsSoon', false)
                ->whereNot('conditions', null));
        // Um envio para o pedido (um ecrã antigo) volta ao ecrã, sem pedido nem aceitação.
        $this->requestAs($this->teacher, $this->organization)->assertRedirect(self::REQUEST_URL)->assertSessionHasNoErrors();
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ModuleUnavailable')
                ->where('experimentalArea.activation', ExperimentalArea::SELF_SERVICE)
                ->where('experimentalArea.canRequest', true));
        $this->assertSame(0, $this->requests());
        $this->assertSame(0, $this->acceptances());
    }

    // ================================================================= condições

    #[Test]
    public function the_public_conditions_say_what_was_approved_with_the_configured_date(): void
    {
        $this->open(conditionsFrom: '2026-10-01');

        $response = $this->get('/condicoes-educacao-especial')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('legal/Document')
                ->where('document.effective_from', '2026-10-01')
                ->where('requestAccess', ['area' => 'accompaniment', 'label' => 'Pedir acesso experimental', 'activation' => 'request']));

        /** @var array{sections: list<array{heading: string, body: list<string>}>, intro: string, related: list<array{href: string}>} $document */
        $document = $response->viewData('page')['props']['document'];
        $text = $document['intro'].' '.implode(' ', array_merge(...array_map(fn (array $section): array => $section['body'], $document['sections'])));

        foreach ([
            'gratuita (até 30/06/2027)',
            'adesão é voluntária',
            'Não pede cartão',
            'não há cobrança automática',
            'Não consome o período experimental do plano Pro',
            'incluída nos planos Pro e Institucional, sem suplemento',
            'pelo menos 30 dias de antecedência',
            'nada é apagado por esse motivo',
            'exportá-lo',
            'A inteligência artificial não é usada no acompanhamento especializado',
            'apenas a profissionais autorizados',
            'Registe só o necessário',
            'Nas sessões de suporte técnico, o conteúdo desta área não é mostrado nem alterado',
            'Declaro que exerço a minha atividade no âmbito das minhas funções profissionais',
            'quando exerço por conta própria',
            'sem diagnósticos, relatórios clínicos nem dados de saúde',
            'Política de Privacidade e o Acordo de Tratamento de Dados',
            'Não há aceitação automática, pré-selecionada nem retroativa',
        ] as $phrase) {
            $this->assertStringContainsString($phrase, $text, $phrase);
        }

        $this->assertContains('/privacidade', array_column($document['related'], 'href'));
        $this->assertContains('/tratamento-de-dados', array_column($document['related'], 'href'));
    }

    #[Test]
    public function without_a_configured_date_or_after_the_end_there_is_no_invitation(): void
    {
        // Sem data a área está fechada: não há página a convidar a aderir.
        $this->open(until: null);
        $this->get('/condicoes-educacao-especial')->assertNotFound();
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.canRequest', false)->where('area.until', null));

        // Depois do fim, também não.
        $this->open();
        $this->get('/condicoes-educacao-especial')->assertOk();
        $this->travelTo(Carbon::parse('2027-07-01 00:00:00', 'Europe/Lisbon'));
        $this->get('/condicoes-educacao-especial')->assertNotFound();

        // Sem página de vigência configurada, a página aberta não mostra nenhuma data de vigência.
        $this->travelBack();
        $this->freezeToday(self::TODAY);
        $this->get('/condicoes-educacao-especial')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('document.effective_from', null));

        // O texto sem data não escreve nenhuma (o resumo é o mesmo mecanismo).
        $this->open(until: null);
        $summary = ExperimentalAreaConditions::summary($this->area(), 'Europe/Lisbon');
        $this->assertSame('É gratuita durante a experimentação.', $summary['items'][0]['title']);
        $this->assertStringStartsWith('Não pede cartão', $summary['items'][0]['body']);
    }

    // ================================================================= o pedido

    #[Test]
    public function the_request_screen_shows_the_conditions_with_the_box_unticked_and_the_state(): void
    {
        $this->open();

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('experimental-areas/Request')
                ->where('area.status', ExperimentalAreaActivation::AVAILABLE)
                ->where('area.canRequest', true)
                ->where('area.until', '30/06/2027')
                ->where('area.request', null)
                ->where('conditions.version', ExperimentalAreaConditions::version($this->area()))
                ->where('supportSession', false));

        // O ecrã de área indisponível convida a pedir.
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ModuleUnavailable')
                ->where('experimentalArea.canRequest', true)
                ->where('experimentalArea.requestUrl', self::REQUEST_URL));
    }

    #[Test]
    public function a_request_creates_a_pending_request_and_a_versioned_acceptance(): void
    {
        $this->open();

        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors()->assertRedirect(self::REQUEST_URL);

        $request = $this->pendingOf($this->organization);
        $this->assertSame($this->teacher->id, $request->user_id);
        $this->assertSame('accompaniment', $request->module_key);
        $this->assertSame('accompaniment', $request->pending_module_key);
        $this->assertNull($request->capability_grant_id);

        $acceptance = ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->sole();
        $this->assertSame($acceptance->id, $request->acceptance_id);
        $this->assertSame($this->organization->id, $acceptance->organization_id);
        $this->assertSame($this->teacher->id, $acceptance->user_id);
        $this->assertSame(ExperimentalAreaConditions::version($this->area()), $acceptance->version);
        $this->assertSame('2027-06-30', $acceptance->conditions_until);
        $this->assertSame(LegalDocuments::documentVersions(), [
            'terms_version' => $acceptance->terms_version,
            'processing_version' => $acceptance->processing_version,
            'privacy_version' => $acceptance->privacy_version,
        ]);

        // Pedir não concede nada.
        $this->assertSame(0, $this->grants($this->organization));
        $this->assertSame(AccessState::Locked, $this->state());

        // Auditoria só com ids e versões.
        $audit = AuditEvent::query()->withoutGlobalScopes()->where('event', 'experimental_area.requested')->sole();
        $this->assertSame($this->organization->id, $audit->organization_id);
        $this->assertEqualsCanonicalizing(['organization_id', 'experimental_access_request_id', 'acceptance_id', 'module_key'], array_keys((array) $audit->properties));
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'experimental_area.conditions_accepted')->count());

        // O estado do pedido vê-se na própria área e no ecrã do pedido.
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ModuleUnavailable')
                ->where('experimentalArea.canRequest', false)
                ->where('experimentalArea.request.status', 'pending'));
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.request.status', 'pending')->where('area.request.statusLabel', 'Pendente'));
    }

    #[Test]
    public function a_request_needs_the_box_ticked_and_the_current_version(): void
    {
        $this->open();

        $this->requestAs($this->teacher, $this->organization, accept: false)->assertSessionHasErrors('accept');
        $this->requestAs($this->teacher, $this->organization, version: 'uma-versao-antiga')->assertSessionHasErrors('accept');
        $this->requestAs($this->teacher, $this->organization, until: '31/12/2099')->assertSessionHasErrors('accept');

        $this->assertSame(0, $this->requests());
        $this->assertSame(0, $this->acceptances());
    }

    #[Test]
    public function a_second_pending_request_is_refused(): void
    {
        $this->open();

        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasErrors('area');

        $this->assertSame(1, $this->requests());
        $this->assertSame(1, $this->acceptances());

        // A base de dados também não aceita dois pendentes da mesma organização e área.
        $this->expectException(QueryException::class);
        $duplicate = new ExperimentalAccessRequest;
        $duplicate->forceFill([
            'organization_id' => $this->organization->id,
            'user_id' => $this->teacher->id,
            'module_key' => 'accompaniment',
            'status' => ExperimentalAccessRequestStatus::Pending,
            'pending_module_key' => 'accompaniment',
        ]);
        $this->inTenant($this->organization, fn () => $duplicate->save());
    }

    /** @return array<string, array{0: string}> */
    public static function plans(): array
    {
        return ['Base' => ['base'], 'Pro' => ['pro'], 'Institucional' => ['institutional']];
    }

    #[Test]
    #[DataProvider('plans')]
    public function a_personal_account_on_any_plan_can_request(string $plan): void
    {
        $this->open();
        $this->subscribeOrganizationTo($this->organization, $plan);

        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        $this->assertSame(1, $this->requests($this->organization));
    }

    #[Test]
    public function an_institution_follows_the_activation_rule_and_does_not_request(): void
    {
        $this->open();
        $head = User::factory()->create(['name' => 'Diretora Fictícia']);
        $institution = Organization::factory()->institutional()->create(['owner_id' => $head->id]);
        $institution->members()->attach($head->id, ['joined_at' => now()]);
        $this->subscribeOrganizationTo($institution, 'institutional');

        $this->actAs($head, $institution)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.status', ExperimentalAreaActivation::INSTITUTION)->where('area.canRequest', false));
        $this->actAs($head, $institution)->get('/acompanhamento')->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('experimentalArea.status', ExperimentalAreaActivation::INSTITUTION)->where('experimentalArea.canRequest', false));

        $this->requestAs($head, $institution)->assertSessionHasErrors('area');
        $this->assertSame(0, $this->requests());
        $this->assertSame(0, $this->acceptances());
    }

    #[Test]
    public function a_suspended_or_closing_account_does_not_request(): void
    {
        $this->open();
        OrganizationSubscription::query()->withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())
            ->update(['status' => SubscriptionStatus::Suspended->value]);

        $this->requestAs($this->teacher, $this->organization)->assertSessionHasErrors('area');
        $this->assertSame(0, $this->requests());
    }

    #[Test]
    public function a_support_session_neither_requests_nor_approves(): void
    {
        $this->open();

        $this->actAs($this->teacher, $this->organization)->withSession(['impersonator_id' => $this->admin->id])
            ->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('supportSession', true));
        $this->actAs($this->teacher, $this->organization)->withSession(['impersonator_id' => $this->admin->id])
            ->post(self::REQUEST_URL.'/pedido', ['accept' => '1', 'version' => ExperimentalAreaConditions::version($this->area())])
            ->assertForbidden();
        $this->assertSame(0, $this->requests());
        $this->assertSame(0, $this->acceptances());

        $this->flushSession();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $request = $this->pendingOf($this->organization);

        $this->actingAs($this->admin)->withSession(['impersonator_id' => $this->admin->id])
            ->post("/admin/experimental-access/{$request->ulid}/approve")->assertForbidden();
        $this->actingAs($this->admin)->withSession(['impersonator_id' => $this->admin->id])
            ->post('/admin/experimental-access/approve-pending', ['area' => 'accompaniment'])->assertForbidden();

        // Nem recusa, nem encerra sem decisão: a recusa é a da sessão de suporte.
        foreach (['decline', 'cancel'] as $decision) {
            $response = $this->actingAs($this->admin)->withSession(['impersonator_id' => $this->admin->id])
                ->post("/admin/experimental-access/{$request->ulid}/{$decision}");
            $this->assertSame(403, $response->getStatusCode(), "{$decision} não recusou na sessão de suporte.");
            $this->assertSame(__('Não é possível realizar esta ação durante uma sessão de suporte.'), $response->exception?->getMessage());
        }

        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $request->fresh()?->status);
        $this->assertSame(0, $this->grants($this->organization));
    }

    // ================================================================= a decisão

    #[Test]
    public function approving_grants_until_the_configured_date_without_consuming_the_trial(): void
    {
        $this->open();
        $trial = app(TrialEligibility::class);
        $usedBefore = $trial->usedBefore($this->organization);
        $canActivateBefore = $trial->canActivate($this->organization, $this->teacher);
        $subscriptionsBefore = OrganizationSubscription::query()->withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())->get()->toArray();

        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $request = $this->pendingOf($this->organization);

        $this->actingAs($this->admin)->get('/admin/experimental-access')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('admin/ExperimentalAccess')
                ->has('requests.data', 1)
                ->where('requests.data.0.ulid', $request->ulid)
                ->where('areas.0.pending', 1));

        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/approve")->assertSessionHasNoErrors()->assertRedirect();

        $request->refresh();
        $this->assertSame(ExperimentalAccessRequestStatus::Approved, $request->status);
        $this->assertNull($request->pending_module_key);
        $this->assertSame($this->admin->id, $request->decided_by);
        $this->assertNotNull($request->decided_at);

        $grant = CapabilityGrant::query()->withoutGlobalScope('organization')->findOrFail($request->capability_grant_id);
        $this->assertSame($this->area()->grantReason(), $grant->reason);
        $this->assertSame($this->admin->id, $grant->granted_by);
        $this->assertSame('2027-06-30 23:59:59', $grant->expires_at->setTimezone('Europe/Lisbon')->format('Y-m-d H:i:s'));
        $this->assertSame(AccessState::Allowed, $this->state());

        // Nem o período experimental do Pro nem as subscrições mudam.
        $this->assertFalse($usedBefore);
        $this->assertSame($usedBefore, $trial->usedBefore($this->organization));
        $this->assertSame($canActivateBefore, $trial->canActivate($this->organization, $this->teacher));
        $this->assertSame($subscriptionsBefore, OrganizationSubscription::query()->withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())->get()->toArray());

        $audit = AuditEvent::query()->withoutGlobalScopes()->where('event', 'experimental_area.request_approved')->sole();
        $this->assertNull($audit->organization_id);
        $this->assertEqualsCanonicalizing(['organization_id', 'experimental_access_request_id', 'capability_grant_id', 'module_key'], array_keys((array) $audit->properties));

        // O professor vê a aprovação e a área abre.
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.status', ExperimentalAreaActivation::ACTIVE)
                ->where('area.request.status', 'approved')
                ->where('area.canRequest', false));
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertOk();

        // Uma decisão não se repete.
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/decline")->assertSessionHasErrors('request');
        $this->assertSame(ExperimentalAccessRequestStatus::Approved, $request->fresh()?->status);
    }

    #[Test]
    public function after_approval_the_teacher_works_without_a_class_in_the_personal_account(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->pendingOf($this->organization)->ulid.'/approve')->assertSessionHasNoErrors();

        $this->actAs($this->teacher, $this->organization)->post('/acompanhamento', [
            'mode' => 'new', 'identification_kind' => 'pseudonym', 'responsibility' => 'direct_support',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->inTenant($this->organization, function (): void {
            $student = Accompaniment::query()->sole()->student;
            $this->assertSame(0, $student->enrollments()->count());
            $this->assertSame(0, SchoolClass::count());
        });
    }

    #[Test]
    public function declining_and_cancelling_close_the_request_and_let_the_teacher_ask_again(): void
    {
        $this->open();

        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $declined = $this->pendingOf($this->organization);
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$declined->ulid}/decline")->assertSessionHasNoErrors();

        $declined->refresh();
        $this->assertSame(ExperimentalAccessRequestStatus::Declined, $declined->status);
        $this->assertNull($declined->pending_module_key);
        $this->assertSame($this->admin->id, $declined->decided_by);
        $this->assertSame(0, $this->grants($this->organization));
        $this->assertSame(AccessState::Locked, $this->state());

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.request.status', 'declined')
                ->where('area.request.statusLabel', 'Recusado')
                ->where('area.canRequest', true));

        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $cancelled = $this->pendingOf($this->organization);
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$cancelled->ulid}/cancel")->assertSessionHasNoErrors();

        $this->assertSame(ExperimentalAccessRequestStatus::Cancelled, $cancelled->fresh()?->status);
        $this->assertSame(0, $this->grants($this->organization));
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'experimental_area.request_declined')->count());
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'experimental_area.request_cancelled')->count());
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('experimentalArea.request.status', 'cancelled')->where('experimentalArea.canRequest', true));
    }

    #[Test]
    public function the_pending_requests_are_approved_in_bulk_and_an_ineligible_one_stays_pending(): void
    {
        $this->open();
        $second = $this->newTeacher('Segunda Professora Fictícia', 'pro');
        $third = $this->newTeacher('Terceira Professora Fictícia', 'base');

        foreach ([$this->teacher, $second, $third] as $user) {
            $this->requestAs($user, $user->personalOrganization())->assertSessionHasNoErrors();
        }

        // Entretanto a terceira conta ficou suspensa: não pode aderir.
        OrganizationSubscription::query()->withoutGlobalScope('organization')
            ->where('organization_id', $third->personalOrganization()->getKey())
            ->update(['status' => SubscriptionStatus::Suspended->value]);

        $this->actingAs($this->admin)->post('/admin/experimental-access/approve-pending', ['area' => 'accompaniment', 'up_to' => $this->latestOf($third->personalOrganization())->ulid])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(ExperimentalAccessRequestStatus::Approved, $this->latestOf($this->organization)->status);
        $this->assertSame(ExperimentalAccessRequestStatus::Approved, $this->latestOf($second->personalOrganization())->status);
        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $this->latestOf($third->personalOrganization())->status);
        $this->assertSame(AccessState::Allowed, $this->state());
        $this->assertSame(AccessState::Allowed, $this->state($second->personalOrganization()));
        $this->assertSame(0, $this->grants($third->personalOrganization()));

        $bulk = AuditEvent::query()->withoutGlobalScopes()->where('event', 'experimental_area.requests_approved_in_bulk')->sole();
        // O MySQL guarda as chaves de um JSON ordenadas: compara-se sem ordem.
        $this->assertEquals(['module_key' => 'accompaniment', 'approved' => 2, 'skipped' => 1, 'up_to_request_id' => $this->latestOf($third->personalOrganization())->id], (array) $bulk->properties);
    }

    #[Test]
    public function the_platform_cannot_approve_while_the_area_is_off(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $request = $this->pendingOf($this->organization);

        $this->open(ExperimentalArea::OFF);
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/approve")->assertSessionHasErrors('area');

        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $request->fresh()?->status);
        $this->assertSame(0, $this->grants($this->organization));
    }

    #[Test]
    public function only_a_platform_admin_decides(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $request = $this->pendingOf($this->organization);

        $this->actAs($this->teacher, $this->organization)->get('/admin/experimental-access')->assertForbidden();
        $this->actAs($this->teacher, $this->organization)->post("/admin/experimental-access/{$request->ulid}/approve")->assertForbidden();
        $this->actAs($this->teacher, $this->organization)->post('/admin/experimental-access/approve-pending', ['area' => 'accompaniment'])->assertForbidden();

        try {
            app(DecideExperimentalAccessRequest::class)->approve($request, $this->teacher);
            $this->fail('Só a plataforma aprova.');
        } catch (AuthorizationException) {
            $this->assertSame(ExperimentalAccessRequestStatus::Pending, $request->fresh()?->status);
            $this->assertSame(0, $this->grants($this->organization));
        }
    }

    // ================================================================= isolamento

    #[Test]
    public function one_organization_request_changes_nothing_for_another(): void
    {
        $this->open();
        $other = $this->newTeacher('Outra Professora Fictícia');
        $otherOrganization = $other->personalOrganization();

        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $acceptanceId = $this->pendingOf($this->organization)->acceptance_id;

        // A porta da aprovação só aceita a aceitação da PRÓPRIA organização.
        $this->assertTrue(ExperimentalAreaConditions::isCurrent($this->organization, $acceptanceId, $this->area()));
        $this->assertFalse(ExperimentalAreaConditions::isCurrent($otherOrganization, $acceptanceId, $this->area()));

        // A outra conta não vê o pedido desta e pode pedir por si.
        $this->actAs($other, $otherOrganization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.request', null)->where('area.canRequest', true));
        $this->requestAs($other, $otherOrganization)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->requests($otherOrganization));

        // Aprovar a de uma não concede nada à outra.
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->pendingOf($this->organization)->ulid.'/approve')->assertSessionHasNoErrors();
        $this->assertSame(AccessState::Allowed, $this->state());
        $this->assertSame(AccessState::Locked, $this->state($otherOrganization));
        $this->assertSame(0, $this->grants($otherOrganization));
        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $this->pendingOf($otherOrganization)->status);

        // A aceitação de uma conta não vale noutra.
        $this->assertNotNull(ExperimentalAreaConditions::currentAcceptance($this->organization, $this->teacher, $this->area()));
        $this->assertNull(ExperimentalAreaConditions::currentAcceptance($otherOrganization, $this->teacher, $this->area()));

        // Dentro do tenant, os pedidos de uma organização não se veem a partir da outra.
        $this->assertSame(1, $this->inTenant($otherOrganization, fn () => ExperimentalAccessRequest::query()->count()));

        // Um pedido de uma conta apontado à aceitação de outra não se aprova.
        DB::table('experimental_access_requests')->where('id', $this->pendingOf($otherOrganization)->id)->update(['acceptance_id' => $acceptanceId]);
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->pendingOf($otherOrganization)->ulid.'/approve')->assertSessionHasErrors('request');
        $this->assertSame(0, $this->grants($otherOrganization));
    }

    #[Test]
    public function a_change_of_the_general_documents_does_not_invalidate_the_acceptance(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        // Uma aceitação gravada com versões antigas dos documentos gerais continua a valer.
        ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->toBase()
            ->update(['terms_version' => '2020-01-01', 'processing_version' => '2020-01-01', 'privacy_version' => '2020-01-01']);

        $this->assertNotNull(ExperimentalAreaConditions::currentAcceptance($this->organization, $this->teacher, $this->area()));
        // E pela porta que decide a aprovação.
        $request = $this->pendingOf($this->organization);
        $this->assertTrue(ExperimentalAreaConditions::isCurrent($this->organization, $request->acceptance_id, $this->area()));

        // Uma versão nova das condições da área já não é a aceite.
        config(['experimental_area_conditions.accompaniment.version' => 'educacao-especial-experimental-4']);
        $this->assertNull(ExperimentalAreaConditions::currentAcceptance($this->organization, $this->teacher, $this->area()));
        $this->assertFalse(ExperimentalAreaConditions::isCurrent($this->organization, $request->acceptance_id, $this->area()));

        // De volta à versão aceite, a aprovação passa, com os documentos gerais antigos na aceitação.
        config(['experimental_area_conditions.accompaniment.version' => 'educacao-especial-experimental-3']);
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/approve")->assertSessionHasNoErrors();
        $this->assertSame(ExperimentalAccessRequestStatus::Approved, $request->refresh()->status);
    }

    #[Test]
    public function a_decided_request_and_the_acceptances_are_never_changed_nor_deleted(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $request = $this->pendingOf($this->organization);
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/decline")->assertSessionHasNoErrors();

        $this->inTenant($this->organization, function (): void {
            $request = ExperimentalAccessRequest::query()->sole();
            $acceptance = ExperimentalAreaConditionAcceptance::query()->sole();

            foreach ([
                fn () => $request->forceFill(['status' => ExperimentalAccessRequestStatus::Approved])->save(),
                fn () => $request->delete(),
                fn () => $acceptance->forceFill(['version' => 'outra'])->save(),
                fn () => $acceptance->delete(),
            ] as $attempt) {
                try {
                    $attempt();
                    $this->fail('Devia ter sido recusado.');
                } catch (\LogicException) {
                    // esperado
                }
            }
        });

        $this->assertSame(1, $this->requests());
        $this->assertSame(1, $this->acceptances());
    }

    #[Test]
    public function a_change_of_the_conditions_after_the_request_needs_a_new_acceptance_before_approval(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $request = $this->pendingOf($this->organization);

        // A data de fim mudou depois do pedido: o texto aceite já não é o que se aplicaria.
        $this->open(until: '2027-07-31');
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/approve")->assertSessionHasErrors('request');
        $this->actingAs($this->admin)->post('/admin/experimental-access/approve-pending', ['area' => 'accompaniment', 'up_to' => $request->ulid])->assertSessionHasNoErrors();
        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $request->fresh()?->status);
        $this->assertSame(0, $this->grants($this->organization));

        // O professor vê o que falta e confirma no MESMO pedido.
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.needsNewAcceptance', true)->where('area.canRequest', true));
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->requests());
        $this->assertSame(2, $this->acceptances());
        $this->assertNotSame($request->acceptance_id, $request->refresh()->acceptance_id);

        // Uma versão nova do texto tem o mesmo efeito.
        config(['experimental_area_conditions.accompaniment.version' => 'educacao-especial-experimental-4']);
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/approve")->assertSessionHasErrors('request');
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/approve")->assertSessionHasNoErrors();
        $this->assertSame(ExperimentalAccessRequestStatus::Approved, $request->refresh()->status);
        $this->assertSame('2027-07-31 23:59:59', CapabilityGrant::query()->withoutGlobalScope('organization')->findOrFail($request->refresh()->capability_grant_id)
            ->expires_at->setTimezone('Europe/Lisbon')->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function a_platform_admin_does_not_approve_the_request_of_their_own_account(): void
    {
        $this->open();
        $adminOrganization = $this->admin->personalOrganization();
        $this->requestAs($this->admin, $adminOrganization)->assertSessionHasNoErrors();
        $request = $this->pendingOf($adminOrganization);

        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/approve")->assertSessionHasErrors('request');
        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $request->fresh()?->status);
        $this->assertSame(0, $this->grants($adminOrganization));

        // Outra pessoa da plataforma aprova.
        $colleague = User::factory()->create(['name' => 'Outra Operadora Fictícia']);
        $colleague->forceFill(['is_platform_admin' => true])->save();
        $this->actingAs($colleague)->post("/admin/experimental-access/{$request->ulid}/approve")->assertSessionHasNoErrors();
        $this->assertSame(ExperimentalAccessRequestStatus::Approved, $request->refresh()->status);
    }

    #[Test]
    public function approving_after_a_revocation_or_a_closure_request_is_refused(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $request = $this->pendingOf($this->organization);

        $this->organization->forceFill(['closure_requested_at' => now()])->save();
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/approve")->assertSessionHasErrors('area');
        $this->assertSame(0, $this->grants($this->organization));
        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $request->fresh()?->status);
    }

    #[Test]
    public function an_administration_block_keeps_the_area_closed_even_with_a_grant(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->pendingOf($this->organization)->ulid.'/approve')->assertSessionHasNoErrors();
        $this->grantAccompaniment($this->organization, enabled: false);

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.status', ExperimentalAreaActivation::UNAVAILABLE));
    }

    #[Test]
    public function the_migrations_refuse_to_drop_tables_with_records(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        foreach (['2027_03_20_000200_create_experimental_access_requests_table.php', '2027_03_20_000100_create_experimental_area_condition_acceptances_table.php'] as $file) {
            $migration = require database_path('migrations/'.$file);

            try {
                $migration->down();
                $this->fail("{$file} devia recusar.");
            } catch (\RuntimeException $exception) {
                $this->assertStringContainsString('contains records', $exception->getMessage());
            }
        }
    }

    private function latestOf(Organization $organization): ExperimentalAccessRequest
    {
        return ExperimentalAccessRequest::query()->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())->latest('id')->firstOrFail();
    }

    #[Test]
    public function the_request_screen_keeps_working_after_the_end_and_says_so(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->pendingOf($this->organization)->ulid.'/approve')->assertSessionHasNoErrors();

        $this->travelTo(Carbon::parse('2027-07-01 00:00:00', 'Europe/Lisbon'));

        // Com a data passada a área fecha às adesões; quem aderiu fica em consulta.
        $this->assertSame(AccessState::ReadOnly, $this->state());
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.status', ExperimentalAreaActivation::ENDED)->where('area.canRequest', false));
    }

    // ================================================================= um só estado «fechado» (O1–O3)

    /** @param  array<string, mixed>|null  $flash */
    private function toastOf(?array $flash): ?string
    {
        return $flash['toast']['message'] ?? null;
    }

    #[Test]
    public function o1_a_pending_request_after_the_end_says_it_ended_and_never_asks_to_confirm(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        // Depois do fim, o texto em vigor deixa de coincidir com o aceite (sem data): antes, isto
        // pedia «confirme as condições atuais» sem haver formulário.
        $this->travelTo(Carbon::parse('2027-07-01 00:00:00', 'Europe/Lisbon'));

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('experimental-areas/Request')
                ->where('area.requestWindow', 'ended')
                ->where('area.endedOn', '30/06/2027')
                ->where('area.request.status', 'pending')
                ->where('area.needsNewAcceptance', false)
                ->where('area.canRequest', false));

        // O mesmo no ecrã de área indisponível.
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ModuleUnavailable')
                ->where('experimentalArea.requestWindow', 'ended')
                ->where('experimentalArea.needsNewAcceptance', false)
                ->where('experimentalArea.canRequest', false));
    }

    #[Test]
    public function o1_with_the_requests_closed_a_changed_text_does_not_ask_for_a_new_acceptance(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        config(['experimental_area_conditions.accompaniment.version' => 'educacao-especial-experimental-4']);

        // Aberta: pede-se a nova aceitação, no mesmo pedido.
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.requestWindow', 'open')->where('area.needsNewAcceptance', true));

        // Fechada: não há formulário, por isso não se pede.
        $this->open(ExperimentalArea::OFF);
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.requestWindow', 'closed')
                ->where('area.endedOn', null)
                ->where('area.needsNewAcceptance', false)
                ->where('area.canRequest', false));
    }

    #[Test]
    public function o2_closing_the_requests_with_the_form_open_returns_to_the_screen_and_says_so(): void
    {
        $this->open();
        // Sem história: só viu o ecrã com os pedidos abertos.
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.canRequest', true)->where('area.requestWindow', 'open'));

        $this->open(ExperimentalArea::OFF);

        // Antes: 404 e o modal «Página não encontrada». Agora volta ao ecrã, sem pedido nem aceitação.
        $this->requestAs($this->teacher, $this->organization)
            ->assertRedirect(self::REQUEST_URL)
            ->assertSessionHasNoErrors();
        $this->assertSame('Os pedidos de acesso fecharam entretanto. O pedido não foi enviado.', $this->toastOf(session('inertia.flash_data')));
        $this->assertSame(0, $this->requests());
        $this->assertSame(0, $this->acceptances());

        // Recarregar continua a abrir o ecrã, que diz que os pedidos fecharam.
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.requestWindow', 'closed')->where('area.canRequest', false));

        // Quem nunca viu o ecrã aberto continua a não o encontrar: desligada, a área não existe para ele.
        $other = $this->newTeacher('Professor Fictício Sem Ecrã', 'pro');
        $this->actAs($other, $other->personalOrganization())->get(self::REQUEST_URL)->assertNotFound();
        $this->requestAs($other, $other->personalOrganization())->assertNotFound();
    }

    #[Test]
    public function o3_a_request_after_the_end_with_the_mode_still_request_returns_with_ended(): void
    {
        $this->open();
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk();
        // O formulário ficou aberto com a data de então.
        $until = ExperimentalAreaConditions::until($this->area(), $this->organization->timezone);

        $this->travelTo(Carbon::parse('2027-07-01 00:00:00', 'Europe/Lisbon'));

        // Antes: 302 com um erro escondido num formulário que já não se mostrava.
        $this->requestAs($this->teacher, $this->organization, until: $until)
            ->assertRedirect(self::REQUEST_URL)
            ->assertSessionHasNoErrors();
        $this->assertSame('A experimentação terminou. O pedido não foi enviado.', $this->toastOf(session('inertia.flash_data')));
        $this->assertSame(0, $this->requests());
        $this->assertSame(0, $this->acceptances());

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.requestWindow', 'ended')
                ->where('area.endedOn', '30/06/2027')
                ->where('area.status', ExperimentalAreaActivation::UNAVAILABLE)
                ->where('area.canRequest', false)
                ->where('area.until', null));

        // Depois do fim, quem nunca pediu não vê uma entrada em Configurações › Plano que já não leva a nada.
        $this->actAs($this->teacher, $this->organization)->get('/settings/plan')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('experimentalAreas'));
    }

    #[Test]
    public function in_self_service_a_pending_request_can_still_be_approved_or_is_closed_by_activating(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->open(ExperimentalArea::SELF_SERVICE);

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('experimental-areas/Request')
                ->where('area.requestWindow', 'open')
                ->where('area.status', ExperimentalAreaActivation::AVAILABLE)
                ->where('area.request.status', 'pending')
                ->where('area.needsNewAcceptance', false)
                ->where('area.canRequest', true)
                ->where('area.canWithdraw', true));

        // Enviar para o pedido volta ao ecrã sem nova aceitação nem novo pedido.
        $this->requestAs($this->teacher, $this->organization)->assertRedirect(self::REQUEST_URL)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->requests());
        $this->assertSame(1, $this->acceptances());

        $this->actAs($this->teacher, $this->organization)->get('/settings/plan')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('experimentalAreas.0.requestWindow', 'open')
                ->where('experimentalAreas.0.request.status', 'pending'));

        // O pendente continua a poder ser aprovado pela plataforma (passagem à Fase 2).
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->pendingOf($this->organization)->ulid.'/approve')->assertSessionHasNoErrors();
        $this->assertSame(AccessState::Allowed, $this->state());
    }

    #[Test]
    public function the_request_screen_shows_dates_in_full(): void
    {
        $this->travelTo(Carbon::parse('2027-01-05 10:00:00', 'Europe/Lisbon'));
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.untilLabel', '30/06/2027')
                ->where('area.until', '30/06/2027')
                ->where('area.request.createdAt', '05/01/2027'));
    }

    #[Test]
    public function the_accepted_copy_says_when_it_was_accepted_and_why_the_area_is_closed(): void
    {
        $this->travelTo(Carbon::parse('2027-01-05 10:00:00', 'Europe/Lisbon'));
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        $this->open(ExperimentalArea::OFF);
        $this->actingAs($this->teacher)->get('/condicoes-educacao-especial')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('document.accepted_copy', true)
                ->where('document.effective_from', '2027-01-05')
                ->where('document.intro', fn (string $intro): bool => str_starts_with($intro, 'É o texto que aceitou. Os pedidos de acesso estão fechados;')));

        $this->open();
        $this->travelTo(Carbon::parse('2027-07-01 00:00:00', 'Europe/Lisbon'));
        $this->actingAs($this->teacher)->get('/condicoes-educacao-especial')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('document.accepted_copy', true)
                ->where('document.intro', fn (string $intro): bool => str_starts_with($intro, 'É o texto que aceitou. A experimentação terminou;')));
    }

    #[Test]
    public function after_the_end_the_backoffice_says_the_request_can_only_be_closed(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $pending = $this->pendingOf($this->organization);
        $this->travelTo(Carbon::parse('2027-07-01 00:00:00', 'Europe/Lisbon'));

        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$pending->ulid.'/approve')
            ->assertSessionHasErrors(['area' => 'A experimentação desta área terminou: este pedido já não pode ser aprovado. Pode encerrá-lo sem decisão.']);
        $this->assertSame(0, $this->grants($this->organization));

        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$pending->ulid.'/cancel')->assertSessionHasNoErrors();
        $this->assertSame(ExperimentalAccessRequestStatus::Cancelled, $pending->fresh()?->status);
    }

    #[Test]
    public function with_the_requests_closed_for_now_the_backoffice_says_the_request_waits(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $pending = $this->pendingOf($this->organization);

        // Desligada (ou sem data) é de momento, não definitivo: o pedido fica pendente.
        foreach ([[ExperimentalArea::OFF, self::UNTIL], [ExperimentalArea::REQUEST, null]] as [$activation, $until]) {
            $this->open($activation, $until);
            $this->actingAs($this->admin)->post('/admin/experimental-access/'.$pending->ulid.'/approve')
                ->assertSessionHasErrors(['area' => 'Os pedidos desta área estão fechados de momento: o pedido fica pendente e pode ser aprovado quando a área reabrir.']);
            $this->assertSame(ExperimentalAccessRequestStatus::Pending, $pending->fresh()?->status);
        }
    }

    #[Test]
    public function the_session_mark_of_the_open_screen_does_not_travel_to_another_organization(): void
    {
        $head = $this->newTeacher('Diretora Fictícia');
        $institution = Organization::factory()->institutional()->create(['owner_id' => $head->id]);
        $institution->members()->attach($head->id, ['joined_at' => now()]);
        $this->subscribeOrganizationTo($institution, 'institutional');

        $this->open();
        $this->actAs($head, $institution)->get(self::REQUEST_URL)->assertOk();
        $this->open(ExperimentalArea::OFF);

        // Na organização onde viu o ecrã aberto, continua a vê-lo; noutra, não.
        $this->actAs($head, $institution)->get(self::REQUEST_URL)->assertOk();
        $this->actAs($head, $head->personalOrganization())->get(self::REQUEST_URL)->assertNotFound();
    }

    #[Test]
    public function in_the_last_days_the_screen_warns_without_promising_a_deadline(): void
    {
        $this->open();

        // Longe do fim, sem aviso.
        $this->travelTo(Carbon::parse('2027-06-15 12:00:00', 'Europe/Lisbon'));
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.endsSoon', false));

        // A 14 dias do fim (30/06 às 23:59:59), com aviso.
        $this->travelTo(Carbon::parse('2027-06-17 00:00:00', 'Europe/Lisbon'));
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.endsSoon', true)->where('area.untilLabel', '30/06/2027'));

        // Com os pedidos fechados, nunca.
        $this->open(ExperimentalArea::OFF);
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.endsSoon', false));
    }

    #[Test]
    public function the_cancelled_status_is_not_called_annulled(): void
    {
        $this->assertSame('Encerrado sem decisão', ExperimentalAccessRequestStatus::Cancelled->label());
    }

    // ================================================================= segunda revisão

    #[Test]
    public function with_the_area_active_the_screen_shows_the_grant_date_not_the_configured_one(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->pendingOf($this->organization)->ulid.'/approve')->assertSessionHasNoErrors();

        // A data da configuração muda depois da concessão: o professor vê até quando vai a SUA.
        $this->open(until: '2027-07-31');
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.status', ExperimentalAreaActivation::ACTIVE)
                ->where('area.accessUntil', '30/06/2027')
                ->where('area.until', '31/07/2027')
                ->where('area.untilLabel', '31/07/2027'));
    }

    #[Test]
    public function the_accepted_text_is_kept_and_who_accepted_keeps_reading_it_after_the_end_or_with_the_area_off(): void
    {
        $this->open();
        $other = $this->newTeacher('Outra Professora Fictícia');
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        // A aceitação guarda o texto tal como se mostrou e o seu sha256.
        $acceptance = ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->sole();
        $text = ExperimentalAreaConditions::text($this->area(), 'Europe/Lisbon');
        $this->assertSame($text, $acceptance->acceptedText());
        $this->assertSame(ExperimentalAreaConditions::hash($text), $acceptance->text_hash);
        // O hash é dos bytes guardados (também em MySQL, que reordenaria uma coluna JSON).
        $this->assertSame(hash('sha256', $acceptance->accepted_text), $acceptance->text_hash);
        $this->assertSame(64, strlen($acceptance->text_hash));
        $this->assertStringContainsString('30/06/2027', $acceptance->accepted_text);

        // A ligação para as condições está no ecrã do pedido, mesmo sem formulário.
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.canRequest', false)->where('area.conditionsAvailable', true));

        // Depois do fim: a página pública desaparece, mas quem aceitou lê o texto que aceitou.
        $this->travelTo(Carbon::parse('2027-07-01 00:00:00', 'Europe/Lisbon'));
        config(['experimental_area_conditions.accompaniment.version' => 'educacao-especial-experimental-4']);
        $this->app['auth']->guard('web')->logout();
        $this->get('/condicoes-educacao-especial')->assertNotFound();
        $this->actingAs($other)->get('/condicoes-educacao-especial')->assertNotFound();
        $this->actingAs($this->teacher)->get('/condicoes-educacao-especial')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('legal/Document')
                ->where('requestAccess', null)
                ->where('document.accepted_copy', true)
                ->where('document.version', 'educacao-especial-experimental-3')
                ->where('document.sections', $text['sections']));

        // Com a área desligada, o mesmo; o ecrã do pedido abre para quem tem história, sem pedir.
        $this->travelBack();
        $this->freezeToday(self::TODAY);
        config(['experimental_area_conditions.accompaniment.version' => 'educacao-especial-experimental-3']);
        $this->open(ExperimentalArea::OFF);
        $this->actingAs($this->teacher)->get('/condicoes-educacao-especial')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('requestAccess', null)->where('document.accepted_copy', true));
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.canRequest', false)
                ->where('area.request.status', 'pending')
                ->where('area.conditionsAvailable', true));
        $this->actAs($other, $other->personalOrganization())->get(self::REQUEST_URL)->assertNotFound();
        // Quem tem história e envia com a área desligada volta ao ecrã, que diz que os pedidos fecharam.
        $this->requestAs($this->teacher, $this->organization)->assertRedirect(self::REQUEST_URL)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->requests());
    }

    #[Test]
    public function the_plan_settings_have_a_fixed_entry_only_with_the_area_open_or_with_history(): void
    {
        // Desligada e sem história: a página fica a de antes.
        $this->actAs($this->teacher, $this->organization)->get('/settings/plan')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('experimentalAreas'));

        $this->open();
        $this->actAs($this->teacher, $this->organization)->get('/settings/plan')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('experimentalAreas', 1)
                ->where('experimentalAreas.0.key', 'accompaniment')
                ->where('experimentalAreas.0.status', ExperimentalAreaActivation::AVAILABLE)
                ->where('experimentalAreas.0.canRequest', true)
                ->where('experimentalAreas.0.requestUrl', self::REQUEST_URL));

        // Recusado: a entrada e o ecrã de área indisponível dizem-no e deixam voltar a pedir.
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->pendingOf($this->organization)->ulid.'/decline')->assertSessionHasNoErrors();
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('experimentalArea.request.status', 'declined')
                ->where('experimentalArea.canRequest', true));

        // Desligada depois: quem tem história continua a ver a entrada; quem não tem, não.
        $this->open(ExperimentalArea::OFF);
        $this->actAs($this->teacher, $this->organization)->get('/settings/plan')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('experimentalAreas.0.request.status', 'declined')
                ->where('experimentalAreas.0.canRequest', false));
        $other = $this->newTeacher('Outra Professora Fictícia');
        $this->actAs($other, $other->personalOrganization())->get('/settings/plan')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('experimentalAreas'));

        // Em `self_service` a adesão está aberta: a entrada aparece também sem história, para ativar.
        $this->open(ExperimentalArea::SELF_SERVICE);
        $this->actAs($other, $other->personalOrganization())->get('/settings/plan')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('experimentalAreas.0.activation', ExperimentalArea::SELF_SERVICE)
                ->where('experimentalAreas.0.canRequest', true));
    }

    #[Test]
    public function who_already_has_the_area_by_another_way_is_told_so(): void
    {
        $this->open();
        $this->grantAccompaniment($this->organization);

        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertOk();
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.status', ExperimentalAreaActivation::AVAILABLE)
                ->where('area.otherAccess', true)
                ->where('area.canRequest', true));
        $this->actAs($this->teacher, $this->organization)->get('/settings/plan')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('experimentalAreas.0.otherAccess', true));

        // Com a concessão da própria área, deixa de ser «outra via».
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->pendingOf($this->organization)->ulid.'/approve')->assertSessionHasNoErrors();
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.status', ExperimentalAreaActivation::ACTIVE)->where('area.otherAccess', false));
    }

    #[Test]
    public function the_request_locks_the_organization_and_the_closing_locks_it_before_the_request(): void
    {
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $request = $this->pendingOf($this->organization);

        // Em MySQL os bloqueios aparecem como `for update`; em SQLite a gramática não os escreve, e o
        // teste confirma só que as leituras existem (a CI corre-o em MySQL).
        $lock = DB::connection()->getDriverName() === 'mysql' ? ' for update' : '';
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = (string) $query->sql;
        });

        $this->requestAs($this->teacher, $this->organization)->assertSessionHasErrors('area');
        // O pedido bloqueia a organização e só DEPOIS lê o pendente — sem `for update` próprio (P3-1):
        // em MySQL, um `FOR UPDATE` sobre um pendente inexistente bloquearia o intervalo do índice, e
        // com ele os pedidos de outras organizações.
        $organizationRead = collect($queries)->search(fn (string $sql): bool => (str_contains($sql, 'from `organizations`') || str_contains($sql, 'from "organizations"'))
            && str_ends_with($sql, $lock));
        $pendingRead = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'experimental_access_requests') && str_contains($sql, 'pending_module_key'));
        $this->assertNotFalse($organizationRead, 'O pedido bloqueia a organização.');
        $this->assertNotFalse($pendingRead, 'O pedido lê o pendente.');
        $this->assertLessThan($pendingRead, $organizationRead, 'A organização bloqueia-se antes de ler o pendente.');
        $this->assertStringNotContainsString('for update', $queries[$pendingRead], 'O pendente lê-se sem bloqueio próprio.');

        $queries = [];
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/decline")->assertSessionHasNoErrors();
        $organizationLock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from `organizations`') || str_contains($sql, 'from "organizations"')
            ? str_ends_with($sql, $lock) : false);
        $requestLock = collect($queries)->search(fn (string $sql): bool => (str_contains($sql, 'from `experimental_access_requests`') || str_contains($sql, 'from "experimental_access_requests"'))
            && str_ends_with($sql, $lock));
        $this->assertNotFalse($organizationLock, 'Recusar bloqueia a organização.');
        $this->assertNotFalse($requestLock, 'Recusar bloqueia o pedido.');
        $this->assertLessThan($requestLock, $organizationLock, 'A organização bloqueia-se antes do pedido, como na aprovação.');
        $this->assertSame(ExperimentalAccessRequestStatus::Declined, $request->fresh()?->status);
    }

    #[Test]
    public function approving_all_stops_at_the_last_request_the_operator_saw(): void
    {
        $this->open();
        $second = $this->newTeacher('Segunda Professora Fictícia', 'pro');
        $third = $this->newTeacher('Terceira Professora Fictícia', 'base');

        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->requestAs($second, $second->personalOrganization())->assertSessionHasNoErrors();
        $seen = $this->latestOf($second->personalOrganization())->ulid;

        $this->actingAs($this->admin)->get('/admin/experimental-access')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('areas.0.pending', 2)->where('areas.0.lastPendingUlid', $seen));

        // Um pedido chega depois de a lista ser vista: não entra no lote.
        $this->requestAs($third, $third->personalOrganization())->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/experimental-access/approve-pending', ['area' => 'accompaniment', 'up_to' => $seen])->assertSessionHasNoErrors();

        $this->assertSame(ExperimentalAccessRequestStatus::Approved, $this->latestOf($this->organization)->status);
        $this->assertSame(ExperimentalAccessRequestStatus::Approved, $this->latestOf($second->personalOrganization())->status);
        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $this->latestOf($third->personalOrganization())->status);
        $this->assertSame(0, $this->grants($third->personalOrganization()));

        // Sem o último visto, ou com um que não existe, não se aprova nada.
        $this->actingAs($this->admin)->post('/admin/experimental-access/approve-pending', ['area' => 'accompaniment'])->assertSessionHasErrors('up_to');
        $this->actingAs($this->admin)->post('/admin/experimental-access/approve-pending', ['area' => 'accompaniment', 'up_to' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'])->assertNotFound();
        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $this->latestOf($third->personalOrganization())->status);
    }

    #[Test]
    public function the_conditions_text_is_tied_to_its_version(): void
    {
        /** @var array<string, mixed> $conditions */
        $conditions = (array) config('experimental_area_conditions.accompaniment');
        $version = $conditions['version'];
        unset($conditions['version']);

        $this->assertSame(
            ['educacao-especial-experimental-3' => 'c596f21b2a41faf25820b4919149cb2aca5236323705f6d1e1b60ab5d7537384'],
            [$version => hash('sha256', (string) json_encode($conditions, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))],
            'O texto das condições mudou: muda a `version`, atualiza aqui o hash e, depois da primeira aceitação, avisa com pelo menos 30 dias (docs/backoffice.md).',
        );
    }

    #[Test]
    public function the_responsibility_declaration_has_a_stable_identifier_and_one_box(): void
    {
        $declaration = (string) config('experimental_area_conditions.accompaniment.responsibility_declaration');
        $this->assertStringStartsWith('Declaro que exerço a minha atividade', $declaration);
        $this->assertStringContainsString('por conta própria', $declaration);

        /** @var list<array<string, mixed>> $sections */
        $sections = (array) config('experimental_area_conditions.accompaniment.sections');
        $this->assertCount(1, array_filter($sections, fn (array $section): bool => ($section['id'] ?? null) === 'responsibility_declaration'));

        // Num bloco próprio, com título, junto à caixa — não como mais um ponto do resumo.
        $text = ExperimentalAreaConditions::text($this->area(), 'Europe/Lisbon');
        $this->assertSame(['title' => 'Declaração de responsabilidade', 'body' => $declaration], $text['declaration'] ?? null);
        $this->assertNotContains($declaration, array_column($text['items'], 'body'));
        $this->assertSame($text['declaration'], ExperimentalAreaConditions::summary($this->area(), 'Europe/Lisbon')['declaration']);

        // O identificador não entra no texto mostrado nem no guardado (nem, por isso, no hash).
        $this->assertStringNotContainsString('responsibility_declaration', ExperimentalAreaConditions::encode($text));
        $this->assertStringContainsString($declaration, ExperimentalAreaConditions::encode($text));
        // Uma só caixa, que refere a declaração.
        $this->assertSame('Li e aceito as condições específicas da experimentação da Educação Especial e Inclusão e a declaração de responsabilidade.', $text['acceptance']);
        // A declaração não repete o compromisso que antes vivia à parte.
        $this->assertStringNotContainsString('regras da sua escola', ExperimentalAreaConditions::encode($text));
    }

    #[Test]
    public function the_database_refuses_an_unknown_state_or_an_incoherent_pending_key(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('As restrições CHECK só existem em MySQL.');
        }

        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $id = $this->pendingOf($this->organization)->id;

        foreach ([
            ['status' => 'outro', 'pending_module_key' => null],
            ['pending_module_key' => null],
            ['status' => ExperimentalAccessRequestStatus::Declined->value],
        ] as $change) {
            try {
                DB::table('experimental_access_requests')->where('id', $id)->update($change);
                $this->fail('A base de dados devia recusar '.json_encode($change));
            } catch (QueryException $exception) {
                $this->assertStringContainsString('ea_requests_', $exception->getMessage());
            }
        }

        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $this->pendingOf($this->organization)->status);
    }

    #[Test]
    public function the_personal_export_carries_the_requests_and_the_acceptances_as_metadata_only(): void
    {
        Storage::fake('local');
        $this->open();
        $other = $this->newTeacher('Outra Professora Fictícia');
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->pendingOf($this->organization)->ulid.'/decline')->assertSessionHasNoErrors();
        $this->requestAs($other, $other->personalOrganization())->assertSessionHasNoErrors();

        $csv = $this->exportedFile($this->teacher, $this->organization, 'configuracao/areas-experimentais.csv');
        $this->assertIsString($csv);
        foreach (['Aceitação das condições', 'Pedido de acesso experimental', 'Recusado', 'educacao-especial-experimental-3', '2027-06-30'] as $expected) {
            $this->assertStringContainsString($expected, $csv);
        }
        // Só metadados: nem o texto das condições, nem os pedidos de outra conta.
        $this->assertStringNotContainsString('Não pede cartão', $csv);
        $this->assertStringNotContainsString('Pendente', $csv);

        // Sem pedidos nem aceitações, o ficheiro não existe.
        $third = $this->newTeacher('Terceira Professora Fictícia');
        $this->assertFalse($this->exportedFile($third, $third->personalOrganization(), 'configuracao/areas-experimentais.csv'));
    }

    private function exportedFile(User $user, Organization $organization, string $name): string|false
    {
        $this->actAs($user, $organization)->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $user->id)->latest('id')->firstOrFail();

        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path((string) $export->disk_path)));
        $content = $zip->getFromName($name);
        $zip->close();

        return $content;
    }
}
