<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Actions\ExperimentalAreas\DecideExperimentalAccessRequest;
use App\Models\Accompaniment;
use App\Models\AuditEvent;
use App\Models\CapabilityGrant;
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
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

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

    private const REQUEST_URL = '/areas-experimentais/educacao-especial';

    private User $teacher;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday();
        $this->withoutVite();
        config(['lapis.experimental_areas.accompaniment' => ['activation' => 'off', 'until' => null, 'conditions_from' => null]]);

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
    public function with_self_service_there_are_conditions_but_no_requests(): void
    {
        $this->open(ExperimentalArea::SELF_SERVICE);

        $this->get('/condicoes-educacao-especial')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('legal/Document')
                ->where('requestAccess', null)
                ->where('document.version', ExperimentalAreaConditions::version($this->area())));

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertNotFound();
        $this->requestAs($this->teacher, $this->organization)->assertNotFound();
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ModuleUnavailable')->missing('experimentalArea'));
        $this->assertSame(0, $this->requests());
    }

    // ================================================================= condições

    #[Test]
    public function the_public_conditions_say_what_was_approved_with_the_configured_date(): void
    {
        $this->open(conditionsFrom: '2026-10-01');

        $response = $this->get('/condicoes-educacao-especial')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('legal/Document')
                ->where('document.effective_from', '2026-10-01')
                ->where('requestAccess', ['area' => 'accompaniment', 'label' => 'Pedir acesso experimental']));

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
            'Nas sessões de suporte técnico, esta área não aceita alterações',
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
        $this->freezeToday();
        $this->get('/condicoes-educacao-especial')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('document.effective_from', null));

        // O texto sem data não escreve nenhuma (o resumo é o mesmo mecanismo).
        $summary = ExperimentalAreaConditions::summary($this->area(), null);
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

        $this->actingAs($this->admin)->post('/admin/experimental-access/approve-pending', ['area' => 'accompaniment'])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(ExperimentalAccessRequestStatus::Approved, $this->latestOf($this->organization)->status);
        $this->assertSame(ExperimentalAccessRequestStatus::Approved, $this->latestOf($second->personalOrganization())->status);
        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $this->latestOf($third->personalOrganization())->status);
        $this->assertSame(AccessState::Allowed, $this->state());
        $this->assertSame(AccessState::Allowed, $this->state($second->personalOrganization()));
        $this->assertSame(0, $this->grants($third->personalOrganization()));

        $bulk = AuditEvent::query()->withoutGlobalScopes()->where('event', 'experimental_area.requests_approved_in_bulk')->sole();
        // O MySQL guarda as chaves de um JSON ordenadas: compara-se sem ordem.
        $this->assertEquals(['module_key' => 'accompaniment', 'approved' => 2, 'skipped' => 1], (array) $bulk->properties);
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

        // Uma versão nova das condições da área já não é a aceite.
        config(['experimental_area_conditions.accompaniment.version' => 'educacao-especial-experimental-2']);
        $this->assertNull(ExperimentalAreaConditions::currentAcceptance($this->organization, $this->teacher, $this->area()));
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
        $this->actingAs($this->admin)->post('/admin/experimental-access/approve-pending', ['area' => 'accompaniment'])->assertSessionHasNoErrors();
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
        config(['experimental_area_conditions.accompaniment.version' => 'educacao-especial-experimental-2']);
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
}
