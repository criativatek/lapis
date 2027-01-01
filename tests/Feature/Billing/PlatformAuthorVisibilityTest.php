<?php

namespace Tests\Feature\Billing;

use App\Actions\Commercial\ConfirmBankTransferRequest;
use App\Actions\Commercial\CorrectSubscriptionPayment;
use App\Actions\Commercial\RecordSubscriptionPayment;
use App\Actions\Commercial\RedeemVoucher;
use App\Actions\Commercial\ReleaseVoucherRedemption;
use App\Actions\Commercial\SetCommercialCondition;
use App\Models\AuditEvent;
use App\Models\CommercialCondition;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PaymentMethod;
use App\Models\PaymentStatus;
use App\Models\Plan;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherBenefitType;
use App\Models\VoucherRedemption;
use App\Support\Audit\PlatformAuthorship;
use App\Support\Commercial\FounderSeats;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Nenhum utilizador vê o nome de um administrador da plataforma como autor.
 *
 * Fora do Backoffice, os atos da plataforma aparecem «por Lapispro»; o autor
 * real fica no trilho e no Backoffice. Quem é da organização continua
 * identificado.
 */
class PlatformAuthorVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_NAME = 'Operadora Distintiva da Plataforma';

    private const ADMIN_EMAIL = 'operadora.distintiva@example.invalid';

    private Organization $organization;

    private User $owner;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        config([
            'billing.bank_transfer.window_days' => 15,
            'billing.founder.price_cents' => 2990,
            'billing.founder.seats' => 250,
            'billing.founder.deadline' => '2027-03-31',
        ]);

        $this->travelTo(Carbon::parse('2026-06-01 10:00'));

        $this->owner = User::factory()->withoutOrganization()->create(['name' => 'Responsável da Escola']);
        $this->organization = Organization::factory()->institutional()->create(['owner_id' => $this->owner->id]);
        $this->organization->members()->attach($this->owner, ['joined_at' => now()]);

        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organization->id,
            'plan_id' => Plan::where('key', 'institutional')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::now(),
        ]);

        $this->admin = User::factory()->create(['name' => self::ADMIN_NAME, 'email' => self::ADMIN_EMAIL]);
        $this->admin->forceFill(['is_platform_admin' => true])->save();
    }

    #[Test]
    public function payments_recorded_refunded_and_voided_by_the_platform_read_lapispro(): void
    {
        $paid = $this->recordPayment(PaymentStatus::Paid);
        app(CorrectSubscriptionPayment::class)->refund($paid, $this->organization, $this->admin, 'Livre resolução.');
        $pending = $this->recordPayment(PaymentStatus::Pending);
        app(CorrectSubscriptionPayment::class)->void($pending, $this->organization, $this->admin, 'Registado em duplicado.');

        $this->assertReadsAsPlatform(
            'commercial.payment_recorded',
            'commercial.payment_refunded',
            'commercial.payment_voided',
        );
        $this->assertBackofficeShowsTheAdmin(
            'commercial.payment_recorded',
            'commercial.payment_refunded',
            'commercial.payment_voided',
        );
    }

    #[Test]
    public function the_commercial_condition_reads_lapispro(): void
    {
        $subscription = OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->id)->firstOrFail();

        app(SetCommercialCondition::class)->set($subscription, $this->organization, $this->admin, CommercialCondition::Promotional);

        $this->assertReadsAsPlatform('commercial.condition_set');
        $this->assertBackofficeShowsTheAdmin('commercial.condition_set');
    }

    #[Test]
    public function a_confirmed_transfer_with_seat_and_voucher_reads_lapispro(): void
    {
        $request = $this->pendingRequest(CommercialCondition::Founder);
        app(FounderSeats::class)->claim($this->organization, $request, $this->owner);

        $this->travelTo(Carbon::parse('2026-07-15 10:00'));
        app(ConfirmBankTransferRequest::class)->confirm($request, $this->organization, $this->admin, 2990, Carbon::now(), true);

        $redemption = $this->reservedVoucher();
        app(RedeemVoucher::class)->confirm($redemption, $this->admin);

        $this->assertReadsAsPlatform(
            'commercial.expired_request_confirmed',
            'commercial.founder_seat_confirmed',
            'commercial.payment_voided',
            'commercial.payment_recorded',
            'commercial.voucher_confirmed',
        );
    }

    #[Test]
    public function seat_and_voucher_releases_by_the_platform_read_lapispro(): void
    {
        app(FounderSeats::class)->claim($this->organization, null, $this->owner);
        app(FounderSeats::class)->release($this->organization, 'Conta de teste.', $this->admin);
        app(ReleaseVoucherRedemption::class)->release($this->reservedVoucher(), $this->organization, 'Código desativado.', $this->admin);

        $this->assertReadsAsPlatform('commercial.founder_seat_released', 'commercial.voucher_reservation_released');
        $this->assertBackofficeShowsTheAdmin('commercial.founder_seat_released', 'commercial.voucher_reservation_released');
    }

    #[Test]
    public function plan_changes_suspension_and_account_administration_read_lapispro(): void
    {
        $account = '/admin/accounts/'.$this->organization->ulid;

        $this->actingAs($this->admin)->post($account.'/plan', ['plan_key' => 'institutional'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($account.'/suspend')->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($account.'/reactivate')->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($account.'/test-account', ['is_test_account' => true])->assertSessionHasNoErrors();

        $this->assertReadsAsPlatform(
            'admin.plan_changed',
            'admin.subscription_suspended',
            'admin.subscription_reactivated',
            'admin.test_account_marked',
        );
        $this->assertBackofficeShowsTheAdmin(
            'admin.plan_changed',
            'admin.subscription_suspended',
            'admin.subscription_reactivated',
        );
    }

    #[Test]
    public function the_technical_access_start_and_end_read_as_support(): void
    {
        $this->admin->forceFill(['is_support_technician' => true])->save();

        $this->actingAs($this->admin)->post('/admin/accounts/'.$this->organization->ulid.'/impersonate', [
            'category' => 'technical_assistance',
        ])->assertRedirect('/dashboard');
        $this->post('/impersonate/stop')->assertRedirect('/admin');

        [$events, $content] = $this->organizationActivity();

        foreach (['admin.impersonation_started', 'admin.impersonation_stopped'] as $name) {
            $this->assertSame(PlatformAuthorship::SUPPORT_AUTHOR, $events->firstWhere('event', $name)['causer'], $name);
            $this->assertSame($this->admin->id, $this->trail($name)->causer_id);
        }

        $this->assertStringNotContainsString(self::ADMIN_NAME, $content);
        $this->assertStringNotContainsString(self::ADMIN_EMAIL, $content);
    }

    #[Test]
    public function members_of_the_organization_stay_identified_in_shared_events(): void
    {
        $seats = app(FounderSeats::class);
        $seats->claim($this->organization, null, $this->owner);
        $seats->release($this->organization, 'Desistência.', $this->owner);
        app(ReleaseVoucherRedemption::class)->release($this->reservedVoucher(), $this->organization, 'Pedido substituído.', $this->owner);
        app(CorrectSubscriptionPayment::class)->void($this->pendingRequest(), $this->organization, $this->owner, 'Novo pedido.');

        [$events] = $this->organizationActivity();

        foreach ([
            'commercial.founder_seat_claimed',
            'commercial.founder_seat_released',
            'commercial.voucher_reserved',
            'commercial.voucher_reservation_released',
            'commercial.payment_voided',
        ] as $name) {
            $this->assertSame($this->owner->name, $events->firstWhere('event', $name)['causer'], $name);
        }
    }

    #[Test]
    public function a_platform_admin_who_belongs_to_the_organization_acts_as_its_user(): void
    {
        $this->organization->members()->attach($this->admin, ['joined_at' => now()]);

        app(FounderSeats::class)->claim($this->organization, null, $this->admin);

        [$events] = $this->organizationActivity();

        $this->assertSame(self::ADMIN_NAME, $events->firstWhere('event', 'commercial.founder_seat_claimed')['causer']);
    }

    // ------------------------------------------------------------ helpers

    private function assertReadsAsPlatform(string ...$names): void
    {
        [$events, $content] = $this->organizationActivity();

        foreach ($names as $name) {
            $byAdmin = AuditEvent::query()->withoutGlobalScope('organization')
                ->where('event', $name)->where('causer_id', $this->admin->id)->pluck('ulid');

            $this->assertNotEmpty($byAdmin, "{$name}: o autor real tem de ficar no trilho.");

            foreach ($events->whereIn('ulid', $byAdmin) as $event) {
                $this->assertSame(PlatformAuthorship::AUTHOR, $event['causer'], $name);
            }

            $this->assertCount($byAdmin->count(), $events->whereIn('ulid', $byAdmin), $name);
        }

        $this->assertStringNotContainsString(self::ADMIN_NAME, $content);
        $this->assertStringNotContainsString(self::ADMIN_EMAIL, $content);
    }

    private function assertBackofficeShowsTheAdmin(string ...$names): void
    {
        $this->actingAs($this->admin)->get('/admin/commercial/'.$this->organization->ulid)
            ->assertInertia(fn (Assert $page) => $page->where('audit', function ($entries) use ($names): bool {
                foreach ($names as $name) {
                    $this->assertSame(self::ADMIN_NAME, collect($entries)->firstWhere('event', $name)['causer'] ?? null, $name);
                }

                return true;
            }));
    }

    /** @return array{Collection<int, array<string, mixed>>, string} */
    private function organizationActivity(): array
    {
        $response = $this->actingAs($this->owner)->withSession(['organization_id' => $this->organization->id])
            ->get('/activity/organization');
        $response->assertOk();

        return [collect($response->viewData('page')['props']['events']), (string) $response->getContent()];
    }

    private function trail(string $event): AuditEvent
    {
        return AuditEvent::query()->withoutGlobalScope('organization')->where('event', $event)->sole();
    }

    private function recordPayment(PaymentStatus $status): SubscriptionPayment
    {
        return app(RecordSubscriptionPayment::class)->record(
            organization: $this->organization,
            operator: $this->admin,
            amountCents: 1000,
            status: $status,
            paidAt: $status === PaymentStatus::Paid ? Carbon::now() : null,
        );
    }

    private function pendingRequest(?CommercialCondition $condition = null): SubscriptionPayment
    {
        return SubscriptionPayment::withoutGlobalScope('organization')->create([
            'organization_id' => $this->organization->getKey(),
            'amount_cents' => 2990,
            'currency' => 'EUR',
            'status' => PaymentStatus::Pending,
            'method' => PaymentMethod::BankTransfer,
            'provider' => 'bank_transfer',
            'provider_reference' => 'LPRO-'.strtoupper(Str::random(6)),
            'commercial_condition' => $condition,
            'expires_at' => Carbon::now()->addDays(15)->endOfDay(),
            'metadata' => ['plan_key' => 'pro'],
        ]);
    }

    private function reservedVoucher(): VoucherRedemption
    {
        $voucher = Voucher::create([
            'code' => 'EXEMPLO-'.strtoupper(Str::random(6)),
            'label' => 'Código fictício',
            'benefit_type' => VoucherBenefitType::PercentDiscount,
            'benefit_percent' => 50,
        ]);

        return app(CurrentOrganization::class)->runFor($this->organization, fn () => app(RedeemVoucher::class)->reserve(
            $voucher,
            $this->organization,
            $this->owner,
            Plan::where('key', 'pro')->firstOrFail(),
            4990,
            Carbon::now()->addDays(15)->endOfDay(),
        ));
    }
}
