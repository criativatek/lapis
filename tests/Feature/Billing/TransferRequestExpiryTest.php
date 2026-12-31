<?php

namespace Tests\Feature\Billing;

use App\Actions\Commercial\ConfirmBankTransferRequest;
use App\Mail\BankTransferInstructionsMail;
use App\Models\AuditEvent;
use App\Models\FounderSeat;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\PaymentStatus;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Support\Commercial\CheckoutUnavailable;
use App\Support\Commercial\PendingTransferRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O prazo de validade de um pedido de transferência: 15 dias, guardado no pedido.
 *
 * O que se prova: o prazo é a configuração por omissão; fica na coluna e no JSON
 * do pedido; é o que o comprador vê no ecrã e no email; passado, o pedido sai do
 * alerta «por confirmar» mas continua confirmável, com aviso obrigatório e um
 * evento próprio no trilho; e um pedido anterior à coluna continua a ler o prazo
 * que lhe foi comunicado, sem ser reescrito.
 */
class TransferRequestExpiryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        config([
            'billing.bank_transfer.enabled' => true,
            'billing.bank_transfer.iban' => 'PT50000000000000000000000',
            'billing.prices.pro' => 4990,
            'billing.founder.price_cents' => 2990,
            'billing.founder.seats' => 250,
            'billing.founder.deadline' => '2027-03-31',
        ]);

        $this->travelTo(Carbon::parse('2026-06-01 10:00'));
    }

    #[Test]
    public function the_default_window_is_fifteen_days(): void
    {
        // A configuração tal como sai do ficheiro, sem a variável de ambiente.
        $this->assertSame(15, (int) (require config_path('billing.php'))['bank_transfer']['window_days']);
    }

    #[Test]
    public function a_new_request_stores_its_expiry_and_shows_it_to_the_buyer(): void
    {
        config(['billing.bank_transfer.window_days' => 15]);

        [$buyer, $organization] = $this->accountWithRequest();
        $request = $this->requestOf($organization);

        $this->assertSame('2026-06-16 23:59:59', $request->expires_at?->toDateTimeString());
        $this->assertSame('2026-06-16 23:59:59', $request->metadata['expires_at']);
        $this->assertSame('2026-06-16 23:59:59', $request->transferExpiresAt()?->toDateTimeString());
        $this->assertFalse($request->transferWindowExpired());

        // A reserva do lugar de fundador usa a mesma janela.
        $this->assertSame('2026-06-16 23:59:59', FounderSeat::query()->firstOrFail()->reserved_until?->toDateTimeString());

        $this->actingAs($buyer)->get('/settings/plan/checkout/'.$request->ulid)
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/CheckoutPending')
                ->where('payment.expiresAt', '2026-06-16 23:59:59')
                ->where('payment.expired', false));

        Mail::assertSent(BankTransferInstructionsMail::class, function (BankTransferInstructionsMail $mail): bool {
            $mail->build();

            return $mail->viewData['expiresAt']?->toDateString() === '2026-06-16';
        });
    }

    #[Test]
    public function the_stored_expiry_is_immutable(): void
    {
        [, $organization] = $this->accountWithRequest();

        $this->expectException(\LogicException::class);
        $this->requestOf($organization)->forceFill(['expires_at' => Carbon::parse('2027-01-01')])->save();
    }

    #[Test]
    public function an_expired_request_leaves_the_alert_but_stays_listed_and_confirmable(): void
    {
        config(['billing.bank_transfer.window_days' => 15]);

        [$buyer, $organization] = $this->accountWithRequest();
        $request = $this->requestOf($organization);
        $pending = app(PendingTransferRequests::class);

        $this->travelTo(Carbon::parse('2026-06-16 23:59'));
        $this->assertTrue($pending->awaiting()->contains('id', $request->getKey()));
        $this->assertFalse($pending->expired()->contains('id', $request->getKey()));

        $this->travelTo(Carbon::parse('2026-06-17 00:00'));
        $this->assertFalse($pending->awaiting()->contains('id', $request->getKey()), 'expirado não é alerta');
        $this->assertTrue($pending->expired()->contains('id', $request->getKey()));

        $this->actingAs($this->admin())->get('/admin/commercial')
            ->assertInertia(fn (Assert $page) => $page
                ->where('awaitingConfirmation', [])
                ->where('expiredRequests.0.reference', $request->provider_reference)
                ->where('expiredRequests.0.expiresAt', '2026-06-16'));

        $this->actingAs($this->admin())->get('/admin/commercial/'.$organization->ulid)
            ->assertInertia(fn (Assert $page) => $page
                ->where('payments.0.expired', true)
                ->where('payments.0.expires_at', '2026-06-16')
                ->where('payments.0.confirmable', true));

        $this->actingAs($buyer)->get('/settings/plan/checkout/'.$request->ulid)
            ->assertInertia(fn (Assert $page) => $page->where('payment.expired', true));
    }

    #[Test]
    public function a_late_payment_needs_the_acknowledgement_and_is_audited(): void
    {
        config(['billing.bank_transfer.window_days' => 15]);

        [, $organization] = $this->accountWithRequest();
        $request = $this->requestOf($organization);
        $admin = $this->admin();

        $this->travelTo(Carbon::parse('2026-06-20 11:00'));

        // Sem a caixa, recusa com a data à vista.
        $this->actingAs($admin)->post('/admin/commercial/payments/'.$request->ulid.'/confirm', [
            'amount' => '29.90',
            'paid_at' => '2026-06-19',
        ])->assertSessionHasErrors(['amount' => __(
            'Este pedido expirou a :date. Se a transferência entrou mesmo, assinale que confirma o pagamento de um pedido cujo prazo já passou e volte a registar.',
            ['date' => '16/06/2026'],
        )]);
        $this->assertSame(PaymentStatus::Pending, $request->fresh()->status);
        $this->assertSame(0, (int) SubscriptionPayment::withoutGlobalScope('organization')->revenue()->count());

        // Com ela, o pagamento tardio regista-se como qualquer outro, e fica dito.
        $this->actingAs($admin)->post('/admin/commercial/payments/'.$request->ulid.'/confirm', [
            'amount' => '29.90',
            'paid_at' => '2026-06-19',
            'acknowledge_expired' => '1',
        ])->assertSessionHasNoErrors();

        $paid = SubscriptionPayment::withoutGlobalScope('organization')->revenue()->firstOrFail();
        $this->assertSame(2990, $paid->amount_cents);
        $this->assertTrue($paid->metadata['confirmed_after_expiry']);
        $this->assertSame('2026-06-16 23:59:59', $paid->metadata['request_expired_at']);
        $this->assertSame(PaymentStatus::Cancelled, $request->fresh()->status);

        $event = AuditEvent::query()->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('event', 'commercial.expired_request_confirmed')
            ->sole();
        $this->assertSame($admin->getKey(), $event->causer_id);
        $this->assertSame($request->provider_reference, $event->properties['reference']);
        $this->assertTrue($event->properties['paid_after_expiry']);
        $this->assertSame($paid->ulid, $event->properties['payment_ulid']);
    }

    #[Test]
    public function confirming_an_expired_request_for_money_that_arrived_in_time_is_still_flagged_but_not_late(): void
    {
        config(['billing.bank_transfer.window_days' => 15]);

        [, $organization] = $this->accountWithRequest();
        $request = $this->requestOf($organization);

        $this->travelTo(Carbon::parse('2026-06-25 11:00'));

        app(ConfirmBankTransferRequest::class)->confirm($request, $organization, $this->admin(), 2990, Carbon::parse('2026-06-10'), acknowledgeExpired: true);

        $event = AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'commercial.expired_request_confirmed')->sole();
        $this->assertFalse($event->properties['paid_after_expiry'], 'o dinheiro entrou a tempo; só a confirmação chega tarde');
    }

    #[Test]
    public function a_request_within_its_window_needs_no_acknowledgement(): void
    {
        [, $organization] = $this->accountWithRequest();
        $request = $this->requestOf($organization);

        $paid = app(ConfirmBankTransferRequest::class)->confirm($request, $organization, $this->admin(), 2990, Carbon::now());

        $this->assertArrayNotHasKey('confirmed_after_expiry', $paid->metadata ?? []);
        $this->assertSame(0, AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'commercial.expired_request_confirmed')->count());

        $this->expectException(CheckoutUnavailable::class);
        app(ConfirmBankTransferRequest::class)->confirm($request->fresh(), $organization, $this->admin(), 2990, Carbon::now());
    }

    #[Test]
    public function a_request_from_before_the_column_keeps_the_expiry_it_was_given(): void
    {
        $organization = User::factory()->create()->personalOrganization();

        // Um pedido como os de antes da coluna: o prazo só no JSON (14 dias).
        $id = DB::table('subscription_payments')->insertGetId([
            'ulid' => strtolower((string) Str::ulid()),
            'organization_id' => $organization->getKey(),
            'amount_cents' => 4990,
            'currency' => 'EUR',
            'status' => PaymentStatus::Pending->value,
            'method' => PaymentMethod::BankTransfer->value,
            'provider' => 'bank_transfer',
            'provider_reference' => 'LPRO-ABCDEF',
            'commercial_condition' => 'standard',
            'metadata' => json_encode(['plan_key' => 'pro', 'expires_at' => '2026-06-10 08:00:00']),
            'created_at' => '2026-05-27 08:00:00',
            'updated_at' => '2026-05-27 08:00:00',
        ]);
        $legacy = SubscriptionPayment::withoutGlobalScope('organization')->findOrFail($id);

        $this->assertNull($legacy->expires_at);
        $this->assertSame('2026-06-10 08:00:00', $legacy->transferExpiresAt()?->toDateTimeString());
        $this->assertTrue(app(PendingTransferRequests::class)->awaiting()->contains('id', $id));

        $this->travelTo(Carbon::parse('2026-06-10 08:00'));
        $this->assertTrue(app(PendingTransferRequests::class)->expired()->contains('id', $id));

        // Lê-se; nunca se reescreve.
        $this->assertNull(DB::table('subscription_payments')->where('id', $id)->value('expires_at'));
    }

    // ------------------------------------------------------------ fixtures

    protected function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        return $admin;
    }

    /** @return array{User, Organization} */
    protected function accountWithRequest(): array
    {
        $buyer = User::factory()->create(['name' => 'Docente Fictícia', 'email' => 'docente.prazo@example.invalid']);

        $this->actingAs($buyer)->post('/settings/plan/checkout', [
            'name' => 'Escola Fictícia de Exemplo',
            'tax_number' => '501234567',
            'address_line1' => 'Rua de Exemplo, 1',
            'postal_code' => '1000-001',
            'city' => 'Lisboa',
            'country' => 'PT',
            'email' => 'faturacao.prazo@example.invalid',
            'quoted_price_cents' => 4990,
        ])->assertSessionHasNoErrors();

        return [$buyer, $buyer->personalOrganization()->fresh()];
    }

    protected function requestOf(Organization $organization): SubscriptionPayment
    {
        return SubscriptionPayment::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->orderBy('id')
            ->firstOrFail();
    }
}
