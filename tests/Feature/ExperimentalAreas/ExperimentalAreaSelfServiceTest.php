<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Actions\ExperimentalAreas\GrantExperimentalAreaAccess;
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
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaActivation;
use App\Support\ExperimentalAreas\ExperimentalAreaConditions;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * A ativação autónoma da Educação Especial e Inclusão (`self_service`): o dono da conta pessoal
 * aceita as condições em vigor e ativa a área num só passo, sem cartão, sem cobrança e sem mexer no
 * plano nem no período experimental do Pro. A aceitação e a concessão gravam-se na mesma transação.
 *
 * SÓ DADOS FICTÍCIOS. As datas são fictícias e servem só o teste.
 */
class ExperimentalAreaSelfServiceTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private const UNTIL = '2027-06-30';

    private const TODAY = '2027-01-05';

    private const REQUEST_URL = '/areas-experimentais/educacao-especial';

    private User $teacher;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse(self::TODAY.' 10:00:00', 'Europe/Lisbon'));
        $this->withoutVite();
        config([
            'lapis.experimental_areas.accompaniment' => ['activation' => ExperimentalArea::SELF_SERVICE, 'until' => self::UNTIL, 'conditions_from' => null],
            'lapis.legal.special_education_effective_from' => '2027-01-01',
        ]);

        $this->teacher = User::factory()->create(['name' => 'Professora Fictícia que Ativa']);
        $this->organization = $this->teacher->personalOrganization();

        $this->admin = User::factory()->create(['name' => 'Operadora Fictícia']);
        $this->admin->forceFill(['is_platform_admin' => true])->save();
    }

    private function area(): ExperimentalArea
    {
        return ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT);
    }

    private function open(string $activation = ExperimentalArea::SELF_SERVICE, ?string $until = self::UNTIL): void
    {
        config(['lapis.experimental_areas.accompaniment' => ['activation' => $activation, 'until' => $until, 'conditions_from' => null]]);
    }

    /** @return TestResponse<Response> */
    private function activateAs(User $user, Organization $organization, bool $accept = true, ?string $version = null, string|false|null $until = false): TestResponse
    {
        return $this->actAs($user, $organization)->post(self::REQUEST_URL.'/ativar', [
            'accept' => $accept ? '1' : '0',
            'version' => $version ?? ExperimentalAreaConditions::version($this->area()),
            'until' => $until === false ? ExperimentalAreaConditions::until($this->area(), $organization->timezone) : $until,
        ]);
    }

    private function grants(Organization $organization): int
    {
        return CapabilityGrant::query()->withoutGlobalScope('organization')->where('organization_id', $organization->getKey())->count();
    }

    private function acceptances(): int
    {
        return ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->count();
    }

    /** @param  array<string, mixed>|null  $flash */
    private function toastOf(?array $flash): ?string
    {
        return $flash['toast']['message'] ?? null;
    }

    // ================================================================= ativar

    #[Test]
    public function accepting_and_activating_is_one_step_and_one_transaction(): void
    {
        $subscriptions = OrganizationSubscription::query()->withoutGlobalScope('organization')->where('organization_id', $this->organization->id)->get()->toArray();

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.activation', ExperimentalArea::SELF_SERVICE)
                ->where('area.canRequest', true)
                ->where('area.until', '30/06/2027'));

        $response = $this->activateAs($this->teacher, $this->organization)
            ->assertSessionHasNoErrors()
            ->assertRedirect('/acompanhamento/novo');
        $this->assertSame('A área está ativa até 30/06/2027. Pode começar pelo primeiro aluno.', $this->toastOf($response->baseResponse->getSession()?->get('inertia.flash_data')));

        // A aceitação da versão em vigor, com a data e o texto, e a concessão até ao fim do último dia.
        $acceptance = ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->sole();
        $this->assertSame(ExperimentalAreaConditions::version($this->area()), $acceptance->version);
        $this->assertSame('2027-06-30', $acceptance->conditions_until);
        $this->assertTrue(ExperimentalAreaConditions::isCurrent($this->organization, $acceptance->id, $this->area()));
        $grant = $this->area()->grantsOf($this->organization)->sole();
        $this->assertSame('2027-06-30 23:59:59', $grant->expires_at->setTimezone('Europe/Lisbon')->format('Y-m-d H:i:s'));
        $this->assertSame($this->teacher->id, $grant->granted_by);

        // Sem pedido, sem tocar no plano nem no período experimental do Pro.
        $this->assertSame(0, ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->count());
        $this->assertSame($subscriptions, OrganizationSubscription::query()->withoutGlobalScope('organization')->where('organization_id', $this->organization->id)->get()->toArray());

        // Auditoria da organização: a aceitação e a ativação.
        $this->assertSame(['experimental_area.activated', 'experimental_area.conditions_accepted'], AuditEvent::query()->withoutGlobalScopes()
            ->where('event', 'like', 'experimental_area.%')->orderBy('event')->pluck('event')->all());

        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')->assertOk();
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.status', ExperimentalAreaActivation::ACTIVE)
                ->where('area.accessUntil', '30/06/2027'));
    }

    #[Test]
    public function a_double_click_keeps_one_grant_and_one_acceptance(): void
    {
        $this->activateAs($this->teacher, $this->organization)->assertRedirect('/acompanhamento/novo');
        $this->activateAs($this->teacher, $this->organization)->assertSessionHasNoErrors()->assertRedirect('/acompanhamento/novo');

        $this->assertSame(1, $this->grants($this->organization));
        $this->assertSame(1, $this->acceptances());
    }

    #[Test]
    public function the_box_the_version_and_the_date_seen_are_proved(): void
    {
        $this->activateAs($this->teacher, $this->organization, accept: false)
            ->assertSessionHasErrors(['accept' => 'Para ativar, é preciso aceitar as condições da experimentação.']);
        $this->activateAs($this->teacher, $this->organization, version: 'versao-antiga-ficticia')
            ->assertSessionHasErrors(['accept' => 'As condições mudaram entretanto. Leia a versão atual.']);
        $this->activateAs($this->teacher, $this->organization, until: '31/12/2027')
            ->assertSessionHasErrors(['accept' => 'As condições mudaram entretanto. Leia a versão atual.']);
        $this->activateAs($this->teacher, $this->organization, until: null)->assertSessionHasErrors('accept');

        $this->assertSame(0, $this->grants($this->organization));
        $this->assertSame(0, $this->acceptances());
    }

    #[Test]
    public function a_support_session_does_not_activate_on_behalf_of_the_teacher(): void
    {
        $response = $this->actAs($this->teacher, $this->organization)->withSession(['impersonator_id' => $this->admin->id])
            ->post(self::REQUEST_URL.'/ativar', ['accept' => '1', 'version' => ExperimentalAreaConditions::version($this->area()), 'until' => '30/06/2027']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(__('Não é possível realizar esta ação durante uma sessão de suporte.'), $response->exception?->getMessage());
        $this->assertSame(0, $this->grants($this->organization));
        $this->assertSame(0, $this->acceptances());
    }

    #[Test]
    public function an_institution_or_a_blocked_account_does_not_activate(): void
    {
        $head = User::factory()->create(['name' => 'Diretora Fictícia']);
        $institution = Organization::factory()->institutional()->create(['owner_id' => $head->id]);
        $institution->members()->attach($head->id, ['joined_at' => now()]);
        $this->subscribeOrganizationTo($institution, 'institutional');

        $this->actAs($head, $institution)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.status', ExperimentalAreaActivation::INSTITUTION)->where('area.canRequest', false));
        $this->activateAs($head, $institution)->assertSessionHasErrors(['area' => 'A experimentação desta área não está disponível para esta conta.']);

        // Uma conta suspensa também não.
        OrganizationSubscription::query()->withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())
            ->update(['status' => SubscriptionStatus::Suspended->value]);
        $this->activateAs($this->teacher, $this->organization)->assertSessionHasErrors('area');

        $this->assertSame(0, $this->grants($institution) + $this->grants($this->organization));
        $this->assertSame(0, $this->acceptances());
    }

    #[Test]
    public function outside_self_service_the_activation_returns_to_the_screen_and_changes_nothing(): void
    {
        $this->open(ExperimentalArea::REQUEST);
        $response = $this->activateAs($this->teacher, $this->organization)->assertRedirect(self::REQUEST_URL)->assertSessionHasNoErrors();
        $this->assertSame('A ativação deu lugar ao pedido de acesso. Leia as condições e peça o acesso.', $this->toastOf($response->baseResponse->getSession()?->get('inertia.flash_data')));

        // Sem data: a adesão está fechada; quem viu o ecrã aberto volta a ele.
        $this->open(ExperimentalArea::SELF_SERVICE, null);
        $this->activateAs($this->teacher, $this->organization)->assertRedirect(self::REQUEST_URL);

        // Depois do fim.
        $this->open();
        $this->travelTo(Carbon::parse('2027-07-01 09:00:00', 'Europe/Lisbon'));
        $response = $this->activateAs($this->teacher, $this->organization)->assertRedirect(self::REQUEST_URL);
        $this->assertSame('A experimentação terminou. A área não foi ativada.', $this->toastOf($response->baseResponse->getSession()?->get('inertia.flash_data')));

        $this->assertSame(0, $this->grants($this->organization));
        $this->assertSame(0, $this->acceptances());

        // Desligada, para quem nunca viu o ecrã nem tem história, a área não existe.
        $other = User::factory()->create(['name' => 'Outra Professora Fictícia']);
        $this->open(ExperimentalArea::OFF);
        $this->activateAs($other, $other->personalOrganization())->assertNotFound();
    }

    #[Test]
    public function the_acceptance_is_rolled_back_when_the_grant_fails(): void
    {
        $this->app->bind(GrantExperimentalAreaAccess::class, fn () => new class extends GrantExperimentalAreaAccess
        {
            public function __construct() {}

            public function handle(Organization $organization, ExperimentalArea $area, User $grantedBy): CapabilityGrant
            {
                throw new RuntimeException('Falha fictícia da concessão.');
            }
        });

        $this->withoutExceptionHandling();

        try {
            $this->activateAs($this->teacher, $this->organization);
            $this->fail('A ativação devia falhar.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Falha fictícia da concessão.', $exception->getMessage());
        }

        $this->assertSame(0, $this->acceptances());
        $this->assertSame(0, $this->grants($this->organization));
        $this->assertSame(0, AuditEvent::query()->withoutGlobalScopes()->where('event', 'like', 'experimental_area.%')->count());
    }

    #[Test]
    public function the_owner_is_not_granted_without_the_current_acceptance(): void
    {
        try {
            app(GrantExperimentalAreaAccess::class)->handle($this->organization, $this->area(), $this->teacher);
            $this->fail('Sem aceitação, a concessão pelo próprio devia ser recusada.');
        } catch (ValidationException $exception) {
            $this->assertSame(['accept' => ['Para ativar, é preciso aceitar as condições em vigor.']], $exception->errors());
        }

        $this->assertSame(0, $this->grants($this->organization));
    }

    #[Test]
    public function the_activation_has_its_own_throttle(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->activateAs($this->teacher, $this->organization, accept: false)->assertSessionHasErrors('accept');
        }

        $this->activateAs($this->teacher, $this->organization)->assertStatus(429);
        // O contador é só o da ativação: retirar e pedir têm os seus.
        $this->actAs($this->teacher, $this->organization)->delete(self::REQUEST_URL.'/pedido')->assertSessionHasErrors('request');
    }

    // ================================================================= o pendente do modo `request`

    #[Test]
    public function activating_closes_a_pending_request_even_with_changed_conditions(): void
    {
        $this->open(ExperimentalArea::REQUEST);
        $this->actAs($this->teacher, $this->organization)->post(self::REQUEST_URL.'/pedido', [
            'accept' => '1',
            'version' => ExperimentalAreaConditions::version($this->area()),
            'until' => '30/06/2027',
        ])->assertSessionHasNoErrors();
        $pending = ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->sole();
        $oldAcceptance = $pending->acceptance_id;

        // Passa a `self_service` com as condições mudadas: aprovar ficaria num beco sem saída.
        $this->open();
        config(['experimental_area_conditions.accompaniment.version' => 'versao-ficticia-nova']);
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.request.status', 'pending')
                ->where('area.needsNewAcceptance', false)
                ->where('area.canRequest', true));

        $this->activateAs($this->teacher, $this->organization)->assertSessionHasNoErrors()->assertRedirect('/acompanhamento/novo');

        $pending->refresh();
        $grant = $this->area()->grantsOf($this->organization)->sole();
        $this->assertSame(ExperimentalAccessRequestStatus::Approved, $pending->status);
        $this->assertNull($pending->pending_module_key);
        $this->assertSame($grant->id, $pending->capability_grant_id);
        $this->assertNull($pending->decided_by);
        $this->assertNotSame($oldAcceptance, $pending->acceptance_id);
        $this->assertSame('versao-ficticia-nova', ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->findOrFail($pending->acceptance_id)->version);
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'experimental_area.request_self_activated')->count());

        // O Backoffice já não o tem nos pendentes.
        $this->actingAs($this->admin)->get('/admin/experimental-access')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('requests.data', 0));
        // No histórico, fechado pela ativação do professor (não «Aprovado · —»).
        $this->actingAs($this->admin)->get('/admin/experimental-access?status=all')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('requests.data.0.status', 'approved')
                ->where('requests.data.0.closedBySelfActivation', true)
                ->where('requests.data.0.areaActivation', ExperimentalArea::SELF_SERVICE)
                ->where('requests.data.0.deciderName', null));
    }

    // ================================================================= o percurso completo

    #[Test]
    public function a_new_account_activates_and_starts_a_student_without_a_class_and_a_diary_session(): void
    {
        // O botão do site, sem sessão: criar a conta.
        $this->get('/experimentar/educacao-especial-e-inclusao')->assertRedirect(route('register'));
        $this->post(route('register.store'), [
            'name' => 'Professora Fictícia Nova',
            'email' => 'professora.ficticia.nova@example.test',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertSessionHasNoErrors();
        $teacher = User::query()->where('email', 'professora.ficticia.nova@example.test')->sole();
        $organization = $teacher->personalOrganization();

        // Sem verificar o email não se chega ao ecrã.
        $this->actAs($teacher, $organization)->get(self::REQUEST_URL)->assertRedirect(route('verification.notice'));
        $this->actingAs($teacher)->get(URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $teacher->id, 'hash' => sha1($teacher->email)]));
        $this->assertTrue($teacher->fresh()?->hasVerifiedEmail());

        // De volta ao botão do site: o ecrã, com «Ativar o acesso experimental».
        $teacher = $teacher->fresh() ?? $teacher;
        $this->actAs($teacher, $organization)->get('/experimentar/educacao-especial-e-inclusao')->assertRedirect(self::REQUEST_URL);
        $this->actAs($teacher, $organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.canRequest', true)->where('area.activation', ExperimentalArea::SELF_SERVICE));

        $this->activateAs($teacher, $organization)->assertSessionHasNoErrors()->assertRedirect('/acompanhamento/novo');
        $this->actAs($teacher, $organization)->get('/acompanhamento/novo')->assertOk();

        // O primeiro aluno, sem turma nem ano letivo.
        $this->actAs($teacher, $organization)->post('/acompanhamento', ['mode' => 'new', 'identification_kind' => 'pseudonym', 'responsibility' => 'direct_support'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $student = $this->inTenant($organization, function () {
            $accompaniment = Accompaniment::query()->sole();
            $this->assertSame(0, $accompaniment->student->enrollments()->count());
            $this->assertSame(0, SchoolClass::count());

            return $accompaniment->student;
        });

        // Uma sessão no diário, num apoio desse aluno (terça-feira, 05/01/2027).
        $activity = $this->support($teacher, $organization, ['starts_on' => '2027-01-04']);
        $this->join($organization, $activity, $student, '2027-01-04');
        $this->saveSession($teacher, $organization, $activity, '2027-01-05')->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNotNull($this->sessionOf($organization, $activity, '2027-01-05'));
    }
}
