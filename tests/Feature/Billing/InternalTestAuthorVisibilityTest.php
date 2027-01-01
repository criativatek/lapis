<?php

namespace Tests\Feature\Billing;

use App\Actions\Commercial\ConfirmBankTransferRequest;
use App\Actions\Commercial\CorrectSubscriptionPayment;
use App\Actions\Commercial\RedeemVoucher;
use App\Models\AuditEvent;
use App\Models\CommercialCondition;
use App\Models\DataExport;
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
use App\Support\Commercial\FounderSeats;
use App\Support\Commercial\InternalTestAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use ZipArchive;

/**
 * Quem marcou um pedido como teste interno é da plataforma.
 *
 * Fora do Backoffice — a auditoria da organização e a exportação dos dados da
 * conta — a marca e as libertações que ela origina aparecem «por Lapispro»: nem
 * o nome, nem o email, nem o id do administrador. No Backoffice o autor real
 * continua à vista. Os restantes atos da plataforma seguem a mesma regra
 * (`PlatformAuthorVisibilityTest`).
 */
class InternalTestAuthorVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_NAME = 'Operadora Distintiva da Plataforma';

    private const ADMIN_EMAIL = 'operadora.distintiva@example.invalid';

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
    }

    #[Test]
    public function the_organization_audit_shows_lapispro_and_no_administrator_identifier(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $admin = $this->admin();
        $request = $this->pendingRequestWithSeat($organization);

        app(CorrectSubscriptionPayment::class)->markInternalTest($request, $organization, $admin, 'Ensaio da equipa.');

        $response = $this->actingAs($owner)->withSession(['organization_id' => $organization->id])->get('/activity/organization');
        $response->assertOk();

        $events = collect($response->viewData('page')['props']['events']);
        $platform = $events->filter(fn (array $event): bool => in_array($event['event'], [
            'commercial.payment_marked_internal_test',
            'commercial.founder_seat_released',
        ], true));

        $this->assertCount(2, $platform);

        foreach ($platform as $event) {
            $this->assertSame(InternalTestAudit::PLATFORM_AUTHOR, $event['causer'], $event['event']);
            $this->assertSame(['ulid', 'event', 'summary', 'causer', 'technical_access', 'subject_type', 'at'], array_keys($event));
        }

        $this->assertStringNotContainsString(self::ADMIN_NAME, $response->getContent());
        $this->assertStringNotContainsString(self::ADMIN_EMAIL, $response->getContent());
        $this->assertStringNotContainsString('"causer_id"', $response->getContent());

        // O autor real continua gravado.
        $this->assertSame($admin->getKey(), AuditEvent::query()->withoutGlobalScope('organization')
            ->where('event', 'commercial.payment_marked_internal_test')->sole()->causer_id);
        $this->assertSame($request->ulid, AuditEvent::query()->withoutGlobalScope('organization')
            ->where('event', 'commercial.founder_seat_released')->sole()->properties[InternalTestAudit::CONTEXT_KEY]);
    }

    #[Test]
    public function an_ordinary_void_by_the_platform_also_reads_lapispro(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $admin = $this->admin();
        $request = $this->pendingRequestWithSeat($organization);

        // Uma anulação comum, que não é um teste interno.
        app(CorrectSubscriptionPayment::class)->void($request, $organization, $admin, 'Registado em duplicado.');

        $events = collect($this->actingAs($owner)->withSession(['organization_id' => $organization->id])
            ->get('/activity/organization')->viewData('page')['props']['events']);

        $this->assertSame(InternalTestAudit::PLATFORM_AUTHOR, $events->firstWhere('event', 'commercial.payment_voided')['causer']);
    }

    #[Test]
    public function the_voucher_reservation_released_by_the_mark_also_reads_lapispro(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $admin = $this->admin();
        $request = $this->pendingRequestWithVoucher($organization, $owner);

        app(CorrectSubscriptionPayment::class)->markInternalTest($request, $organization, $admin, 'Ensaio da equipa.');

        $response = $this->actingAs($owner)->withSession(['organization_id' => $organization->id])->get('/activity/organization');
        $released = collect($response->viewData('page')['props']['events'])->firstWhere('event', 'commercial.voucher_reservation_released');

        $this->assertNotNull($released);
        $this->assertSame(InternalTestAudit::PLATFORM_AUTHOR, $released['causer']);
        $this->assertStringNotContainsString(self::ADMIN_NAME, $response->getContent());

        $event = AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'commercial.voucher_reservation_released')->sole();
        $this->assertSame($request->ulid, $event->properties[InternalTestAudit::CONTEXT_KEY]);
        $this->assertSame($admin->getKey(), $event->causer_id);

        // E no Backoffice, a mesma libertação com o autor real.
        $this->actingAs($admin)->get('/admin/commercial/'.$organization->ulid)
            ->assertInertia(fn (Assert $page) => $page->where('audit', fn ($events): bool => collect($events)->contains(
                fn (array $entry): bool => $entry['event'] === 'commercial.voucher_reservation_released' && $entry['causer'] === self::ADMIN_NAME,
            )));
    }

    #[Test]
    public function a_seat_released_by_the_platform_for_another_reason_also_reads_lapispro(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();
        $admin = $this->admin();
        $request = $this->pendingRequestWithSeat($organization);

        // Um primeiro ano de Fundador pago e depois reembolsado: o lugar é libertado
        // por outra razão que não um teste interno.
        $paid = app(ConfirmBankTransferRequest::class)->confirm($request, $organization, $admin, 2990, Carbon::now());
        app(CorrectSubscriptionPayment::class)->refund($paid, $organization, $admin, 'Livre resolução.');

        $events = collect($this->actingAs($owner)->withSession(['organization_id' => $organization->id])
            ->get('/activity/organization')->viewData('page')['props']['events']);
        $released = $events->firstWhere('event', 'commercial.founder_seat_released');

        $this->assertNotNull($released);
        $this->assertSame(InternalTestAudit::PLATFORM_AUTHOR, $released['causer']);
    }

    #[Test]
    public function a_mark_from_the_console_also_reads_lapispro(): void
    {
        [$organization, $owner] = $this->institutionalOrganization();

        app(CorrectSubscriptionPayment::class)->markInternalTest($this->pendingRequestWithSeat($organization), $organization, null, 'Ensaio da equipa.', 'console');

        $events = collect($this->actingAs($owner)->withSession(['organization_id' => $organization->id])
            ->get('/activity/organization')->viewData('page')['props']['events']);

        $this->assertSame(InternalTestAudit::PLATFORM_AUTHOR, $events->firstWhere('event', 'commercial.payment_marked_internal_test')['causer']);
    }

    #[Test]
    public function the_account_export_carries_no_administrator_identifier(): void
    {
        Storage::fake('local');
        [$organization, $owner] = $this->institutionalOrganization();
        app(CorrectSubscriptionPayment::class)->markInternalTest($this->pendingRequestWithSeat($organization), $organization, $this->admin(), 'Ensaio da equipa.');

        $this->actingAs($owner)->withSession(['organization_id' => $organization->id])->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $owner->id)->firstOrFail();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($export->disk_path)) === true);

        $this->assertStringContainsString('commercial.payment_marked_internal_test', (string) $zip->getFromName('configuracao/auditoria.csv'));

        for ($index = 0; $index < $zip->numFiles; $index++) {
            foreach ($this->readableParts((string) $zip->getNameIndex($index), (string) $zip->getFromIndex($index)) as $part => $content) {
                $this->assertStringNotContainsString(self::ADMIN_NAME, $content, $part);
                $this->assertStringNotContainsString(self::ADMIN_EMAIL, $content, $part);
            }
        }

        $zip->close();
    }

    #[Test]
    public function the_backoffice_shows_the_real_author(): void
    {
        [$organization] = $this->institutionalOrganization();
        $admin = $this->admin();
        app(CorrectSubscriptionPayment::class)->markInternalTest($this->pendingRequestWithSeat($organization), $organization, $admin, 'Ensaio da equipa.');

        $this->actingAs($admin)->get('/admin/commercial/'.$organization->ulid)
            ->assertInertia(fn (Assert $page) => $page
                ->where('payments.0.status_changed_by', self::ADMIN_NAME)
                ->where('audit', fn ($events): bool => collect($events)->contains(
                    fn (array $event): bool => $event['event'] === 'commercial.payment_marked_internal_test' && $event['causer'] === self::ADMIN_NAME,
                ) && collect($events)->contains(
                    fn (array $event): bool => $event['event'] === 'commercial.founder_seat_released' && $event['causer'] === self::ADMIN_NAME,
                )));
    }

    #[Test]
    public function a_release_recorded_before_the_context_key_is_recognised_by_the_neutral_reason(): void
    {
        $legacy = new AuditEvent(['event' => 'commercial.founder_seat_released', 'properties' => ['reason' => 'Pedido de teste interno', 'seat_number' => 3]]);
        $ordinary = new AuditEvent(['event' => 'commercial.founder_seat_released', 'properties' => ['reason' => 'Conta de teste.', 'seat_number' => 4]]);
        $voided = new AuditEvent(['event' => 'commercial.payment_voided', 'properties' => ['reason' => 'Pedido de teste interno']]);

        $this->assertTrue(InternalTestAudit::hidesOperator($legacy));
        $this->assertFalse(InternalTestAudit::hidesOperator($ordinary));
        $this->assertFalse(InternalTestAudit::hidesOperator($voided));
    }

    // ------------------------------------------------------------ fixtures

    private function admin(): User
    {
        $admin = User::factory()->create(['name' => self::ADMIN_NAME, 'email' => self::ADMIN_EMAIL]);
        $admin->forceFill(['is_platform_admin' => true])->save();

        return $admin;
    }

    /** @return array{Organization, User} */
    private function institutionalOrganization(): array
    {
        $owner = User::factory()->withoutOrganization()->create();
        $organization = Organization::factory()->institutional()->create(['owner_id' => $owner->id]);
        $organization->members()->attach($owner, ['joined_at' => now()]);

        OrganizationSubscription::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->id,
            'plan_id' => Plan::where('key', 'institutional')->firstOrFail()->id,
            'status' => SubscriptionStatus::Active,
            'starts_at' => Carbon::now(),
        ]);

        return [$organization, $owner];
    }

    /** Um pedido de transferência pendente que segura um lugar de Membro Fundador. */
    private function pendingRequestWithSeat(Organization $organization): SubscriptionPayment
    {
        $payment = SubscriptionPayment::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->getKey(),
            'amount_cents' => 2990,
            'currency' => 'EUR',
            'status' => PaymentStatus::Pending,
            'method' => PaymentMethod::BankTransfer,
            'provider' => 'bank_transfer',
            'provider_reference' => 'LPRO-'.strtoupper(Str::random(6)),
            'commercial_condition' => CommercialCondition::Founder,
            'expires_at' => Carbon::now()->addDays(15)->endOfDay(),
            'metadata' => ['plan_key' => 'pro'],
        ]);

        $this->assertNotNull(app(FounderSeats::class)->claim($organization, $payment));

        return $payment;
    }

    /** Um pedido de transferência pendente que segura uma reserva de voucher. */
    private function pendingRequestWithVoucher(Organization $organization, User $buyer): SubscriptionPayment
    {
        $voucher = Voucher::create([
            'code' => 'EXEMPLO-AUTOR-50',
            'label' => 'Código fictício',
            'benefit_type' => VoucherBenefitType::PercentDiscount,
            'benefit_percent' => 50,
        ]);
        $redemption = app(RedeemVoucher::class)->reserve(
            $voucher,
            $organization,
            $buyer,
            Plan::where('key', 'pro')->firstOrFail(),
            4990,
            Carbon::now()->addDays(15)->endOfDay(),
        );

        $payment = SubscriptionPayment::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->getKey(),
            'amount_cents' => (int) $redemption->result_price_cents,
            'currency' => 'EUR',
            'status' => PaymentStatus::Pending,
            'method' => PaymentMethod::BankTransfer,
            'provider' => 'bank_transfer',
            'provider_reference' => 'LPRO-'.strtoupper(Str::random(6)),
            'commercial_condition' => CommercialCondition::Voucher,
            'voucher_code' => $voucher->code,
            'expires_at' => Carbon::now()->addDays(15)->endOfDay(),
            'metadata' => ['plan_key' => 'pro'],
        ]);
        $redemption->forceFill(['subscription_payment_id' => $payment->getKey()])->save();

        return $payment;
    }

    /**
     * O texto de um ficheiro da exportação; um `.xlsx` abre-se como zip e devolve
     * cada parte descomprimida.
     *
     * @return array<string, string>
     */
    private function readableParts(string $name, string $bytes): array
    {
        if (! str_ends_with($name, '.xlsx')) {
            return [$name => $bytes];
        }

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, $bytes);
        $inner = new ZipArchive;
        $this->assertTrue($inner->open($path) === true, $name);
        $parts = [];

        for ($index = 0; $index < $inner->numFiles; $index++) {
            $parts[$name.'#'.$inner->getNameIndex($index)] = (string) $inner->getFromIndex($index);
        }

        $inner->close();
        unlink($path);

        return $parts;
    }
}
