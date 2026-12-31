<?php

namespace Tests\Feature\Billing;

use App\Actions\Commercial\ConfirmBankTransferRequest;
use App\Actions\Commercial\CorrectSubscriptionPayment;
use App\Actions\Commercial\RecordSubscriptionPayment;
use App\Mail\BankTransferConfirmedMail;
use App\Models\AuditEvent;
use App\Models\CommercialCondition;
use App\Models\FounderSeat;
use App\Models\Organization;
use App\Models\PaymentMethod;
use App\Models\PaymentStatus;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBenefitType;
use App\Models\VoucherRedemption;
use App\Support\Commercial\CheckoutUnavailable;
use App\Support\Commercial\FounderSeats;
use App\Support\Commercial\PaymentCorrectionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Um pedido de transferência que foi um teste interno da equipa.
 *
 * O que se prova: só um pedido pendente se marca; marcado, nunca se confirma, não
 * se anula nem se reembolsa, não gera receita nem subscrição; o histórico fica
 * todo (a linha, o valor, a referência e os eventos anteriores); a marca deixa um
 * evento de auditoria com quem, quando e porquê; e o lugar de Membro Fundador que
 * o pedido reservava volta a ficar livre.
 *
 * Dados fictícios: nomes de exemplo e endereços `@example.invalid`.
 */
class InternalTestPaymentRequestTest extends TestCase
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
        ]);

        $this->travelTo(Carbon::parse('2026-06-01 10:00'));
    }

    #[Test]
    public function a_platform_admin_marks_a_pending_request_as_an_internal_test_with_reason_and_audit(): void
    {
        $organization = $this->accountWithRequest();
        $request = $this->requestOf($organization);
        $admin = $this->admin();
        $before = $request->only(['amount_cents', 'currency', 'provider_reference', 'created_at', 'commercial_condition', 'metadata', 'expires_at']);
        $requestedEvents = $this->eventsOf($organization, 'commercial.payment_requested');

        $this->travelTo(Carbon::parse('2026-06-02 09:30'));

        $this->actingAs($admin)
            ->post('/admin/commercial/payments/'.$request->ulid.'/internal-test', [
                'reason' => 'Ensaio da equipa ao checkout.',
                'confirm_no_payment' => '1',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $marked = $request->fresh();
        $this->assertSame(PaymentStatus::InternalTest, $marked->status);
        $this->assertSame('Ensaio da equipa ao checkout.', $marked->status_reason);
        $this->assertSame($admin->getKey(), $marked->status_changed_by);
        $this->assertSame('2026-06-02 09:30:00', $marked->status_changed_at?->toDateTimeString());
        $this->assertNull($marked->paid_at);
        $this->assertNull($marked->organization_subscription_id);
        $this->assertFalse($marked->countsAsRevenue());

        // O histórico não muda: o valor, a referência, a data e o JSON do pedido.
        $this->assertEquals($before, $marked->only(array_keys($before)));
        $this->assertCount(1, $this->paymentsOf($organization), 'nenhuma linha nova, nenhuma apagada');
        $this->assertEquals($requestedEvents, $this->eventsOf($organization, 'commercial.payment_requested'));

        $events = $this->eventsOf($organization, 'commercial.payment_marked_internal_test');
        $this->assertCount(1, $events);
        $this->assertSame($admin->getKey(), $events[0]->causer_id);
        $this->assertSame('Ensaio da equipa ao checkout.', $events[0]->properties['reason']);
        $this->assertSame('pending', $events[0]->properties['previous_status']);
        $this->assertSame('internal_test', $events[0]->properties['status']);
        $this->assertSame($request->provider_reference, $events[0]->properties['reference']);
        $this->assertSame('backoffice', $events[0]->properties['channel']);
        $this->assertSame('2026-06-02 09:30:00', $events[0]->created_at->toDateTimeString());
    }

    #[Test]
    public function the_reason_and_the_no_payment_confirmation_are_both_required(): void
    {
        $organization = $this->accountWithRequest();
        $request = $this->requestOf($organization);

        $this->actingAs($this->admin())
            ->post('/admin/commercial/payments/'.$request->ulid.'/internal-test', ['reason' => '', 'confirm_no_payment' => '1'])
            ->assertSessionHasErrors('reason');

        $this->actingAs($this->admin())
            ->post('/admin/commercial/payments/'.$request->ulid.'/internal-test', ['reason' => 'Ensaio da equipa.'])
            ->assertSessionHasErrors('confirm_no_payment');

        $this->assertSame(PaymentStatus::Pending, $request->fresh()->status);
        $this->assertCount(0, $this->eventsOf($organization, 'commercial.payment_marked_internal_test'));
    }

    #[Test]
    public function only_a_platform_admin_can_mark_a_request(): void
    {
        $organization = $this->accountWithRequest();
        $request = $this->requestOf($organization);
        $owner = User::query()->whereKey($organization->owner_id)->firstOrFail();

        // O próprio comprador, e outra pessoa qualquer, não chegam à rota.
        foreach ([$owner, User::factory()->create()] as $user) {
            $this->actingAs($user)
                ->post('/admin/commercial/payments/'.$request->ulid.'/internal-test', [
                    'reason' => 'Tentativa sem permissão.',
                    'confirm_no_payment' => '1',
                ])
                ->assertForbidden();
        }

        $this->assertSame(PaymentStatus::Pending, $request->fresh()->status);
    }

    #[Test]
    public function a_marked_request_can_never_be_confirmed_as_paid(): void
    {
        $organization = $this->accountWithRequest();
        $request = $this->markedRequest($organization);

        $this->actingAs($this->admin())
            ->post('/admin/commercial/payments/'.$request->ulid.'/confirm', [
                'amount' => '29.90',
                'paid_at' => '2026-06-03',
                'acknowledge_expired' => '1',
            ])
            ->assertSessionHasErrors('amount');

        try {
            app(ConfirmBankTransferRequest::class)->confirm($request->fresh(), $organization, $this->admin(), 2990, Carbon::now(), true);
            $this->fail('um teste interno não se confirma');
        } catch (CheckoutUnavailable $exception) {
            $this->assertStringContainsString('teste interno', $exception->getMessage());
        }

        $payments = $this->paymentsOf($organization);
        $this->assertCount(1, $payments, 'nenhum pagamento recebido foi registado');
        $this->assertSame(PaymentStatus::InternalTest, $payments[0]->status);
        $this->assertSame(0, (int) SubscriptionPayment::withoutGlobalScope('organization')->revenue()->sum('amount_cents'));
        Mail::assertNotSent(BankTransferConfirmedMail::class);
    }

    #[Test]
    public function a_marked_request_is_final_no_void_refund_or_second_mark(): void
    {
        $organization = $this->accountWithRequest();
        $request = $this->markedRequest($organization);
        $corrections = app(CorrectSubscriptionPayment::class);
        $admin = $this->admin();

        foreach ([
            fn () => $corrections->void($request->fresh(), $organization, $admin, 'Anular depois.'),
            fn () => $corrections->refund($request->fresh(), $organization, $admin, 'Reembolsar depois.'),
            fn () => $corrections->markInternalTest($request->fresh(), $organization, $admin, 'Outra vez.'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('um teste interno é um estado final');
            } catch (PaymentCorrectionException) {
                $this->assertSame(PaymentStatus::InternalTest, $request->fresh()->status);
            }
        }

        // A rede do modelo, para um caminho que escrevesse o estado à mão.
        $this->expectException(LogicException::class);
        $request->fresh()->forceFill(['status' => PaymentStatus::Pending])->save();
    }

    #[Test]
    public function only_a_pending_transfer_request_without_money_can_be_marked(): void
    {
        $organization = $this->accountWithRequest();
        $request = $this->requestOf($organization);
        $admin = $this->admin();

        // Confirmado: o pedido fica anulado e há um pagamento recebido. Nenhum dos dois se marca.
        $paid = app(ConfirmBankTransferRequest::class)->confirm($request, $organization, $admin, 2990, Carbon::now());

        foreach ([$request->fresh(), $paid] as $payment) {
            $this->assertFalse(CorrectSubscriptionPayment::markableAsInternalTest($payment));

            $this->actingAs($admin)
                ->post('/admin/commercial/payments/'.$payment->ulid.'/internal-test', [
                    'reason' => 'Não devia passar.',
                    'confirm_no_payment' => '1',
                ])
                ->assertSessionHasErrors('reason');
        }

        // Um pendente escrito à mão por um operador não é um pedido de transferência.
        $manual = app(RecordSubscriptionPayment::class)->record(
            organization: $organization,
            operator: $admin,
            amountCents: 4990,
            status: PaymentStatus::Pending,
            paidAt: null,
            currency: 'EUR',
            method: PaymentMethod::MbWay,
        );
        $this->assertFalse(CorrectSubscriptionPayment::markableAsInternalTest($manual));

        $this->expectException(PaymentCorrectionException::class);
        app(CorrectSubscriptionPayment::class)->markInternalTest($manual, $organization, $admin, 'Não é um pedido.');
    }

    #[Test]
    public function the_organization_given_must_be_the_one_of_the_request(): void
    {
        $organization = $this->accountWithRequest();
        $other = User::factory()->create()->personalOrganization();

        $this->expectException(PaymentCorrectionException::class);
        app(CorrectSubscriptionPayment::class)->markInternalTest($this->requestOf($organization), $other, $this->admin(), 'Conta errada.');
    }

    #[Test]
    public function marking_releases_the_founder_seat_the_request_was_holding(): void
    {
        $organization = $this->accountWithRequest();
        $request = $this->requestOf($organization);

        $this->assertSame(CommercialCondition::Founder, $request->commercial_condition);
        $seat = app(FounderSeats::class)->seatOf($organization);
        $this->assertNotNull($seat);
        $this->assertSame($request->getKey(), $seat->subscription_payment_id);

        $this->markedRequest($organization);

        $this->assertNull(app(FounderSeats::class)->seatOf($organization), 'um ensaio não fica com um dos 250 lugares');
        $this->assertSame(0, FounderSeat::query()->count());
        $this->assertCount(1, $this->eventsOf($organization, 'commercial.founder_seat_released'));
        $event = $this->eventsOf($organization, 'commercial.payment_marked_internal_test')[0];
        $this->assertTrue($event->properties['founder_seat_released']);
        $this->assertFalse($event->properties['voucher_reservation_released']);
    }

    #[Test]
    public function marking_releases_the_voucher_reservation_and_keeps_every_summary_within_the_trail(): void
    {
        Voucher::create([
            'code' => 'EXEMPLO-ENSAIO-50',
            'label' => 'Código fictício',
            'benefit_type' => VoucherBenefitType::PercentDiscount,
            'benefit_percent' => 50,
        ]);
        $buyer = User::factory()->create();
        $organization = $buyer->personalOrganization();
        $this->actingAs($buyer)->post('/settings/plan/checkout', $this->billing() + ['voucher_code' => 'EXEMPLO-ENSAIO-50'])->assertSessionHasNoErrors();

        $request = $this->requestOf($organization);
        $this->assertSame(CommercialCondition::Voucher, $request->commercial_condition);
        $this->assertSame(1, VoucherRedemption::query()->where('subscription_payment_id', $request->getKey())->count());

        // O motivo mais longo que se aceita: nenhum resumo do trilho (o da marca e
        // o da reserva libertada) pode passar dos 255 caracteres da coluna.
        $reason = mb_substr(str_repeat('Ensaio interno da equipa com um código promocional. ', 6), 0, 255);
        app(CorrectSubscriptionPayment::class)->markInternalTest($request, $organization, $this->admin(), $reason);

        $this->assertSame(0, VoucherRedemption::query()->count(), 'um ensaio não consome a capacidade de um código');
        $this->assertTrue($this->eventsOf($organization, 'commercial.payment_marked_internal_test')->sole()->properties['voucher_reservation_released']);
        $released = $this->eventsOf($organization, 'commercial.voucher_reservation_released')->sole();
        // Neutro: este evento aparece na Atividade do dono da conta.
        $this->assertSame('Pedido de teste interno', $released->properties['reason']);
        $this->assertStringNotContainsString('código promocional', (string) $released->summary);

        foreach (AuditEvent::query()->withoutGlobalScope('organization')->where('organization_id', $organization->getKey())->get() as $event) {
            $this->assertLessThanOrEqual(255, mb_strlen((string) $event->summary), $event->event);
        }
    }

    #[Test]
    public function a_long_reason_on_a_founder_request_keeps_the_seat_release_summary_within_the_trail(): void
    {
        $organization = $this->accountWithRequest();
        $reason = mb_substr(str_repeat('Ensaio interno da equipa ao checkout de fundador. ', 6), 0, 255);

        app(CorrectSubscriptionPayment::class)->markInternalTest($this->requestOf($organization), $organization, $this->admin(), $reason);

        $released = $this->eventsOf($organization, 'commercial.founder_seat_released')->sole();
        $this->assertLessThanOrEqual(255, mb_strlen((string) $released->summary));
        // Neutro: este evento aparece na Atividade do dono da conta.
        $this->assertSame('Pedido de teste interno', $released->properties['reason']);
    }

    #[Test]
    public function a_request_whose_money_was_recorded_by_hand_with_the_same_reference_is_not_a_test(): void
    {
        $organization = $this->accountWithRequest();
        $request = $this->requestOf($organization);
        $admin = $this->admin();

        // «Registar pagamento» com a mesma referência: o pedido continua pendente.
        app(RecordSubscriptionPayment::class)->record(
            organization: $organization,
            operator: $admin,
            amountCents: 2990,
            status: PaymentStatus::Paid,
            paidAt: Carbon::now(),
            currency: 'EUR',
            method: PaymentMethod::BankTransfer,
            providerReference: $request->provider_reference,
        );

        $this->assertSame(PaymentStatus::Pending, $request->fresh()->status);
        $this->assertFalse(CorrectSubscriptionPayment::markableAsInternalTest($request->fresh()));

        // Nem depois de esse dinheiro ter sido devolvido: entrou, ainda que tenha voltado.
        $manual = SubscriptionPayment::withoutGlobalScope('organization')->where('status', PaymentStatus::Paid)->sole();
        app(CorrectSubscriptionPayment::class)->refund($manual, $organization, $admin, 'Devolvido ao cliente.');
        $this->assertFalse(CorrectSubscriptionPayment::markableAsInternalTest($request->fresh()));

        $this->expectException(PaymentCorrectionException::class);
        app(CorrectSubscriptionPayment::class)->markInternalTest($request->fresh(), $organization, $admin, 'Não foi um teste.');
    }

    #[Test]
    public function a_stale_instance_is_judged_by_the_locked_row(): void
    {
        $organization = $this->accountWithRequest();
        $stale = $this->requestOf($organization);
        $admin = $this->admin();

        // Outro operador marca-o entretanto; quem tinha o ecrã aberto confirma.
        app(CorrectSubscriptionPayment::class)->markInternalTest($this->requestOf($organization), $organization, $admin, 'Ensaio da equipa.');
        $this->assertSame(PaymentStatus::Pending, $stale->status, 'a instância antiga ainda diz pendente');

        try {
            app(ConfirmBankTransferRequest::class)->confirm($stale, $organization, $admin, 2990, Carbon::now());
            $this->fail('a linha bloqueada já é um teste interno');
        } catch (PaymentCorrectionException) {
            $this->assertCount(1, $this->paymentsOf($organization), 'nenhum pagamento recebido foi registado');
        }

        // E ao contrário: confirmado entretanto, a marca com a instância antiga recusa.
        $other = $this->accountWithRequest();
        $staleOther = $this->requestOf($other);
        app(ConfirmBankTransferRequest::class)->confirm($this->requestOf($other), $other, $admin, 2990, Carbon::now());

        $this->expectException(PaymentCorrectionException::class);
        app(CorrectSubscriptionPayment::class)->markInternalTest($staleOther, $other, $admin, 'Tarde demais.');
    }

    #[Test]
    public function a_confirmed_founder_seat_is_never_released_by_marking(): void
    {
        // Um lugar já confirmado, apontado (por dados antigos) a um pedido ainda pendente.
        $organization = $this->accountWithRequest();
        $request = $this->requestOf($organization);
        app(FounderSeats::class)->confirm($organization, $this->admin(), Carbon::now());
        $seat = app(FounderSeats::class)->seatOf($organization);
        $this->assertTrue($seat?->isConfirmed());
        $this->assertSame($request->getKey(), $seat->subscription_payment_id);

        app(CorrectSubscriptionPayment::class)->markInternalTest($request, $organization, $this->admin(), 'Ensaio da equipa.');

        $this->assertTrue(app(FounderSeats::class)->seatOf($organization)?->isConfirmed(), 'um lugar confirmado é prova, não reserva');
        $this->assertFalse($this->eventsOf($organization, 'commercial.payment_marked_internal_test')->sole()->properties['founder_seat_released']);
        $this->assertCount(0, $this->eventsOf($organization, 'commercial.founder_seat_released'));
    }

    #[Test]
    public function a_new_checkout_after_marking_issues_a_new_reference(): void
    {
        $organization = $this->accountWithRequest();
        $marked = $this->markedRequest($organization);
        $owner = User::query()->whereKey($organization->owner_id)->firstOrFail();

        $this->actingAs($owner)->post('/settings/plan/checkout', $this->billing())->assertSessionHasNoErrors();

        $payments = $this->paymentsOf($organization);
        $this->assertCount(2, $payments);
        $this->assertSame(PaymentStatus::InternalTest, $payments[0]->status);
        $this->assertSame(PaymentStatus::Pending, $payments[1]->status);
        $this->assertNotSame($marked->provider_reference, $payments[1]->provider_reference);
    }

    #[Test]
    public function a_reason_of_the_maximum_length_is_kept_whole_and_the_summary_fits_the_trail(): void
    {
        $organization = $this->accountWithRequest();
        $reason = str_repeat('Ensaio da equipa com motivo longo. ', 8);
        $reason = mb_substr($reason, 0, 255);

        $this->actingAs($this->admin())
            ->post('/admin/commercial/payments/'.$this->requestOf($organization)->ulid.'/internal-test', [
                'reason' => $reason,
                'confirm_no_payment' => '1',
            ])
            ->assertSessionHasNoErrors();

        $event = $this->eventsOf($organization, 'commercial.payment_marked_internal_test')->sole();
        $this->assertLessThanOrEqual(255, mb_strlen((string) $event->summary));
        $this->assertSame(trim($reason), $event->properties['reason']);
        $this->assertSame(trim($reason), $this->requestOf($organization)->status_reason);
    }

    #[Test]
    public function an_expired_request_can_also_be_marked(): void
    {
        $organization = $this->accountWithRequest();
        $request = $this->requestOf($organization);

        $this->travelTo(Carbon::parse('2026-07-01 10:00'));
        $this->assertTrue($request->transferWindowExpired());

        app(CorrectSubscriptionPayment::class)->markInternalTest($request, $organization, $this->admin(), 'Ensaio antigo da equipa.');

        $this->assertSame(PaymentStatus::InternalTest, $request->fresh()->status);
        $this->assertTrue($this->eventsOf($organization, 'commercial.payment_marked_internal_test')[0]->properties['expired']);
    }

    // ------------------------------------------------------------ fixtures

    protected function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        return $admin;
    }

    /** @return array<string, string|int> */
    protected function billing(): array
    {
        return [
            'name' => 'Escola Fictícia de Exemplo',
            'tax_number' => '501234567',
            'address_line1' => 'Rua de Exemplo, 1',
            'postal_code' => '1000-001',
            'city' => 'Lisboa',
            'country' => 'PT',
            'email' => 'faturacao@example.invalid',
            'quoted_price_cents' => 4990,
        ];
    }

    protected function accountWithRequest(): Organization
    {
        $buyer = User::factory()->create(['name' => 'Docente Fictícia']);

        $this->actingAs($buyer)->post('/settings/plan/checkout', $this->billing())->assertSessionHasNoErrors();

        return $buyer->personalOrganization()->fresh();
    }

    protected function markedRequest(Organization $organization): SubscriptionPayment
    {
        return app(CorrectSubscriptionPayment::class)->markInternalTest(
            $this->requestOf($organization),
            $organization,
            $this->admin(),
            'Ensaio da equipa ao checkout.',
        );
    }

    /** @return Collection<int, SubscriptionPayment> */
    protected function paymentsOf(Organization $organization): Collection
    {
        return SubscriptionPayment::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->orderBy('id')
            ->get();
    }

    protected function requestOf(Organization $organization): SubscriptionPayment
    {
        return $this->paymentsOf($organization)->firstOrFail();
    }

    /** @return Collection<int, AuditEvent> */
    protected function eventsOf(Organization $organization, string $event): Collection
    {
        return AuditEvent::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('event', $event)
            ->orderBy('id')
            ->get();
    }
}
