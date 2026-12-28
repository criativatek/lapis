<?php

namespace Tests\Feature\Billing;

use App\Actions\Commercial\ConfirmBankTransferRequest;
use App\Actions\Commercial\CorrectSubscriptionPayment;
use App\Actions\Commercial\SetCommercialCondition;
use App\Mail\BankTransferInstructionsMail;
use App\Models\CommercialCondition;
use App\Models\FounderSeat;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PaymentStatus;
use App\Models\SubscriptionPayment;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBenefitType;
use App\Services\Ai\AiExternalCommunication;
use App\Services\Ai\AiTextProviders;
use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiUseCase;
use App\Support\Commercial\CheckoutUnavailable;
use App\Support\Commercial\CommercialOffer;
use App\Support\Commercial\FounderAvailability;
use App\Support\Commercial\FounderSeats;
use App\Support\Commercial\FounderStanding;
use App\Support\Commercial\Quote;
use App\Support\Seo\LandingSeo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\TestCase;

/**
 * A oferta comercial de 2027 (ADR-0023), com os valores que estão mesmo em
 * `config/billing.php`: este teste não os substitui, para que mudá-los seja
 * visível aqui.
 */
class CommercialOffer2027Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        config([
            'billing.bank_transfer.enabled' => true,
            'billing.bank_transfer.iban' => 'PT50000000000000000000000',
            'billing.bank_transfer.window_days' => 14,
        ]);

        $this->travelTo(Carbon::parse('2027-02-01 10:00', 'Europe/Lisbon'));
    }

    // ------------------------------------------------------------ a campanha

    #[Test]
    public function the_offer_is_the_approved_one(): void
    {
        $offer = app(CommercialOffer::class)->publicPayload();

        $this->assertSame('49,90 €', $offer['regularPrice']);
        $this->assertSame('29,90 €', $offer['founder']['price']);
        $this->assertSame(250, $offer['founder']['seats']);
        $this->assertSame('31 de março de 2027', $offer['founder']['deadline']);
        $this->assertSame(20, $offer['founder']['renewalDiscountPercent']);
        $this->assertSame('39,92 €', $offer['founder']['renewalPrice']);
        $this->assertTrue($offer['founder']['open']);
    }

    #[Test]
    public function the_last_minute_of_31_march_in_lisbon_still_buys_the_founder_condition(): void
    {
        $this->travelTo(Carbon::parse('2027-03-31 23:59:59', 'Europe/Lisbon'));
        [$user, $organization] = $this->owner();

        $this->subscribe($user, 2990)->assertSessionHasNoErrors();

        $this->assertSame(2990, $this->paymentOf($organization)->amount_cents);
        $this->assertSame(CommercialCondition::Founder, $this->paymentOf($organization)->commercial_condition);
    }

    #[Test]
    public function after_31_march_the_regular_price_applies(): void
    {
        $this->travelTo(Carbon::parse('2027-04-01 00:00:01', 'Europe/Lisbon'));
        [$user, $organization] = $this->owner();

        $this->assertFalse(app(CommercialOffer::class)->publicPayload()['founder']['open']);

        $this->subscribe($user, 4990)->assertSessionHasNoErrors();

        $this->assertSame(4990, $this->paymentOf($organization)->amount_cents);
        $this->assertSame(CommercialCondition::Standard, $this->paymentOf($organization)->commercial_condition);
        $this->assertSame(0, FounderSeat::query()->count());
    }

    #[Test]
    public function seats_249_and_250_are_founders_and_251_is_not(): void
    {
        $this->occupySeats(248);

        foreach ([249 => 2990, 250 => 2990] as $number => $price) {
            [$user, $organization] = $this->owner();
            $this->subscribe($user, $price)->assertSessionHasNoErrors();

            $this->assertSame($price, $this->paymentOf($organization)->amount_cents);
            $this->assertSame($number, app(FounderSeats::class)->seatOf($organization)?->seat_number);
        }

        $this->assertFalse(app(FounderAvailability::class)->isOpen());

        [$user, $organization] = $this->owner();
        $this->subscribe($user, 4990)->assertSessionHasNoErrors();

        $this->assertSame(4990, $this->paymentOf($organization)->amount_cents);
        $this->assertNull(app(FounderSeats::class)->seatOf($organization));
        $this->assertSame(250, FounderSeat::query()->count());
    }

    // ------------------------------------------ apresentado = pedido

    #[Test]
    public function the_price_on_the_checkout_screen_is_the_price_of_the_request(): void
    {
        [$user, $organization] = $this->owner();
        $shown = null;

        $this->actingAs($user)->get('/settings/plan/checkout')
            ->assertInertia(function ($page) use (&$shown): void {
                $shown = $page->toArray()['props']['priceCents'];
            });

        $this->subscribe($user, $shown)->assertSessionHasNoErrors();

        $this->assertSame($shown, $this->paymentOf($organization)->amount_cents);
    }

    #[Test]
    public function when_the_offer_changes_before_confirming_nothing_is_created_until_accepted(): void
    {
        [$user, $organization] = $this->owner();
        $this->travelTo(Carbon::parse('2027-04-01 09:00', 'Europe/Lisbon'));

        // O ecrã foi aberto na véspera, a 29,90 €.
        $this->subscribe($user, 2990)->assertSessionHasErrors('checkout');

        $this->assertNull($this->paymentOf($organization));
        $this->assertSame(0, FounderSeat::query()->count());

        $this->subscribe($user, 4990)->assertSessionHasNoErrors();
        $this->assertSame(4990, $this->paymentOf($organization)->amount_cents);
    }

    #[Test]
    public function a_seat_is_not_consumed_by_a_refused_request(): void
    {
        $this->occupySeats(3);
        [$user] = $this->owner();

        $this->subscribe($user, 1000)->assertSessionHasErrors('checkout');

        $this->assertSame(3, FounderSeat::query()->count());
    }

    #[Test]
    public function a_frozen_request_keeps_its_amount_after_the_campaign_ends(): void
    {
        $this->travelTo(Carbon::parse('2027-03-30 10:00', 'Europe/Lisbon'));
        [$user, $organization] = $this->owner();
        $this->subscribe($user, 2990);
        $reference = $this->paymentOf($organization)->provider_reference;

        $this->travelTo(Carbon::parse('2027-04-05 10:00', 'Europe/Lisbon'));
        $this->subscribe($user, 2990)->assertSessionHasNoErrors();

        $this->assertSame($reference, $this->paymentOf($organization)->provider_reference);
        $this->assertSame(2990, $this->paymentOf($organization)->amount_cents);
    }

    #[Test]
    public function a_request_without_the_shown_price_is_refused(): void
    {
        [$user, $organization] = $this->owner();

        $this->actingAs($user)->post('/settings/plan/checkout', $this->billingData())
            ->assertSessionHasErrors('quoted_price_cents');

        $this->assertNull($this->paymentOf($organization));
    }

    // ------------------------------------------------------------ renovações

    #[Test]
    public function consecutive_renewals_get_20_percent_off_the_regular_price_without_a_new_seat(): void
    {
        [$user, $organization] = $this->founder();

        foreach ([1, 2] as $renewal) {
            $covered = app(FounderStanding::class)->for($organization)->coveredUntil;
            $this->travelTo(Carbon::instance($covered)->subDays(3));

            $this->subscribe($user, 3992)->assertSessionHasNoErrors();
            $request = $this->paymentOf($organization);

            $this->assertSame(3992, $request->amount_cents, "renovação {$renewal}");
            $this->assertSame(CommercialCondition::Founder, $request->commercial_condition);

            $paid = $this->confirm($request, $organization, Carbon::instance($covered)->addDays(5));

            // Confirmado depois do fim: começa na data do pagamento, e continua
            // consecutivo porque o pedido foi feito a tempo.
            $this->assertSame(Carbon::instance($covered)->addDays(5)->toDateString(), $paid->period_starts_at->toDateString());
            $this->assertTrue(app(FounderStanding::class)->for($organization)->hasRenewalDiscount);
        }

        $this->assertSame(1, FounderSeat::query()->count());
    }

    #[Test]
    public function the_discount_follows_the_regular_price_in_force(): void
    {
        [$user, $organization] = $this->founder();
        config(['billing.prices.pro' => 6000]);

        $this->assertSame(4800, app(CommercialOffer::class)->quoteFor($organization)->cents);
    }

    #[Test]
    public function an_interrupted_renewal_pays_the_regular_price_and_keeps_the_identification(): void
    {
        [$user, $organization] = $this->founder();
        $covered = app(FounderStanding::class)->for($organization)->coveredUntil;

        $this->travelTo(Carbon::instance($covered)->endOfDay());
        $this->assertTrue(app(FounderStanding::class)->for($organization)->hasRenewalDiscount);

        $this->travelTo(Carbon::instance($covered)->addDay()->startOfDay());
        $standing = app(FounderStanding::class)->for($organization);

        $this->assertTrue($standing->isMember);
        $this->assertFalse($standing->hasRenewalDiscount);

        $this->subscribe($user, 4990)->assertSessionHasNoErrors();
        $request = $this->paymentOf($organization);
        $this->assertSame(4990, $request->amount_cents);
        $this->assertSame(CommercialCondition::Standard, $request->commercial_condition);

        // Reativar não devolve o desconto: houve um intervalo.
        $this->confirm($request, $organization, Carbon::now());
        $standing = app(FounderStanding::class)->for($organization);

        $this->assertTrue($standing->isMember);
        $this->assertFalse($standing->hasRenewalDiscount);
        $this->assertSame(4990, app(CommercialOffer::class)->quoteFor($organization)->cents);
    }

    #[Test]
    public function a_seat_reserved_before_the_publication_instant_renews_at_29_90_and_a_later_one_at_39_92(): void
    {
        config(['billing.founder.legacy_until' => '2027-01-15 12:00:00']);

        $this->travelTo(Carbon::parse('2027-01-15 11:59', 'Europe/Lisbon'));
        [$oldUser, $old] = $this->founder();

        $this->travelTo(Carbon::parse('2027-01-15 12:01', 'Europe/Lisbon'));
        [, $new] = $this->founder();

        $offer = app(CommercialOffer::class);
        $this->assertSame(2990, $offer->quoteFor($old)->cents);
        $this->assertSame(3992, $offer->quoteFor($new)->cents);

        $this->actingAs($oldUser)->get('/settings/plan')
            ->assertInertia(fn ($page) => $page
                ->where('founderMembership.keepsPrice', true)
                ->where('founderMembership.renewalPrice', '29,90 €'));

        // Vale nas renovações consecutivas, e não só na primeira, e não segue o preço regular.
        config(['billing.prices.pro' => 9990]);

        foreach ([1, 2] as $renewal) {
            $covered = app(FounderStanding::class)->for($old)->coveredUntil;
            $this->travelTo(Carbon::instance($covered)->subDays(3));

            $this->subscribe($oldUser, 2990)->assertSessionHasNoErrors();
            $request = $this->paymentOf($old);
            $this->assertSame(2990, $request->amount_cents, "renovação {$renewal}");
            $this->confirm($request, $old, Carbon::now());
        }
    }

    #[Test]
    public function the_preserved_price_is_lost_on_interruption(): void
    {
        $this->travelTo(Carbon::parse('2026-12-20 10:00', 'Europe/Lisbon'));
        [, $organization] = $this->founder();

        $covered = app(FounderStanding::class)->for($organization)->coveredUntil;
        $this->travelTo(Carbon::instance($covered)->addDay()->startOfDay());

        $this->assertSame(4990, app(CommercialOffer::class)->quoteFor($organization)->cents);
    }

    /** Antes disto, o lugar devolvia 29,90 € a cada novo pedido, para sempre. */
    #[Test]
    public function a_founder_never_gets_the_first_year_price_twice(): void
    {
        [, $organization] = $this->founder();

        $this->assertSame(3992, app(CommercialOffer::class)->quoteFor($organization)->cents);
    }

    #[Test]
    public function the_plan_page_identifies_the_founder_and_offers_renewal_near_the_end(): void
    {
        [$user, $organization] = $this->founder();
        $this->provisionPro($organization);

        $this->actingAs($user)->get('/settings/plan')
            ->assertInertia(fn ($page) => $page
                ->where('founderMembership.discountActive', true)
                ->where('founderMembership.renewalPrice', '39,92 €')
                ->where('subscribe', null));

        $covered = app(FounderStanding::class)->for($organization)->coveredUntil;
        $this->travelTo(Carbon::instance($covered)->subDays(10));

        $this->actingAs($user)->get('/settings/plan')
            ->assertInertia(fn ($page) => $page
                ->where('subscribe.price', '39,92 €')
                ->where('subscribe.isRenewal', true));
    }

    // ------------------------------------------------- correções da revisão

    #[Test]
    public function a_new_buyer_after_the_instant_is_never_told_about_the_old_condition(): void
    {
        config(['billing.founder.legacy_until' => '2027-02-01 09:00:00']);
        [$user, $organization] = $this->owner();

        $this->actingAs($user)->get('/settings/plan/checkout')
            ->assertInertia(fn ($page) => $page->where('keepsFounderPrice', false));

        $this->subscribe($user, 2990);
        $html = (new BankTransferInstructionsMail($this->paymentOf($organization), 'Lapispro Pro'))->render();

        $this->assertStringNotContainsString('antes de', $html);
        $this->assertStringContainsString('20 % de desconto', $html);
    }

    #[Test]
    public function without_a_configured_instant_whoever_already_has_a_seat_keeps_the_old_price(): void
    {
        [, $organization] = $this->founder();
        config(['billing.founder.legacy_until' => null]);

        $this->assertSame(2990, app(CommercialOffer::class)->quoteFor($organization)->cents);
        $this->assertNull(CommercialOffer::legacyUntilLabel());
    }

    #[Test]
    public function a_confirmed_seat_without_money_is_not_a_paid_first_year(): void
    {
        [, $organization] = $this->owner();
        app(FounderSeats::class)->claim($organization);
        app(FounderSeats::class)->confirm($organization);

        $this->assertFalse(app(FounderStanding::class)->for($organization)->hasPaidFirstPeriod);
        $this->assertSame(2990, app(CommercialOffer::class)->quoteFor($organization)->cents);
    }

    #[Test]
    public function a_refunded_first_year_ends_the_condition_and_a_later_subscription_follows_the_offer_in_force(): void
    {
        config(['billing.founder.legacy_until' => '2027-02-15 00:00:00']);
        [$user, $organization] = $this->founder();
        $this->travelTo(Carbon::parse('2027-02-05 10:00', 'Europe/Lisbon'));

        app(CorrectSubscriptionPayment::class)->refund($this->paymentOf($organization), $organization, $this->operator(), 'Livre resolução.');

        $this->assertFalse(app(FounderStanding::class)->for($organization)->isMember);
        $this->assertSame(0, FounderSeat::query()->count());
        $this->assertSame(250, app(FounderAvailability::class)->remaining());

        // Campanha aberta, já depois do instante de corte: adesão nova, sem o regime antigo.
        $this->travelTo(Carbon::parse('2027-03-01 10:00', 'Europe/Lisbon'));
        $this->subscribe($user, 2990)->assertSessionHasNoErrors();
        $this->confirm($this->paymentOf($organization), $organization, Carbon::now());

        $this->assertSame(1, FounderSeat::query()->count());
        $this->assertSame(3992, app(CommercialOffer::class)->quoteFor($organization)->cents);
    }

    #[Test]
    public function a_first_year_refunded_after_the_campaign_frees_the_seat_and_pays_the_regular_price(): void
    {
        [, $organization] = $this->founder();
        $this->travelTo(Carbon::parse('2027-04-10 10:00', 'Europe/Lisbon'));

        app(CorrectSubscriptionPayment::class)->refund($this->paymentOf($organization), $organization, $this->operator(), 'Devolvido ao cliente.');

        $this->assertFalse(app(FounderStanding::class)->for($organization)->isMember);
        $this->assertSame(0, FounderSeat::query()->count());
        $this->assertSame(4990, app(CommercialOffer::class)->quoteFor($organization)->cents);
    }

    #[Test]
    public function a_manual_founder_payment_requires_its_period(): void
    {
        [, $organization] = $this->founder();
        $data = ['amount' => '30,00', 'currency' => 'EUR', 'status' => 'paid', 'paid_at' => now()->toDateString(), 'commercial_condition' => 'founder'];

        $this->actingAs($this->operator())->post("/admin/commercial/{$organization->ulid}/payments", $data)
            ->assertSessionHasErrors(['period_starts_at', 'period_ends_at']);

        // Sem escolher a condição, conta a da subscrição.
        $this->provisionPro($organization);
        $this->actingAs($this->operator())->post("/admin/commercial/{$organization->ulid}/payments", ['commercial_condition' => ''] + $data)
            ->assertSessionHasErrors('period_ends_at');
    }

    #[Test]
    public function refunding_a_duplicate_payment_keeps_the_benefit_and_the_seat(): void
    {
        [, $organization] = $this->founder();
        $covered = Carbon::instance(app(FounderStanding::class)->for($organization)->coveredUntil);
        $duplicate = $this->recordManually($organization, '29,90', CommercialCondition::Founder);

        app(CorrectSubscriptionPayment::class)->refund($duplicate, $organization, $this->operator(), 'Pago em duplicado.');

        $standing = app(FounderStanding::class)->for($organization);
        $this->assertTrue($standing->hasRenewalDiscount);
        $this->assertSame($covered->toDateString(), $standing->coveredUntil?->toDateString());
        $this->assertSame(1, FounderSeat::query()->count());
        $this->assertSame(3992, app(CommercialOffer::class)->quoteFor($organization)->cents);
    }

    #[Test]
    public function a_complement_without_dates_does_not_add_a_year(): void
    {
        [, $organization] = $this->founder();
        $covered = Carbon::instance(app(FounderStanding::class)->for($organization)->coveredUntil);

        $this->recordManually($organization, '1,00');

        $this->assertSame($covered->toDateString(), app(FounderStanding::class)->for($organization)->coveredUntil?->toDateString());
    }

    #[Test]
    public function a_non_founder_with_an_undated_manual_payment_is_not_asked_to_pay_twice(): void
    {
        $this->travelTo(Carbon::parse('2027-05-01 10:00', 'Europe/Lisbon'));
        [$user, $organization] = $this->owner();
        $this->recordManually($organization, '49,90');

        $this->subscribe($user, 4990)->assertSessionHasErrors('checkout');

        $this->assertNull(SubscriptionPayment::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())->where('status', PaymentStatus::Pending)->first());
    }

    #[Test]
    public function a_manual_renewal_without_period_dates_never_loses_the_benefit(): void
    {
        [, $organization] = $this->founder();
        $covered = Carbon::instance(app(FounderStanding::class)->for($organization)->coveredUntil);
        $this->travelTo($covered->copy()->subDays(2));

        $this->actingAs($this->operator())->post("/admin/commercial/{$organization->ulid}/payments", [
            'amount' => '39,92', 'currency' => 'EUR', 'status' => 'paid', 'paid_at' => now()->toDateString(),
        ])->assertRedirect()->assertSessionHasNoErrors();

        // A conta ainda está no Base gratuito: a condição promocional não se copia para o pagamento.
        $recorded = $this->paymentOf($organization);
        $this->assertSame(PaymentStatus::Paid, $recorded->status);
        $this->assertNull($recorded->commercial_condition);
        $this->assertNull($recorded->period_ends_at);

        $standing = app(FounderStanding::class)->for($organization);
        $this->assertTrue($standing->hasRenewalDiscount);
        $this->assertSame($covered->copy()->addYear()->toDateString(), $standing->coveredUntil?->toDateString());
    }

    #[Test]
    public function outside_the_renewal_window_no_second_reference_is_issued(): void
    {
        [$user, $organization] = $this->founder();
        $requests = SubscriptionPayment::withoutGlobalScope('organization')->count();

        $this->subscribe($user, 3992)->assertSessionHasErrors('checkout');
        $this->assertSame($requests, SubscriptionPayment::withoutGlobalScope('organization')->count());

        $this->actingAs($user)->get('/settings/plan/checkout')
            ->assertInertia(fn ($page) => $page->whereNot('paidUntil', null));
        $this->actingAs($user)->get('/settings/plan')
            ->assertInertia(fn ($page) => $page->where('subscribe', null));

        // Na janela pede-se uma, e só uma, mesmo carregando duas vezes.
        $covered = Carbon::instance(app(FounderStanding::class)->for($organization)->coveredUntil);
        $this->travelTo($covered->copy()->subDays(20));
        $this->subscribe($user, 3992)->assertSessionHasNoErrors();
        $this->subscribe($user, 3992)->assertSessionHasNoErrors();
        $this->assertSame($requests + 1, SubscriptionPayment::withoutGlobalScope('organization')->count());

        $this->confirm($this->paymentOf($organization), $organization, Carbon::now());
        $this->subscribe($user, 3992)->assertSessionHasErrors('checkout');
    }

    #[Test]
    public function an_expired_reservation_that_returns_gets_a_live_seat_and_one_reference(): void
    {
        [$user, $organization] = $this->owner();
        $this->subscribe($user, 2990);

        $this->travelTo(Carbon::now()->addDays(20));
        $this->subscribe($user, 2990)->assertSessionHasNoErrors();
        $second = $this->paymentOf($organization);
        $this->assertTrue(app(FounderSeats::class)->seatOf($organization)?->isHolding());

        $this->subscribe($user, 2990)->assertSessionHasNoErrors();
        $this->assertSame($second->provider_reference, $this->paymentOf($organization)->provider_reference);
    }

    #[Test]
    public function an_expired_reservation_returning_to_a_full_campaign_is_not_offered_the_founder_price(): void
    {
        config(['billing.founder.seats' => 1]);
        [$user] = $this->owner();
        $this->subscribe($user, 2990);

        $this->travelTo(Carbon::now()->addDays(20));
        $this->occupySeats(1);

        $this->subscribe($user, 4990)->assertSessionHasNoErrors();
        $this->assertSame(4990, $this->paymentOf($user->personalOrganization()->fresh())->amount_cents);
    }

    #[Test]
    public function confirming_an_old_request_never_creates_a_251st_founder(): void
    {
        config(['billing.founder.seats' => 1]);
        [$user, $organization] = $this->owner();
        $this->subscribe($user, 2990);
        $request = $this->paymentOf($organization);

        $this->travelTo(Carbon::now()->addDays(20));
        $this->occupySeats(1);

        try {
            $this->confirm($request, $organization, Carbon::now()->subDays(19));
            $this->fail('confirmou um fundador sem lugar');
        } catch (CheckoutUnavailable) {
        }

        $this->assertSame(1, FounderSeat::query()->count());
        $this->assertSame(PaymentStatus::Pending, $request->fresh()->status);
    }

    #[Test]
    public function an_account_marked_by_the_operator_before_the_instant_keeps_the_old_condition(): void
    {
        config(['billing.founder.legacy_until' => '2027-02-15 00:00:00']);
        [, $organization] = $this->owner();
        $this->provisionPro($organization);
        $subscription = OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())->latest('id')->firstOrFail();
        app(SetCommercialCondition::class)->set($subscription, $organization, $this->operator(), CommercialCondition::Founder);

        $this->travelTo(Carbon::parse('2027-03-01 10:00', 'Europe/Lisbon'));
        $quote = app(CommercialOffer::class)->quoteFor($organization);

        $this->assertSame(2990, $quote->cents);
        $this->assertSame(Quote::FOUNDER_RENEWAL, $quote->kind);
        $this->assertSame(0, FounderSeat::query()->count());
    }

    #[Test]
    public function a_renewal_paid_with_a_voucher_is_still_a_consecutive_renewal(): void
    {
        [$user, $organization] = $this->founder();
        $covered = Carbon::instance(app(FounderStanding::class)->for($organization)->coveredUntil);
        $this->travelTo($covered->copy()->subDays(5));
        $voucher = Voucher::create([
            'code' => 'LPRO-RENO-2027', 'label' => 'Exemplo', 'benefit_type' => VoucherBenefitType::PercentDiscount,
            'benefit_percent' => 50,
        ]);

        $this->actingAs($user)->post('/settings/plan/checkout', $this->billingData() + [
            'quoted_price_cents' => 3992, 'voucher_code' => $voucher->code,
        ])->assertSessionHasNoErrors();

        $request = $this->paymentOf($organization);
        $this->assertSame(2495, $request->amount_cents);
        $this->assertTrue($request->metadata[FounderStanding::RENEWAL_FLAG]);
    }

    // ------------------------------------------------------- email e IA

    #[Test]
    public function the_payment_email_states_what_the_founder_price_covers(): void
    {
        [$user, $organization] = $this->owner();
        $this->subscribe($user, 2990);

        $html = (new BankTransferInstructionsMail($this->paymentOf($organization), 'Lapispro Pro'))->render();

        $this->assertStringContainsString('29,90', $html);
        $this->assertStringContainsString('primeiros 12 meses', $html);
        $this->assertStringContainsString('20 % de desconto', $html);
    }

    #[Test]
    #[DataProvider('aiStates')]
    public function the_ai_notice_follows_the_server_suspension(bool $allowed, array $on, bool $strategies, bool $reports, string $notice, string $suffix): void
    {
        config(['lapis.ai.driver' => 'fake']);
        $this->allowExternalAi($allowed);
        // Os testes ligam todas as funcionalidades (AllAiFeaturesOn); aqui valem os interruptores reais.
        $this->app->bind(AiFeatureSwitches::class, AiFeatureSwitches::class);
        foreach ($on as $useCase) {
            app(AiFeatureSwitches::class)->set($useCase, true);
        }

        $offer = app(CommercialOffer::class)->publicPayload();
        $listed = (string) collect(LandingSeo::featureList())->first(fn (string $line): bool => str_starts_with($line, 'IA '));

        $this->assertSame($notice, $offer['aiNotice']);
        $this->assertSame($strategies, $offer['aiStrategies']);
        $this->assertSame($reports, $offer['aiReports']);
        $this->assertSame($strategies && $reports, $offer['aiAvailable']);
        $this->assertSame('IA pedagógica de apoio à decisão do professor'.$suffix, $listed);
    }

    /** @return array<string, array{bool, list<AiUseCase>, bool, bool, string, string}> */
    public static function aiStates(): array
    {
        $strategies = AiUseCase::PedagogicalStrategySuggestion;
        $rewrite = AiUseCase::ReportSectionRewrite;
        $help = AiUseCase::HelpAnswer;
        $off = ' (temporariamente indisponível)';
        $part = ' (disponível em parte)';

        return [
            'suspensa' => [false, [$strategies, $rewrite, $help], false, false, CommercialOffer::AI_SUSPENDED_NOTICE, $off],
            'ligada sem funcionalidades' => [true, [], false, false, CommercialOffer::AI_SUSPENDED_NOTICE, $off],
            'só o assistente de ajuda' => [true, [$help], false, false, CommercialOffer::AI_PEDAGOGICAL_SUSPENDED_NOTICE, $off],
            'só redação' => [true, [$rewrite], false, true, CommercialOffer::AI_PARTIAL_NOTICE, $part],
            'só estratégias' => [true, [$help, $strategies], true, false, CommercialOffer::AI_PARTIAL_NOTICE, $part],
            'só análises' => [true, [AiUseCase::AssessmentAnalysis], false, false, CommercialOffer::AI_PARTIAL_NOTICE, $off],
            'estratégias e redação sem assistente' => [true, [$strategies, $rewrite], true, true, CommercialOffer::AI_EXPERIMENTAL_NOTICE, ''],
        ];
    }

    /** Só o interruptor é simulado: `readyToServe()` corre de verdade e continua a perguntar pelo fornecedor. */
    private function allowExternalAi(bool $allowed): void
    {
        $mock = Mockery::mock(AiExternalCommunication::class, [app(AiTextProviders::class)])->makePartial();
        $mock->shouldReceive('allowed')->andReturn($allowed);
        $this->app->instance(AiExternalCommunication::class, $mock);
    }

    #[Test]
    public function the_ai_is_not_announced_without_a_configured_provider(): void
    {
        config(['lapis.ai.driver' => null]);
        $this->allowExternalAi(true);

        $this->assertSame(CommercialOffer::AI_SUSPENDED_NOTICE, app(CommercialOffer::class)->aiNotice());
    }

    // ------------------------------------------------------- fonte única

    /**
     * Um preço, um prazo ou o número de lugares escritos fora de
     * `config/billing.php` são uma segunda fonte, que um dia vai discordar.
     */
    #[Test]
    public function no_price_or_campaign_date_is_written_outside_the_billing_config(): void
    {
        $forbidden = '/(?:29|39|44|49)[,.](?:90|92) ?€|\b(?:2990|3990|3992|4490|4990)\b|\'(?:29|39|44|49)\.90\'|31 de (?:dezembro|março) de 20(?:26|27)|\b31\/(?:12\/2026|03\/2027)|FOUNDER_(?:PRICE|DEADLINE|SEATS)|primeiros 250/u';
        $roots = [
            'app/Support/Commercial', 'app/Support/Seo', 'app/Actions/Commercial', 'app/Http', 'app/Mail',
            'resources/js/components', 'resources/js/pages', 'resources/js/layouts', 'resources/views',
        ];
        $offenders = [];

        foreach ($roots as $root) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($root), RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
                if (str_contains($file->getFilename(), '.test.')) {
                    continue;
                }

                // Os comentários contam a história; o que se mede é o que corre.
                $code = preg_replace(['#/\*.*?\*/#s', '#<!--.*?-->#s', '#\{\{--.*?--\}\}#s', '#^\s*//.*$#m'], '', (string) file_get_contents($file->getPathname()));

                if (preg_match($forbidden, (string) $code, $match) === 1) {
                    $offenders[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname()).': '.$match[0];
                }
            }
        }

        $this->assertSame([], $offenders);
    }

    #[Test]
    public function public_pages_never_announce_the_old_deadline(): void
    {
        foreach (['/', '/planos', '/funcionalidades', '/seguranca', '/termos'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();

            $this->assertStringNotContainsString('31 de dezembro de 2026', (string) $html, $path);
            $this->assertStringNotContainsString('44,90', (string) $html, $path);
        }
    }

    // ------------------------------------------------------------ helpers

    /** @return array{User, Organization} */
    private function owner(): array
    {
        $user = User::factory()->create();

        return [$user, $user->personalOrganization()->fresh()];
    }

    /**
     * Um fundador com o primeiro ano pago.
     *
     * @return array{User, Organization}
     */
    private function founder(): array
    {
        [$user, $organization] = $this->owner();
        $this->subscribe($user, 2990)->assertSessionHasNoErrors();
        $this->confirm($this->paymentOf($organization), $organization, Carbon::now());

        return [$user, $organization];
    }

    private function confirm(SubscriptionPayment $request, Organization $organization, Carbon $paidAt): SubscriptionPayment
    {
        $operator = User::factory()->create();
        $operator->forceFill(['is_platform_admin' => true])->save();

        return app(ConfirmBankTransferRequest::class)->confirm($request, $organization, $operator, $request->amount_cents, $paidAt);
    }

    private function provisionPro(Organization $organization): void
    {
        $operator = User::factory()->create();
        $operator->forceFill(['is_platform_admin' => true])->save();

        $this->actingAs($operator)->post("/admin/accounts/{$organization->ulid}/plan", ['plan_key' => 'pro'])->assertSessionHasNoErrors();
    }

    private function recordManually(Organization $organization, string $amount, ?CommercialCondition $condition = null): SubscriptionPayment
    {
        $this->actingAs($this->operator())->post("/admin/commercial/{$organization->ulid}/payments", array_filter([
            'amount' => $amount, 'currency' => 'EUR', 'status' => 'paid', 'paid_at' => now()->toDateString(),
            'commercial_condition' => $condition?->value,
            // Um duplicado regista o mesmo período que o original.
            ...($condition === CommercialCondition::Founder ? [
                'period_starts_at' => $this->paymentOf($organization)->period_starts_at?->toDateString(),
                'period_ends_at' => $this->paymentOf($organization)->period_ends_at?->toDateString(),
            ] : []),
        ]))->assertRedirect()->assertSessionHasNoErrors();

        return $this->paymentOf($organization);
    }

    private function operator(): User
    {
        $operator = User::factory()->create();
        $operator->forceFill(['is_platform_admin' => true])->save();

        return $operator;
    }

    private function occupySeats(int $count): void
    {
        $seats = app(FounderSeats::class);

        DB::transaction(function () use ($seats, $count): void {
            foreach (range(1, $count) as $ignored) {
                $organization = User::factory()->create()->personalOrganization()->fresh();
                $seats->claim($organization);
                $seats->confirm($organization);
            }
        });
    }

    private function subscribe(User $user, ?int $quoted): TestResponse
    {
        return $this->actingAs($user)->post('/settings/plan/checkout', $this->billingData() + ['quoted_price_cents' => $quoted]);
    }

    /** @return array<string, string> */
    private function billingData(): array
    {
        return [
            'name' => 'Professora Exemplo',
            'address_line1' => 'Rua das Escolas, 12',
            'postal_code' => '1700-001',
            'city' => 'Lisboa',
            'country' => 'PT',
            'email' => 'faturacao@exemplo.pt',
        ];
    }

    private function paymentOf(Organization $organization): ?SubscriptionPayment
    {
        return SubscriptionPayment::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->latest('id')
            ->first();
    }
}
