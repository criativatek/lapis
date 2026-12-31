<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Actions\ExperimentalAreas\ActivateExperimentalArea;
use App\Actions\ExperimentalAreas\DecideExperimentalAccessRequest;
use App\Models\AuditEvent;
use App\Models\CapabilityGrant;
use App\Models\ExperimentalAccessRequest;
use App\Models\ExperimentalAccessRequestStatus;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaActivation;
use App\Support\ExperimentalAreas\ExperimentalAreaConditions;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Accompaniment\Concerns\BuildsSupportFixtures;
use Tests\TestCase;

/**
 * Uma restrição da administração não se ultrapassa ativando a área pelo próprio (`self_service`):
 * um pedido RECUSADO pela plataforma (e por levantar), uma concessão do módulo revogada, uma exceção
 * que desliga o módulo, uma conta suspensa. O professor vê «A ativação desta área não está disponível
 * para esta conta. Se pensa que é um engano, contacte o suporte.»; a administração levanta a recusa
 * no Backoffice («Levantar a recusa») ou aprovando um pedido posterior.
 *
 * SÓ DADOS FICTÍCIOS. As datas são fictícias e servem só o teste.
 */
class ExperimentalAreaAdministrativeRestrictionTest extends TestCase
{
    use BuildsSupportFixtures;
    use RefreshDatabase;

    private const REQUEST_URL = '/areas-experimentais/educacao-especial';

    private const RESTRICTED = 'A ativação desta área não está disponível para esta conta. Se pensa que é um engano, contacte o suporte.';

    private User $teacher;

    private Organization $organization;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2027-01-01 10:00:00', 'Europe/Lisbon'));
        $this->withoutVite();
        config(['lapis.legal.special_education_effective_from' => '2027-01-01']);
        $this->mode(ExperimentalArea::SELF_SERVICE);

        $this->teacher = User::factory()->create(['name' => 'Professora Fictícia Recusada']);
        $this->organization = $this->teacher->personalOrganization();

        $this->admin = User::factory()->create(['name' => 'Operadora Fictícia']);
        $this->admin->forceFill(['is_platform_admin' => true])->save();
    }

    private function mode(string $activation): void
    {
        config(['lapis.experimental_areas.accompaniment' => ['activation' => $activation, 'until' => '2027-08-31', 'conditions_from' => '2027-01-01']]);
    }

    private function area(): ExperimentalArea
    {
        return ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT);
    }

    /** @return TestResponse<Response> */
    private function activate(): TestResponse
    {
        return $this->actAs($this->teacher, $this->organization)->post(self::REQUEST_URL.'/ativar', [
            'accept' => '1',
            'version' => ExperimentalAreaConditions::version($this->area()),
            'until' => '31/08/2027',
        ]);
    }

    /** @return TestResponse<Response> */
    private function requestAccess(): TestResponse
    {
        return $this->actAs($this->teacher, $this->organization)->post(self::REQUEST_URL.'/pedido', [
            'accept' => '1',
            'version' => ExperimentalAreaConditions::version($this->area()),
            'until' => '31/08/2027',
        ]);
    }

    /** Um pedido feito em `request` e recusado pela plataforma; a área passa depois a `self_service`. */
    private function declinedRequest(): ExperimentalAccessRequest
    {
        $this->mode(ExperimentalArea::REQUEST);
        $this->requestAccess()->assertSessionHasNoErrors();
        $request = $this->latest();
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/decline")->assertSessionHasNoErrors();
        $this->mode(ExperimentalArea::SELF_SERVICE);

        return $request->refresh();
    }

    private function latest(): ExperimentalAccessRequest
    {
        return ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->where('organization_id', $this->organization->id)->latest('id')->firstOrFail();
    }

    private function grants(): int
    {
        return CapabilityGrant::query()->withoutGlobalScope('organization')->where('organization_id', $this->organization->id)->count();
    }

    private function assertRestricted(): void
    {
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.status', ExperimentalAreaActivation::UNAVAILABLE)
                ->where('area.restricted', true)
                ->where('area.canRequest', false));
        $this->activate()->assertSessionHasErrors(['area' => self::RESTRICTED]);
    }

    // ================================================================= a recusa

    #[Test]
    public function a_declined_request_blocks_the_self_activation_until_the_platform_lifts_it(): void
    {
        $request = $this->declinedRequest();

        $this->assertRestricted();
        $this->assertSame(0, $this->grants());
        // Configurações › Plano e o ecrã de área indisponível dizem o mesmo.
        $this->actAs($this->teacher, $this->organization)->get('/settings/plan')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('experimentalAreas.0.restricted', true));
        $this->actAs($this->teacher, $this->organization)->get('/acompanhamento')
            ->assertInertia(fn (AssertableInertia $page) => $page->component('ModuleUnavailable')
                ->where('experimentalArea.restricted', true)
                ->where('experimentalArea.canRequest', false));

        // O Backoffice mostra a recusa por levantar e levanta-a.
        $this->actingAs($this->admin)->get('/admin/experimental-access?status=all')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('requests.data.0.canLiftDecline', true)->where('requests.data.0.declineLiftedAt', null));
        // Sem o número que o ecrã mostrou, não se levanta.
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/lift-decline")->assertSessionHasErrors('expected');
        $this->assertNull($request->refresh()->decline_lifted_at);
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/lift-decline", ['expected' => 1])->assertSessionHasNoErrors();

        // O pedido continua recusado; ficam a data e quem levantou, e a auditoria só com ids.
        $request->refresh();
        $this->assertSame(ExperimentalAccessRequestStatus::Declined, $request->status);
        $this->assertNotNull($request->decline_lifted_at);
        $this->assertSame($this->admin->id, $request->decline_lifted_by);
        $audit = AuditEvent::query()->withoutGlobalScopes()->where('event', 'experimental_area.request_decline_lifted')->sole();
        $this->assertSame($request->id, $audit->properties['experimental_access_request_id'] ?? null);
        $this->actingAs($this->admin)->get('/admin/experimental-access?status=all')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('requests.data.0.canLiftDecline', false)
                ->where('requests.data.0.declineLifterName', 'Operadora Fictícia'));

        // Levantada uma vez; não há segunda.
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/lift-decline", ['expected' => 1])->assertSessionHasErrors('request');

        // O professor volta a poder ativar, aceitando as condições em vigor.
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.restricted', false)->where('area.canRequest', true));
        $this->activate()->assertSessionHasNoErrors()->assertRedirect('/acompanhamento/novo');
        $this->assertSame(1, $this->grants());
    }

    #[Test]
    public function with_several_refusals_lifting_one_lifts_them_all_and_the_backoffice_says_so(): void
    {
        $first = $this->declinedRequest();
        $this->mode(ExperimentalArea::REQUEST);
        $this->requestAccess()->assertSessionHasNoErrors();
        $second = $this->latest();
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$second->ulid}/decline")->assertSessionHasNoErrors();
        $this->mode(ExperimentalArea::SELF_SERVICE);
        $this->assertRestricted();

        $this->actingAs($this->admin)->get('/admin/experimental-access?status=all')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('requests.data.0.ulid', $second->ulid)
                ->where('requests.data.0.declinesToLift', 2)
                ->where('requests.data.1.declinesToLift', 2));

        // O número visto tem de ser o do servidor: com outro, nada se levanta.
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$second->ulid}/lift-decline", ['expected' => 1])->assertSessionHasErrors('request');
        $this->assertNull($second->refresh()->decline_lifted_at);

        $response = $this->actingAs($this->admin)->post("/admin/experimental-access/{$second->ulid}/lift-decline", ['expected' => 2])->assertSessionHasNoErrors();
        $this->assertSame('2 recusas levantadas. O professor pode voltar a aderir à área, aceitando as condições em vigor.', $response->baseResponse->getSession()?->get('inertia.flash_data')['toast']['message'] ?? null);
        $this->assertNotNull($first->refresh()->decline_lifted_at);
        $this->assertNotNull($second->refresh()->decline_lifted_at);
        $this->assertSame(2, AuditEvent::query()->withoutGlobalScopes()->where('event', 'experimental_area.request_decline_lifted')->count());

        $this->activate()->assertSessionHasNoErrors()->assertRedirect('/acompanhamento/novo');
    }

    #[Test]
    public function withdrawing_or_a_closing_without_decision_is_not_a_restriction(): void
    {
        $this->mode(ExperimentalArea::REQUEST);
        $this->requestAccess()->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->latest()->ulid.'/cancel')->assertSessionHasNoErrors();
        $this->requestAccess()->assertSessionHasNoErrors();
        $this->actAs($this->teacher, $this->organization)->delete(self::REQUEST_URL.'/pedido')->assertSessionHasNoErrors();
        $this->mode(ExperimentalArea::SELF_SERVICE);

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.restricted', false)->where('area.canRequest', true));
        $this->activate()->assertSessionHasNoErrors()->assertRedirect('/acompanhamento/novo');
    }

    #[Test]
    public function a_new_request_after_the_refusal_does_not_lift_it_but_its_approval_does(): void
    {
        $this->declinedRequest();

        // Em `request` o professor pode voltar a pedir; o pendente novo não levanta a recusa.
        $this->mode(ExperimentalArea::REQUEST);
        $this->requestAccess()->assertSessionHasNoErrors();
        $pending = $this->latest();
        $this->mode(ExperimentalArea::SELF_SERVICE);
        $this->assertRestricted();

        // Retirá-lo também não.
        $this->actAs($this->teacher, $this->organization)->delete(self::REQUEST_URL.'/pedido')->assertSessionHasNoErrors();
        $this->assertRestricted();

        // Um pedido novo que a plataforma APROVA levanta-a (a aprovação não é impedida pela recusa).
        $this->mode(ExperimentalArea::REQUEST);
        $this->requestAccess()->assertSessionHasNoErrors();
        $this->mode(ExperimentalArea::SELF_SERVICE);
        $this->assertNotSame($pending->id, $this->latest()->id);
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->latest()->ulid.'/approve')->assertSessionHasNoErrors();
        $this->assertSame(1, $this->grants());
        $this->assertSame(ExperimentalAreaActivation::ACTIVE, app(ExperimentalAreaActivation::class)->status($this->organization, $this->teacher, $this->area()));
    }

    #[Test]
    public function in_request_mode_a_refusal_still_lets_the_teacher_ask_again(): void
    {
        $this->declinedRequest();
        $this->mode(ExperimentalArea::REQUEST);

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.restricted', false)->where('area.canRequest', true));
    }

    #[Test]
    public function the_platform_cannot_lift_a_refusal_of_its_own_account_nor_during_a_support_session(): void
    {
        $request = $this->declinedRequest();

        $this->organization->forceFill(['owner_id' => $this->admin->id])->save();
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/lift-decline", ['expected' => 1])->assertSessionHasErrors('request');
        $this->organization->forceFill(['owner_id' => $this->teacher->id])->save();

        $this->actingAs($this->admin)->withSession(['impersonator_id' => $this->admin->id])
            ->post("/admin/experimental-access/{$request->ulid}/lift-decline", ['expected' => 1])->assertForbidden();

        // Quem não administra a plataforma não chega lá.
        $this->actingAs($this->teacher)->post("/admin/experimental-access/{$request->ulid}/lift-decline", ['expected' => 1])->assertForbidden();
        $this->assertNull($request->refresh()->decline_lifted_at);
    }

    #[Test]
    public function only_a_declined_request_takes_a_lift_and_nothing_else_changes_in_a_decided_one(): void
    {
        $request = $this->declinedRequest();

        try {
            $request->forceFill(['status' => ExperimentalAccessRequestStatus::Approved, 'decline_lifted_at' => now()])->save();
            $this->fail('Um pedido decidido não muda de estado.');
        } catch (LogicException) {
            $request->refresh();
        }

        $this->assertSame(ExperimentalAccessRequestStatus::Declined, $request->status);
        $this->assertNull($request->decline_lifted_at);

        // Um pendente não recebe «levantar».
        $this->mode(ExperimentalArea::REQUEST);
        $other = User::factory()->create(['name' => 'Outra Professora Fictícia']);
        $this->actAs($other, $other->personalOrganization())->post(self::REQUEST_URL.'/pedido', [
            'accept' => '1', 'version' => ExperimentalAreaConditions::version($this->area()), 'until' => '31/08/2027',
        ])->assertSessionHasNoErrors();
        $otherRequest = ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->where('organization_id', $other->personalOrganization()->id)->sole();
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$otherRequest->ulid}/lift-decline", ['expected' => 1])->assertSessionHasErrors('request');
    }

    // ================================================================= concorrência

    #[Test]
    public function a_refusal_recorded_first_is_seen_by_the_activation_that_follows(): void
    {
        // O pendente do modo `request` ainda está por decidir quando a área passa a `self_service`.
        $this->mode(ExperimentalArea::REQUEST);
        $this->requestAccess()->assertSessionHasNoErrors();
        $pending = $this->latest();
        $this->mode(ExperimentalArea::SELF_SERVICE);

        // A recusa grava-se primeiro (a mesma ordem de bloqueio: organização, depois o pedido)…
        app(DecideExperimentalAccessRequest::class)->decline($pending, $this->admin);

        // … e a ativação, que só lê depois de bloquear a organização, já a vê.
        $this->activate()->assertSessionHasErrors(['area' => self::RESTRICTED]);
        $this->assertSame(0, $this->grants());
        $this->assertSame(ExperimentalAccessRequestStatus::Declined, $pending->refresh()->status);
    }

    #[Test]
    public function an_activation_recorded_first_leaves_nothing_to_decline(): void
    {
        $this->mode(ExperimentalArea::REQUEST);
        $this->requestAccess()->assertSessionHasNoErrors();
        $pending = $this->latest();
        $this->mode(ExperimentalArea::SELF_SERVICE);

        $this->activate()->assertSessionHasNoErrors();

        // A recusa que chega depois encontra o pedido já fechado pela ativação, e não desfaz nada.
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$pending->ulid}/decline")
            ->assertSessionHasErrors(['request' => 'Este pedido já foi decidido ou retirado pelo professor.']);
        $this->assertSame(ExperimentalAccessRequestStatus::Approved, $pending->refresh()->status);
        $this->assertSame(1, $this->grants());
    }

    #[Test]
    public function the_activation_locks_the_organization_before_reading_the_requests(): void
    {
        $this->declinedRequest();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        try {
            app(ActivateExperimentalArea::class)->handle($this->organization, $this->teacher, $this->area());
            $this->fail('A ativação devia ser recusada.');
        } catch (ValidationException) {
        }

        $lock = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'from "organizations"') || str_contains($sql, 'from `organizations`'));
        $requests = collect($queries)->search(fn (string $sql): bool => str_contains($sql, 'experimental_access_requests'));
        $this->assertIsInt($lock);
        $this->assertIsInt($requests);
        $this->assertLessThan($requests, $lock, 'O bloqueio da organização vem antes da leitura dos pedidos.');

        if (DB::connection()->getDriverName() === 'mysql') {
            $this->assertStringContainsString('for update', $queries[$lock]);
        }
    }

    // ================================================================= as outras restrições

    #[Test]
    public function a_revoked_grant_a_blocking_exception_or_a_suspended_account_are_restrictions_too(): void
    {
        // Revogada.
        $this->activate()->assertSessionHasNoErrors();
        $grant = $this->area()->grantsOf($this->organization)->sole();
        $grant->forceFill(['revoked_at' => now()])->save();
        $this->assertRestricted();

        // Exceção que desliga o módulo (noutra conta, para não somar à revogação).
        $other = User::factory()->create(['name' => 'Professora Fictícia Bloqueada']);
        $otherOrganization = $other->personalOrganization();
        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $otherOrganization->id,
            'module_id' => Module::where('key', 'accompaniment')->firstOrFail()->id,
            'enabled' => false,
            'reason' => 'Bloqueio fictício.',
        ]);
        $this->assertSame(ExperimentalAreaActivation::RESTRICTED_DISABLED, ExperimentalAreaActivation::restriction($otherOrganization, $this->area()));

        // Conta suspensa.
        $third = User::factory()->create(['name' => 'Professora Fictícia Suspensa']);
        OrganizationSubscription::query()->withoutGlobalScope('organization')->where('organization_id', $third->personalOrganization()->id)
            ->update(['status' => SubscriptionStatus::Suspended->value]);
        $this->assertSame(ExperimentalAreaActivation::RESTRICTED_ACCOUNT, ExperimentalAreaActivation::restriction($third->personalOrganization(), $this->area()));
        $this->actAs($third, $third->personalOrganization())->post(self::REQUEST_URL.'/ativar', [
            'accept' => '1', 'version' => ExperimentalAreaConditions::version($this->area()), 'until' => '31/08/2027',
        ])->assertSessionHasErrors(['area' => self::RESTRICTED]);
    }

    #[Test]
    public function an_institution_is_not_a_platform_restriction(): void
    {
        $head = User::factory()->create(['name' => 'Diretora Fictícia']);
        $institution = Organization::factory()->institutional()->create(['owner_id' => $head->id]);
        $institution->members()->attach($head->id, ['joined_at' => now()]);
        $this->subscribeOrganizationTo($institution, 'institutional');

        $this->assertNull(ExperimentalAreaActivation::restriction($institution, $this->area()));
        $this->actAs($head, $institution)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.status', ExperimentalAreaActivation::INSTITUTION)->where('area.restricted', false));
    }
}
