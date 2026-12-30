<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Actions\ExperimentalAreas\GrantExperimentalAreaAccess;
use App\Models\CapabilityGrant;
use App\Models\ExperimentalAccessRequest;
use App\Models\ExperimentalAccessRequestStatus;
use App\Models\ExperimentalAreaConditionAcceptance;
use App\Models\Organization;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaActivation;
use App\Support\ExperimentalAreas\ExperimentalAreaConditions;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\ExperimentalAreas\PublicExperimentalAreas;
use App\Support\Help\HelpCenter;
use App\Support\Legal\PrivacyVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A EDUCAÇÃO ESPECIAL E INCLUSÃO SÓ ABRE COM A DATA LEGAL ALCANÇADA.
 *
 * As condições da experimentação remetem para a Política de Privacidade em vigor. Enquanto a versão
 * que descreve a área não estiver em vigor (`lapis.legal.special_education_effective_from`, lida por
 * `PrivacyVersion::describesSpecialEducation()`), a área está fechada em todas as superfícies — site
 * público, ajuda, condições, ecrã do pedido, envio do pedido, Configurações › Plano, aprovação e
 * ativação autónoma —, mesmo com o modo `request` (ou `self_service`) e uma data de fim no futuro.
 * Sem data, com uma data futura ou com uma data recusada (anterior à primeira data possível), o
 * comportamento é o de «pedidos fechados». Quem já tem história com a área continua a vê-la.
 *
 * SÓ DADOS FICTÍCIOS. As datas são fictícias e servem só o teste.
 */
class ExperimentalAreaLegalDateTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private const TODAY = '2027-01-04';

    private const UNTIL = '2027-06-30';

    private const REACHED = '2027-01-01';

    private const REQUEST_URL = '/areas-experimentais/educacao-especial';

    private const START_URL = '/experimentar/educacao-especial-e-inclusao';

    private const CONDITIONS_URL = '/condicoes-educacao-especial';

    private const ARTICLE = 'accompaniment.experimentation';

    private User $teacher;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeToday(self::TODAY);
        $this->withoutVite();
        config([
            'lapis.experimental_areas.accompaniment' => ['activation' => ExperimentalArea::REQUEST, 'until' => self::UNTIL, 'conditions_from' => null],
            'lapis.legal.special_education_effective_from' => null,
            'lapis.higher_education.self_service_enabled' => false,
            'lapis.higher_education.experimental_until' => null,
        ]);

        $this->teacher = User::factory()->create(['name' => 'Professora Fictícia da Data Legal']);
        $this->organization = $this->teacher->personalOrganization();

        $this->admin = User::factory()->create(['name' => 'Operadora Fictícia']);
        $this->admin->forceFill(['is_platform_admin' => true])->save();
    }

    private function legalDate(?string $date): void
    {
        config(['lapis.legal.special_education_effective_from' => $date]);
    }

    private function area(): ExperimentalArea
    {
        return ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT);
    }

    /** @return TestResponse<Response> */
    private function sendRequest(): TestResponse
    {
        return $this->actAs($this->teacher, $this->organization)->post(self::REQUEST_URL.'/pedido', [
            'accept' => '1',
            'version' => ExperimentalAreaConditions::version($this->area()),
            'until' => ExperimentalAreaConditions::until($this->area(), $this->organization->timezone),
        ]);
    }

    private function requests(): int
    {
        return ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->count();
    }

    private function acceptances(): int
    {
        return ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->count();
    }

    private function grants(): int
    {
        return CapabilityGrant::query()->withoutGlobalScope('organization')->where('organization_id', $this->organization->getKey())->count();
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function legalDateNotInForce(): array
    {
        return [
            'sem data' => [null],
            'data futura' => ['2027-01-05'],
            'data recusada, anterior à primeira possível' => ['2026-12-01'],
            'data ilegível' => ['04/01/2027'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function publicPages(): array
    {
        return [
            'página inicial' => ['/'],
            'funcionalidades' => ['/funcionalidades'],
            'planos' => ['/planos'],
            'página da área' => ['/funcionalidades/educacao-especial-e-inclusao'],
        ];
    }

    #[Test]
    #[DataProvider('legalDateNotInForce')]
    public function without_the_legal_date_reached_the_area_is_closed_everywhere(?string $date): void
    {
        $this->legalDate($date);

        $this->assertFalse(PrivacyVersion::describesSpecialEducation());
        $this->assertFalse($this->area()->legalTextInForce());
        $this->assertFalse($this->area()->isOpen('Europe/Lisbon'));
        $this->assertFalse(PublicExperimentalAreas::accompanimentIsOpen());
        $this->assertNull(PublicExperimentalAreas::requestScreenUrl());
        $this->assertSame([], PublicExperimentalAreas::props());

        // Site público, botão e ajuda.
        foreach (array_column(self::publicPages(), 0) as $path) {
            $this->get($path)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->missing('experimentalAreas'));
        }

        $this->get(self::START_URL)->assertNotFound();
        $this->assertNull((new HelpCenter)->find(self::ARTICLE));
        $this->assertStringNotContainsString('Pedir acesso experimental', implode("\n", (new HelpCenter)->find('account.plans')->content ?? []));

        // As condições não se publicam: remeteriam para uma Política que ainda não descreve a área.
        $this->get(self::CONDITIONS_URL)->assertNotFound();

        // O ecrã do pedido diz que os pedidos estão fechados (não é um beco sem saída) e não tem formulário.
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('experimental-areas/Request')
                ->where('area.requestWindow', 'closed')
                ->where('area.canRequest', false)
                ->where('area.conditionsAvailable', false)
                // Sem formulário, o resumo das condições não segue para a página.
                ->where('conditions', null));

        // Enviar volta ao ecrã, sem pedido nem aceitação.
        $this->sendRequest()->assertRedirect(self::REQUEST_URL)->assertSessionHasNoErrors();
        $this->assertSame('Os pedidos de acesso fecharam entretanto. O pedido não foi enviado.', session('inertia.flash_data')['toast']['message'] ?? null);
        $this->assertSame(0, $this->requests());
        $this->assertSame(0, $this->acceptances());

        // O ecrã de área indisponível diz o mesmo estado fechado.
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertForbidden()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ModuleUnavailable')
                ->where('experimentalArea.requestWindow', 'closed')
                ->where('experimentalArea.canRequest', false));

        // Sem história, Configurações › Plano não mostra uma entrada que não leva a nada.
        $this->actAs($this->teacher, $this->organization)->get('/settings/plan')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('experimentalAreas'));

        // Nem a plataforma concede pela área.
        $this->assertSame(ExperimentalAreaActivation::UNAVAILABLE, app(ExperimentalAreaActivation::class)->status($this->organization, $this->teacher, $this->area()));
        $this->expectException(ValidationException::class);

        try {
            app(GrantExperimentalAreaAccess::class)->handle($this->organization, $this->area(), $this->admin);
        } finally {
            $this->assertSame(0, $this->grants());
        }
    }

    #[Test]
    #[DataProvider('legalDateNotInForce')]
    public function self_service_without_the_legal_date_does_not_activate(?string $date): void
    {
        config(['lapis.experimental_areas.accompaniment.activation' => ExperimentalArea::SELF_SERVICE]);
        $this->legalDate($date);

        $this->assertFalse($this->area()->isOpen('Europe/Lisbon'));
        $this->assertSame(ExperimentalAreaActivation::UNAVAILABLE, app(ExperimentalAreaActivation::class)->status($this->organization, $this->teacher, $this->area()));
        $this->get(self::CONDITIONS_URL)->assertNotFound();
        $this->get(self::START_URL)->assertNotFound();

        $this->expectException(ValidationException::class);

        try {
            app(GrantExperimentalAreaAccess::class)->handle($this->organization, $this->area(), $this->teacher);
        } finally {
            $this->assertSame(0, $this->grants());
        }
    }

    #[Test]
    public function with_the_legal_date_reached_the_area_opens(): void
    {
        $this->legalDate(self::REACHED);

        $this->assertTrue(PrivacyVersion::describesSpecialEducation());
        $this->assertTrue(PublicExperimentalAreas::accompanimentIsOpen());
        $this->assertSame(self::REQUEST_URL, PublicExperimentalAreas::requestScreenUrl());

        foreach (array_column(self::publicPages(), 0) as $path) {
            $this->get($path)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
                ->where('experimentalAreas.accompaniment.activation', 'request')
                ->where('experimentalAreas.accompaniment.until', '30 de junho de 2027'));
        }

        $this->get(self::START_URL)->assertRedirect();
        $this->assertNotNull((new HelpCenter)->find(self::ARTICLE));
        $this->get(self::CONDITIONS_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('requestAccess.area', 'accompaniment'));

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.requestWindow', 'open')->where('area.canRequest', true)
                ->where('conditions.version', ExperimentalAreaConditions::version($this->area())));

        $this->sendRequest()->assertSessionHasNoErrors();
        $this->assertSame(1, $this->requests());
        $this->assertSame(1, $this->acceptances());
    }

    #[Test]
    public function a_future_legal_date_opens_the_area_only_when_it_arrives(): void
    {
        $this->legalDate('2027-01-06');

        $this->assertFalse(PublicExperimentalAreas::accompanimentIsOpen());
        $this->sendRequest()->assertRedirect(self::REQUEST_URL);
        $this->assertSame(0, $this->requests());

        $this->travelTo(Carbon::parse('2027-01-06 00:00:01', 'Europe/Lisbon'));

        $this->assertTrue(PublicExperimentalAreas::accompanimentIsOpen());
        $this->sendRequest()->assertSessionHasNoErrors();
        $this->assertSame(1, $this->requests());
    }

    /**
     * Quem já tem história com a área (um pedido, a aceitação das condições) continua a vê-la: o
     * ecrã do pedido com o pedido pendente, a cópia das condições que aceitou e a entrada em
     * Configurações › Plano. O pendente não é aprovado enquanto a área estiver fechada, e fica pendente.
     */
    #[Test]
    public function history_stays_visible_while_the_legal_date_is_not_in_force(): void
    {
        $this->legalDate(self::REACHED);
        $this->sendRequest()->assertSessionHasNoErrors();
        $pending = ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->sole();

        // A data legal é retirada (ou corrigida para o futuro): a área volta a estar fechada.
        $this->legalDate(null);

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.requestWindow', 'closed')
                ->where('area.request.status', 'pending')
                ->where('area.canRequest', false)
                ->where('area.conditionsAvailable', true)
                // Quem tem história lê as condições que aceitou na página delas, não no resumo.
                ->where('conditions', null));

        $this->actingAs($this->teacher)->get(self::CONDITIONS_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('document.accepted_copy', true)->where('requestAccess', null));

        $this->actAs($this->teacher, $this->organization)->get('/settings/plan')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('experimentalAreas.0.requestWindow', 'closed')
                ->where('experimentalAreas.0.request.status', 'pending'));

        $this->actingAs($this->admin)->post("/admin/experimental-access/{$pending->ulid}/approve")->assertSessionHasErrors('area');
        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $pending->fresh()?->status);
        $this->assertSame(0, $this->grants());
    }

    /** Uma concessão em vigor continua a abrir a área, mesmo que a data legal seja retirada depois. */
    #[Test]
    public function a_grant_in_force_keeps_the_area_available(): void
    {
        $this->legalDate(self::REACHED);
        app(GrantExperimentalAreaAccess::class)->handle($this->organization, $this->area(), $this->admin);
        $this->legalDate(null);
        app(Entitlements::class)->flush();

        $this->assertSame(ExperimentalAreaActivation::ACTIVE, app(ExperimentalAreaActivation::class)->status($this->organization, $this->teacher, $this->area()));
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.status', ExperimentalAreaActivation::ACTIVE));
    }

    /**
     * O backoffice não anuncia «Pedidos abertos» com o modo `request` e sem a versão legal em vigor:
     * o resumo da área recebe que o texto legal ainda não vigora e diz que a área está fechada.
     */
    #[Test]
    #[DataProvider('legalDateNotInForce')]
    public function the_backoffice_shows_the_area_closed_without_the_legal_text(?string $date): void
    {
        $this->legalDate($date);

        $this->actingAs($this->admin)->get('/admin/experimental-access')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('admin/ExperimentalAccess')
                ->where('areas.0.key', ExperimentalAreas::ACCOMPANIMENT)
                ->where('areas.0.activation', ExperimentalArea::REQUEST)
                ->where('areas.0.isOpen', false)
                ->where('areas.0.closedReason', 'legal_text'));

        $this->legalDate(self::REACHED);

        $this->actingAs($this->admin)->get('/admin/experimental-access')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('areas.0.isOpen', true)->where('areas.0.closedReason', null));
    }

    /**
     * O resumo segue a abertura real: com o modo ligado e a data legal em vigor, mas sem data de fim
     * ou com ela passada, a área está fechada e diz porquê. Um pendente não leva «Aprovar».
     */
    #[Test]
    public function the_backoffice_follows_the_real_opening_without_an_end_date_or_after_it(): void
    {
        $this->legalDate(self::REACHED);
        $this->sendRequest()->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get('/admin/experimental-access')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('areas.0.isOpen', true)->where('requests.data.0.canApprove', true));

        config(['lapis.experimental_areas.accompaniment.until' => null]);

        $this->actingAs($this->admin)->get('/admin/experimental-access')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('areas.0.isOpen', false)
                ->where('areas.0.closedReason', 'no_end_date')
                ->where('requests.data.0.canApprove', false));

        config(['lapis.experimental_areas.accompaniment.until' => '2027-01-02']);

        $this->actingAs($this->admin)->get('/admin/experimental-access')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('areas.0.isOpen', false)
                ->where('areas.0.closedReason', 'ended')
                ->where('requests.data.0.canApprove', false));
    }

    /**
     * Uma concessão manual de `accompaniment` (piloto, formação), sem o motivo reservado da área
     * experimental, não depende da data legal: a área abre na mesma. A data legal fecha só a
     * experimentação, não as outras vias de acesso.
     */
    #[Test]
    public function a_manual_grant_without_the_reserved_reason_still_opens_the_area_without_the_legal_date(): void
    {
        $this->legalDate(null);

        $this->actingAs($this->admin)->post("/admin/accounts/{$this->organization->ulid}/capability-grants", [
            'module_keys' => [ExperimentalAreas::ACCOMPANIMENT],
            'reason' => 'Piloto fictício com colaboradores',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $grant = CapabilityGrant::query()->withoutGlobalScope('organization')->where('organization_id', $this->organization->getKey())->sole();
        $this->assertNotSame($this->area()->grantReason(), $grant->reason);
        $this->assertFalse($this->area()->legalTextInForce());

        app(Entitlements::class)->flush();
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertOk();
    }
}
