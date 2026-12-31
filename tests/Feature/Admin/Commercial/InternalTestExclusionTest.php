<?php

namespace Tests\Feature\Admin\Commercial;

use App\Actions\Commercial\ConfirmBankTransferRequest;
use App\Actions\Commercial\CorrectSubscriptionPayment;
use App\Actions\Organizations\ActivateProTrial;
use App\Models\Organization;
use App\Models\PaymentStatus;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Support\Commercial\CommercialListing;
use App\Support\Commercial\CommercialMetrics;
use App\Support\Commercial\FounderAvailability;
use App\Support\Commercial\PendingTransferRequests;
use App\Support\Trial\TrialBackoffice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Um pedido marcado como teste interno não entra em nenhum número nem em nenhum alerta.
 *
 * Um teste por ponto de leitura, e em cada um uma conta REAL ao lado, com um pedido
 * igual, para provar que o ponto continua a contar o que deve: os alertas «por
 * confirmar» e «com o prazo passado», a receita (total, período, ano, média, número
 * de pagamentos, contas pagantes, moeda), os totais por conta da listagem e o
 * filtro «pago», a exportação CSV, as conversões dos períodos experimentais, os
 * lugares de Membro Fundador e o aviso de adesão em validação do professor.
 */
class InternalTestExclusionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        config([
            'billing.bank_transfer.enabled' => true,
            'billing.bank_transfer.iban' => 'PT50000000000000000000000',
            'billing.bank_transfer.window_days' => 15,
            'billing.prices.pro' => 4990,
            'billing.founder.price_cents' => 2990,
            'billing.founder.seats' => 250,
            'billing.founder.deadline' => '2027-03-31',
            'trial.reminders.active_since' => '2026-01-01',
        ]);

        $this->travelTo(Carbon::parse('2026-06-01 10:00'));
    }

    #[Test]
    public function the_awaiting_confirmation_alert_leaves_the_test_out(): void
    {
        [, $test] = $this->accountWithRequest('Conta Ensaio Interno');
        [, $real] = $this->accountWithRequest('Conta Real Fictícia');
        $this->mark($test);

        $references = app(PendingTransferRequests::class)->awaiting()->pluck('provider_reference')->all();
        $this->assertSame([$this->requestOf($real)->provider_reference], $references);

        $this->actingAs($this->admin())->get('/admin/commercial')
            ->assertInertia(fn (Assert $page) => $page
                ->has('awaitingConfirmation', 1)
                ->where('awaitingConfirmation.0.account', 'Conta Real Fictícia')
                ->where('expiredRequests', []));
    }

    #[Test]
    public function the_expired_requests_list_leaves_the_test_out(): void
    {
        [, $test] = $this->accountWithRequest('Conta Ensaio Interno');
        [, $real] = $this->accountWithRequest('Conta Real Fictícia');
        $this->mark($test);

        $this->travelTo(Carbon::parse('2026-07-01 10:00'));

        $this->assertSame(
            [$this->requestOf($real)->provider_reference],
            app(PendingTransferRequests::class)->expired()->pluck('provider_reference')->all(),
        );

        $this->actingAs($this->admin())->get('/admin/commercial')
            ->assertInertia(fn (Assert $page) => $page
                ->where('awaitingConfirmation', [])
                ->has('expiredRequests', 1)
                ->where('expiredRequests.0.account', 'Conta Real Fictícia'));
    }

    #[Test]
    public function revenue_and_paying_accounts_leave_the_test_out(): void
    {
        [, $test] = $this->accountWithRequest('Conta Ensaio Interno');
        [, $real] = $this->accountWithRequest('Conta Real Fictícia');
        $this->mark($test);
        $this->confirm($real);

        $snapshot = app(CommercialMetrics::class)->snapshot(Carbon::parse('2026-01-01'), Carbon::parse('2026-12-31'));

        $this->assertSame(2990, $snapshot['revenue']['total_cents']);
        $this->assertSame(2990, $snapshot['revenue']['period_cents']);
        $this->assertSame(2990, $snapshot['revenue']['current_year_cents']);
        $this->assertSame(1, $snapshot['revenue']['paid_count']);
        $this->assertSame(2990, $snapshot['revenue']['average_cents']);
        $this->assertSame('EUR', $snapshot['revenue']['currency']);
        $this->assertSame(1, $snapshot['accounts']['paying']);
    }

    #[Test]
    public function the_listing_totals_the_paid_filter_and_the_csv_leave_the_test_out(): void
    {
        [, $test] = $this->accountWithRequest('Conta Ensaio Interno');
        [, $real] = $this->accountWithRequest('Conta Real Fictícia');
        $this->mark($test);
        $this->confirm($real);

        $totals = app(CommercialListing::class)->paymentTotals([$test->getKey(), $real->getKey()]);
        $this->assertArrayNotHasKey($test->getKey(), $totals);
        $this->assertSame(2990, $totals[$real->getKey()]['total_cents']);

        $this->actingAs($this->admin())->get('/admin/commercial?payment=paid')
            ->assertInertia(fn (Assert $page) => $page
                ->where('subscriptions.data', fn ($rows): bool => collect($rows)->pluck('organization')->all() === ['Conta Real Fictícia']));

        $csv = $this->actingAs($this->admin())->get('/admin/commercial/export')->streamedContent();
        $line = collect(explode("\n", $csv))->first(fn (string $row): bool => str_contains($row, 'Conta Ensaio Interno'));
        $this->assertNotNull($line);
        $this->assertStringContainsString(',"0,00",0,', $line);
    }

    #[Test]
    public function the_account_page_shows_the_test_as_history_without_revenue_or_actions(): void
    {
        [, $test] = $this->accountWithRequest('Conta Ensaio Interno');
        $this->mark($test);

        $this->actingAs($this->admin())->get('/admin/commercial/'.$test->ulid)
            ->assertInertia(fn (Assert $page) => $page
                ->where('payments.0.status', 'internal_test')
                ->where('payments.0.status_label', 'Teste interno')
                ->where('payments.0.counts_as_revenue', false)
                ->where('payments.0.confirmable', false)
                ->where('payments.0.correctable', false)
                ->where('payments.0.refundable', false)
                ->where('payments.0.markable_as_test', false)
                ->where('payments.0.expired', false)
                ->where('totals.paid_cents', 0)
                ->where('totals.payment_count', 0)
                ->where('audit', fn ($events): bool => collect($events)->pluck('event')->contains('commercial.payment_marked_internal_test')));
    }

    #[Test]
    public function the_founder_seat_count_gives_the_seat_back(): void
    {
        $availability = app(FounderAvailability::class);
        [, $test] = $this->accountWithRequest('Conta Ensaio Interno');
        $this->assertSame(1, $availability->taken());

        $this->mark($test);

        $this->assertSame(0, $availability->taken());
        $this->assertSame(250, $availability->remaining());
    }

    #[Test]
    public function trial_conversions_and_the_teachers_pending_notice_leave_the_test_out(): void
    {
        $this->travelTo(Carbon::parse('2026-05-01 10:00'));
        $user = User::factory()->create(['name' => 'Docente em Período Experimental']);
        $organization = $user->personalOrganization();
        $trial = app(ActivateProTrial::class)->activate($user, $organization->fresh());

        // A sete dias do fim, quando o aviso do período experimental aparece.
        $this->travelTo(Carbon::instance($trial->ends_at)->subDays(7));
        $this->checkout($user);

        $this->actingAs($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('trialNotice.pending.message', 'O seu pedido de adesão está em validação.'));

        $this->mark($organization);

        $this->actingAs($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page->where('trialNotice.pending', null));

        $this->travelTo(Carbon::instance($trial->ends_at)->addDays(2));
        $metrics = app(TrialBackoffice::class)->metrics();
        $this->assertSame(0, $metrics['converted']);
        $row = app(TrialBackoffice::class)->rows(collect([$organization->fresh()]))[$organization->getKey()] ?? null;
        $this->assertNotNull($row);
        $this->assertNotSame('converted', $row['outcome']);
        $this->assertSame(0, (int) SubscriptionPayment::withoutGlobalScope('organization')->revenue()->count());
    }

    // ------------------------------------------------------------ fixtures

    protected function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        return $admin;
    }

    protected function checkout(User $buyer): void
    {
        $this->actingAs($buyer)->post('/settings/plan/checkout', [
            'name' => 'Escola Fictícia de Exemplo',
            'tax_number' => '501234567',
            'address_line1' => 'Rua de Exemplo, 1',
            'postal_code' => '1000-001',
            'city' => 'Lisboa',
            'country' => 'PT',
            'email' => 'faturacao@example.invalid',
            'quoted_price_cents' => 4990,
        ])->assertSessionHasNoErrors();
    }

    /** @return array{User, Organization} */
    protected function accountWithRequest(string $name): array
    {
        $buyer = User::factory()->create();
        $organization = $buyer->personalOrganization();
        $organization->forceFill(['name' => $name])->save();

        $this->checkout($buyer);

        return [$buyer, $organization->fresh()];
    }

    protected function requestOf(Organization $organization): SubscriptionPayment
    {
        return SubscriptionPayment::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('provider', 'bank_transfer')
            ->orderBy('id')
            ->firstOrFail();
    }

    protected function mark(Organization $organization): void
    {
        app(CorrectSubscriptionPayment::class)->markInternalTest($this->requestOf($organization), $organization, $this->admin(), 'Ensaio da equipa.');
        $this->assertSame(PaymentStatus::InternalTest, $this->requestOf($organization)->status);
    }

    protected function confirm(Organization $organization): void
    {
        app(ConfirmBankTransferRequest::class)->confirm($this->requestOf($organization), $organization, $this->admin(), 2990, Carbon::now());
    }
}
