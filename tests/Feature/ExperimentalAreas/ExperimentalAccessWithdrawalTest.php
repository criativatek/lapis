<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Models\AuditEvent;
use App\Models\ExperimentalAccessRequest;
use App\Models\ExperimentalAccessRequestStatus;
use App\Models\ExperimentalAreaConditionAcceptance;
use App\Models\Organization;
use App\Models\User;
use App\Support\ExperimentalAreas\ExperimentalArea;
use App\Support\ExperimentalAreas\ExperimentalAreaActivation;
use App\Support\ExperimentalAreas\ExperimentalAreaConditions;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * O professor retira o PRÓPRIO pedido de acesso experimental enquanto está pendente (Educação
 * Especial e Inclusão), e o que o Backoffice e o ecrã do pedido dizem depois — incluindo a resposta a
 * um pedido nas combinações raras (acesso por outra via, concessão terminada) e as notas do Backoffice
 * com a área fechada.
 *
 * SÓ DADOS FICTÍCIOS. As datas são fictícias e servem só o teste.
 */
class ExperimentalAccessWithdrawalTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private const UNTIL = '2027-06-30';

    private const TODAY = '2027-01-04';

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
            'lapis.experimental_areas.accompaniment' => ['activation' => ExperimentalArea::REQUEST, 'until' => self::UNTIL, 'conditions_from' => null],
            'lapis.legal.special_education_effective_from' => '2027-01-01',
        ]);

        $this->teacher = User::factory()->create(['name' => 'Professora Fictícia que Retira']);
        $this->organization = $this->teacher->personalOrganization();

        $this->admin = User::factory()->create(['name' => 'Operadora Fictícia']);
        $this->admin->forceFill(['is_platform_admin' => true])->save();
    }

    private function area(): ExperimentalArea
    {
        return ExperimentalAreas::for(ExperimentalAreas::ACCOMPANIMENT);
    }

    private function open(string $activation = ExperimentalArea::REQUEST, ?string $until = self::UNTIL): void
    {
        config(['lapis.experimental_areas.accompaniment' => ['activation' => $activation, 'until' => $until, 'conditions_from' => null]]);
    }

    /** @return TestResponse<Response> */
    private function requestAs(User $user, Organization $organization): TestResponse
    {
        return $this->actAs($user, $organization)->post(self::REQUEST_URL.'/pedido', [
            'accept' => '1',
            'version' => ExperimentalAreaConditions::version($this->area()),
            'until' => ExperimentalAreaConditions::until($this->area(), $organization->timezone),
        ]);
    }

    /** @return TestResponse<Response> */
    private function withdrawAs(User $user, Organization $organization): TestResponse
    {
        return $this->actAs($user, $organization)->delete(self::REQUEST_URL.'/pedido');
    }

    private function latestOf(Organization $organization): ExperimentalAccessRequest
    {
        return ExperimentalAccessRequest::query()->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())->latest('id')->firstOrFail();
    }

    private function requests(Organization $organization): int
    {
        return ExperimentalAccessRequest::query()->withoutGlobalScope('organization')->where('organization_id', $organization->getKey())->count();
    }

    /** @param  array<string, mixed>|null  $flash */
    private function toastOf(?array $flash): ?string
    {
        return $flash['toast']['message'] ?? null;
    }

    // ================================================================= retirar

    #[Test]
    public function the_teacher_withdraws_their_own_pending_request_and_can_ask_again(): void
    {
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $request = $this->latestOf($this->organization);
        $acceptanceId = $request->acceptance_id;

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.canWithdraw', true)->where('area.canRequest', false));

        $response = $this->withdrawAs($this->teacher, $this->organization)
            ->assertRedirect(self::REQUEST_URL)->assertSessionHasNoErrors();
        $this->assertSame('Pedido retirado. Pode voltar a pedir quando quiser.', $this->toastOf($response->baseResponse->getSession()?->get('inertia.flash_data')));

        $request->refresh();
        $this->assertSame(ExperimentalAccessRequestStatus::Withdrawn, $request->status);
        $this->assertNull($request->pending_module_key);
        $this->assertNull($request->decided_by);
        $this->assertNotNull($request->decided_at);
        $this->assertNull($request->capability_grant_id);
        // A aceitação que acompanhava o pedido fica como estava.
        $this->assertSame($acceptanceId, $request->acceptance_id);
        $this->assertSame(1, ExperimentalAreaConditionAcceptance::query()->withoutGlobalScope('organization')->count());

        // Auditoria da organização, só com ids.
        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'experimental_area.request_withdrawn')->sole();
        $this->assertSame($this->organization->getKey(), $event->organization_id);
        $this->assertSame(['experimental_access_request_id', 'module_key', 'organization_id'], collect((array) $event->properties)->keys()->sort()->values()->all());

        // O ecrã diz que o retirou e deixa voltar a pedir.
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.request.status', 'withdrawn')
                ->where('area.request.statusLabel', 'Retirado pelo professor')
                ->where('area.canWithdraw', false)
                ->where('area.canRequest', true)
                ->whereNot('conditions', null));

        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->assertSame(2, $this->requests($this->organization));
        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $this->latestOf($this->organization)->status);
        $this->assertSame(ExperimentalAccessRequestStatus::Withdrawn, $request->fresh()?->status);
    }

    #[Test]
    public function from_the_plan_settings_it_returns_to_the_plan_settings(): void
    {
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        $this->actAs($this->teacher, $this->organization)->get('/settings/plan')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('experimentalAreas.0.canWithdraw', true));
        $this->actAs($this->teacher, $this->organization)->from('/settings/plan')->delete(self::REQUEST_URL.'/pedido')
            ->assertRedirect('/settings/plan');
        $this->assertSame(ExperimentalAccessRequestStatus::Withdrawn, $this->latestOf($this->organization)->status);
        $this->actAs($this->teacher, $this->organization)->get('/settings/plan')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('experimentalAreas.0.canWithdraw', false)
                ->where('experimentalAreas.0.request.status', 'withdrawn'));
    }

    #[Test]
    public function only_a_pending_request_and_only_by_who_made_it(): void
    {
        // Sem pedido, nada a retirar.
        $this->withdrawAs($this->teacher, $this->organization)->assertSessionHasErrors(['request' => 'Não há nenhum pedido pendente seu para retirar. O estado atual está nesta página.']);

        // Um pedido decidido não se retira.
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $request = $this->latestOf($this->organization);
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/decline")->assertSessionHasNoErrors();
        $this->withdrawAs($this->teacher, $this->organization)->assertSessionHasErrors('request');
        $this->assertSame(ExperimentalAccessRequestStatus::Declined, $request->fresh()?->status);

        // Um pendente feito por outra pessoa (fictício: o autor mudou) não se retira, nem se oferece.
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $pending = $this->latestOf($this->organization);
        $author = User::factory()->create(['name' => 'Outra Pessoa Fictícia']);
        DB::table('experimental_access_requests')->where('id', $pending->id)->update(['user_id' => $author->id]);
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.canWithdraw', false));
        $this->withdrawAs($this->teacher, $this->organization)->assertSessionHasErrors('request');
        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $pending->fresh()?->status);
    }

    #[Test]
    public function one_organization_withdrawing_changes_nothing_for_another(): void
    {
        $other = User::factory()->create(['name' => 'Outra Professora Fictícia']);
        $otherOrganization = $other->personalOrganization();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->requestAs($other, $otherOrganization)->assertSessionHasNoErrors();

        $this->withdrawAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        $this->assertSame(ExperimentalAccessRequestStatus::Withdrawn, $this->latestOf($this->organization)->status);
        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $this->latestOf($otherOrganization)->status);
        // A outra conta, sem pedido seu na organização da primeira, não retira nada lá.
        $this->withdrawAs($other, $otherOrganization)->assertSessionHasNoErrors();
        $this->withdrawAs($other, $otherOrganization)->assertSessionHasErrors('request');
    }

    #[Test]
    public function a_support_session_does_not_withdraw_on_behalf_of_the_teacher(): void
    {
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        $response = $this->actAs($this->teacher, $this->organization)->withSession(['impersonator_id' => $this->admin->id])
            ->delete(self::REQUEST_URL.'/pedido');

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(__('Não é possível realizar esta ação durante uma sessão de suporte.'), $response->exception?->getMessage());
        $this->assertSame(ExperimentalAccessRequestStatus::Pending, $this->latestOf($this->organization)->status);
    }

    #[Test]
    public function it_works_with_the_requests_closed_and_after_the_end_without_inviting_to_ask_again(): void
    {
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->open(ExperimentalArea::OFF);

        $response = $this->withdrawAs($this->teacher, $this->organization)->assertRedirect(self::REQUEST_URL)->assertSessionHasNoErrors();
        $this->assertSame('Pedido retirado.', $this->toastOf($response->baseResponse->getSession()?->get('inertia.flash_data')));
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.request.status', 'withdrawn')->where('area.canRequest', false));

        // Depois do fim, também.
        $this->open();
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->travelTo(Carbon::parse('2027-07-01 09:00:00', 'Europe/Lisbon'));
        $this->withdrawAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->assertSame(ExperimentalAccessRequestStatus::Withdrawn, $this->latestOf($this->organization)->status);
    }

    #[Test]
    public function the_withdrawal_has_its_own_throttle(): void
    {
        foreach (range(1, 10) as $attempt) {
            $this->withdrawAs($this->teacher, $this->organization)->assertSessionHasErrors('request');
        }

        $this->withdrawAs($this->teacher, $this->organization)->assertStatus(429);
        // O contador é só o da retirada: pedir continua a funcionar.
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->requests($this->organization));
    }

    #[Test]
    public function the_backoffice_takes_it_out_of_the_pending_and_shows_it_as_withdrawn(): void
    {
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $request = $this->latestOf($this->organization);
        $this->withdrawAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get('/admin/experimental-access')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('requests.data', 0)->where('areas.0.pending', 0));
        $this->actingAs($this->admin)->get('/admin/experimental-access?status=all')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('requests.data.0.status', 'withdrawn')
                ->where('requests.data.0.statusLabel', 'Retirado pelo professor')
                ->where('requests.data.0.canApprove', false)
                ->where('requests.data.0.deciderName', null));
        $this->actingAs($this->admin)->get('/admin/experimental-access?status=withdrawn')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('requests.data', 1)
                ->where('statuses', fn ($statuses): bool => collect($statuses)->contains(fn (array $status): bool => $status['value'] === 'withdrawn')));

        // Já não se decide.
        $this->actingAs($this->admin)->post("/admin/experimental-access/{$request->ulid}/approve")
            ->assertSessionHasErrors(['request' => 'Este pedido já foi decidido ou retirado pelo professor.']);
        $this->assertSame(ExperimentalAccessRequestStatus::Withdrawn, $request->fresh()?->status);
    }

    #[Test]
    public function the_migration_reverts_only_without_withdrawn_requests(): void
    {
        $migration = require database_path('migrations/2027_03_22_000100_allow_withdrawn_experimental_access_requests.php');
        $migration->down();
        $migration->up();

        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->withdrawAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        try {
            $migration->down();
            $this->fail('A migração devia recusar reverter com pedidos retirados.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('withdrawn', $exception->getMessage());
        }
    }

    // ================================================================= a resposta nunca se perde

    #[Test]
    public function a_declined_request_with_access_by_another_way_keeps_the_answer(): void
    {
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->latestOf($this->organization)->ulid.'/decline')->assertSessionHasNoErrors();
        $this->grantAccompaniment($this->organization);

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.otherAccess', true)
                ->where('area.request.status', 'declined'));
        $this->actAs($this->teacher, $this->organization)->get('/settings/plan')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('experimentalAreas.0.otherAccess', true)
                ->where('experimentalAreas.0.request.status', 'declined'));
    }

    #[Test]
    public function an_ended_grant_still_carries_the_answer_to_a_later_request(): void
    {
        // Aprovado até 30/06; a área reabre até 31/07; um pedido novo é recusado; depois desliga-se.
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->latestOf($this->organization)->ulid.'/approve')->assertSessionHasNoErrors();
        $this->travelTo(Carbon::parse('2027-07-01 09:00:00', 'Europe/Lisbon'));
        $this->open(until: '2027-07-31');
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->latestOf($this->organization)->ulid.'/decline')->assertSessionHasNoErrors();
        $this->open(ExperimentalArea::OFF, '2027-07-31');

        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('area.status', ExperimentalAreaActivation::ENDED)
                ->where('area.request.status', 'declined')
                ->where('area.request.createdAt', '01/07/2027'));
    }

    // ================================================================= adesão

    #[Test]
    public function the_request_screen_says_whether_two_factor_is_on_without_requiring_it(): void
    {
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('twoFactorEnabled', false)->where('area.canRequest', true));
        // Sem dois fatores, pede-se na mesma.
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        $this->teacher->forceFill(['two_factor_secret' => encrypt('segredo-ficticio'), 'two_factor_confirmed_at' => now()])->save();
        $this->actAs($this->teacher, $this->organization)->get(self::REQUEST_URL)
            ->assertInertia(fn (AssertableInertia $page) => $page->where('twoFactorEnabled', true));
    }

    // ================================================================= Backoffice

    #[Test]
    public function the_backoffice_says_ended_even_with_the_area_off(): void
    {
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->open(ExperimentalArea::OFF);
        $this->actingAs($this->admin)->get('/admin/experimental-access')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('areas.0.closedReason', null)->where('areas.0.isOpen', false));

        $this->travelTo(Carbon::parse('2027-07-01 09:00:00', 'Europe/Lisbon'));
        $this->actingAs($this->admin)->get('/admin/experimental-access')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('areas.0.closedReason', 'ended')
                ->where('areas.0.activation', ExperimentalArea::OFF)
                ->where('requests.data.0.canApprove', false));
    }

    #[Test]
    public function the_backoffice_hides_approve_when_the_server_would_refuse_and_says_why(): void
    {
        // A conta do próprio operador.
        $adminOrganization = $this->admin->personalOrganization();
        $this->requestAs($this->admin, $adminOrganization)->assertSessionHasNoErrors();
        // Um pedido normal.
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get('/admin/experimental-access')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('requests.data.0.organizationUlid', $this->organization->ulid)
                ->where('requests.data.0.canApprove', true)
                ->where('requests.data.0.approvalBlock', null)
                ->where('requests.data.1.organizationUlid', $adminOrganization->ulid)
                ->where('requests.data.1.canApprove', false)
                ->where('requests.data.1.approvalBlock', 'own_account'));

        // As condições mudaram desde o pedido.
        config(['experimental_area_conditions.accompaniment.version' => 'versao-ficticia-nova']);
        $this->actingAs($this->admin)->get('/admin/experimental-access')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('requests.data.0.canApprove', false)
                ->where('requests.data.0.approvalBlock', 'conditions_changed'));

        // Com a área fechada, a razão é essa (a nota do resumo), não as condições.
        $this->open(ExperimentalArea::OFF);
        $this->actingAs($this->admin)->get('/admin/experimental-access')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('requests.data.0.canApprove', false)
                ->where('requests.data.0.approvalBlock', null));
    }

    #[Test]
    public function a_closing_account_can_still_withdraw(): void
    {
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->teacher->forceFill(['closure_requested_at' => now(), 'scheduled_deletion_at' => now()->addDays(30)])->save();
        // Com a conta em encerramento, as outras escritas recusam-se; retirar o pedido não.
        $this->requestAs($this->teacher, $this->organization)->assertForbidden();

        $this->withdrawAs($this->teacher, $this->organization)->assertRedirect(self::REQUEST_URL)->assertSessionHasNoErrors();
        $this->assertSame(ExperimentalAccessRequestStatus::Withdrawn, $this->latestOf($this->organization)->status);
    }

    #[Test]
    public function in_self_service_withdrawing_says_the_teacher_can_activate(): void
    {
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->open(ExperimentalArea::SELF_SERVICE);

        $response = $this->withdrawAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->assertSame('Pedido retirado. Pode ativar o acesso quando quiser.', $this->toastOf($response->baseResponse->getSession()?->get('inertia.flash_data')));
    }

    #[Test]
    public function a_platform_approval_is_not_shown_as_closed_by_the_teacher(): void
    {
        $this->requestAs($this->teacher, $this->organization)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/admin/experimental-access/'.$this->latestOf($this->organization)->ulid.'/approve')->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get('/admin/experimental-access?status=all')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('requests.data.0.status', 'approved')
                ->where('requests.data.0.closedBySelfActivation', false)
                ->where('requests.data.0.deciderName', 'Operadora Fictícia'));
    }
}
