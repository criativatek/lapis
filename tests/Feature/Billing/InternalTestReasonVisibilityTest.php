<?php

namespace Tests\Feature\Billing;

use App\Actions\Commercial\CorrectSubscriptionPayment;
use App\Models\AuditEvent;
use App\Models\DataExport;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PaymentMethod;
use App\Models\PaymentStatus;
use App\Models\Plan;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionStatus;
use App\Models\User;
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
 * O motivo de uma marca como teste interno é do Backoffice.
 *
 * Fora do Backoffice — a Atividade da organização, a exportação dos dados da
 * conta, o ecrã do pedido, os emails — o utilizador vê só a indicação neutra
 * «Pedido de teste interno». O motivo escrito pelo operador fica em
 * `status_reason` e em `properties.reason` do evento, e só o Backoffice os mostra.
 */
class InternalTestReasonVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private const REASON = 'Motivo interno distintivo: ensaio do operador ao checkout de fundador.';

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
    public function the_teachers_screen_activity_and_trail_summaries_are_neutral(): void
    {
        $buyer = User::factory()->create();
        $organization = $buyer->personalOrganization();
        $this->actingAs($buyer)->post('/settings/plan/checkout', $this->billing())->assertSessionHasNoErrors();
        $request = $this->requestOf($organization);

        app(CorrectSubscriptionPayment::class)->markInternalTest($request, $organization, $this->admin(), self::REASON);

        // O ecrã do pedido: o estado neutro, nunca o motivo.
        $page = $this->actingAs($buyer)->get('/settings/plan/checkout/'.$request->ulid);
        $page->assertInertia(fn (Assert $assert) => $assert->where('payment.status', 'internal_test'));
        $this->assertStringNotContainsString(self::REASON, $page->getContent());
        $this->assertStringNotContainsString('Motivo interno distintivo', $page->getContent());

        // O plano, o painel e a minha atividade: nada do motivo. (A «Minha atividade»
        // só lista o que a própria pessoa fez — a marca é do operador —, por isso a
        // prova de que o evento aparece neutro é a da auditoria da organização, abaixo.)
        foreach (['/activity', '/settings/plan', '/dashboard'] as $url) {
            $response = $this->actingAs($buyer)->get($url);
            $response->assertOk();
            $this->assertStringNotContainsString('Motivo interno distintivo', $response->getContent(), $url);
        }

        // Todos os resumos do trilho desta conta (a marca e o lugar libertado) são neutros.
        $events = AuditEvent::query()->withoutGlobalScope('organization')->where('organization_id', $organization->getKey())->get();
        $this->assertTrue($events->contains('event', 'commercial.founder_seat_released'));

        foreach ($events as $event) {
            $this->assertStringNotContainsString('Motivo interno distintivo', (string) $event->summary, $event->event);
        }

        $marked = $events->firstWhere('event', 'commercial.payment_marked_internal_test');
        $this->assertSame('Pedido de teste interno', $marked->summary);
        // O motivo fica no trilho, nas propriedades (lidas só pelo Backoffice), e no pedido.
        $this->assertSame(self::REASON, $marked->properties['reason']);
        $this->assertSame(self::REASON, $request->fresh()->status_reason);

        // Nenhum email ao utilizador fala do teste: a marca não envia nenhum.
        Mail::assertSentCount(1); // só as instruções de transferência, no checkout
        Mail::assertNothingQueued();
    }

    #[Test]
    public function the_organization_activity_and_the_account_export_show_only_the_neutral_indication(): void
    {
        Storage::fake('local');
        [$organization, $owner] = $this->institutionalOrganization();
        $request = $this->pendingRequestFor($organization);

        app(CorrectSubscriptionPayment::class)->markInternalTest($request, $organization, $this->admin(), self::REASON);

        $activity = $this->actingAs($owner)->withSession(['organization_id' => $organization->id])->get('/activity/organization');
        $activity->assertOk()->assertInertia(fn (Assert $assert) => $assert
            ->where('events', fn ($events): bool => collect($events)->contains(
                fn (array $event): bool => $event['event'] === 'commercial.payment_marked_internal_test' && $event['summary'] === 'Pedido de teste interno',
            )));
        $this->assertStringNotContainsString('Motivo interno distintivo', $activity->getContent());

        $this->actingAs($owner)->withSession(['organization_id' => $organization->id])->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->where('requested_by', $owner->id)->firstOrFail();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($export->disk_path)) === true);

        $audit = (string) $zip->getFromName('configuracao/auditoria.csv');
        $this->assertStringContainsString('Pedido de teste interno', $audit);

        // Todos os ficheiros, e dentro do livro Excel (que é ele próprio um zip) cada
        // uma das partes, já descomprimidas.
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string) $zip->getNameIndex($index);
            $bytes = (string) $zip->getFromIndex($index);

            foreach ($this->readableParts($name, $bytes) as $part => $content) {
                $this->assertStringNotContainsString('Motivo interno distintivo', $content, $part);
            }
        }

        $zip->close();
    }

    #[Test]
    public function the_backoffice_shows_the_reason(): void
    {
        $buyer = User::factory()->create();
        $organization = $buyer->personalOrganization();
        $this->actingAs($buyer)->post('/settings/plan/checkout', $this->billing())->assertSessionHasNoErrors();
        app(CorrectSubscriptionPayment::class)->markInternalTest($this->requestOf($organization), $organization, $this->admin(), self::REASON);

        $this->actingAs($this->admin())->get('/admin/commercial/'.$organization->ulid)
            ->assertInertia(fn (Assert $assert) => $assert
                ->where('payments.0.status_reason', self::REASON)
                ->where('audit', fn ($events): bool => collect($events)->contains(
                    fn (array $event): bool => $event['event'] === 'commercial.payment_marked_internal_test'
                        && $event['summary'] === 'Pedido de teste interno'
                        && $event['detail'] === self::REASON,
                )));
    }

    // ------------------------------------------------------------ fixtures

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
        $this->assertNotEmpty($parts, $name);

        return $parts;
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        return $admin;
    }

    /** @return array<string, string|int> */
    private function billing(): array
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

    private function requestOf(Organization $organization): SubscriptionPayment
    {
        return SubscriptionPayment::withoutGlobalScope('organization')
            ->where('organization_id', $organization->getKey())
            ->where('provider', 'bank_transfer')
            ->orderBy('id')
            ->firstOrFail();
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

    /** Um pedido de transferência pendente, escrito como o checkout o escreveria. */
    private function pendingRequestFor(Organization $organization): SubscriptionPayment
    {
        return SubscriptionPayment::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->getKey(),
            'amount_cents' => 4990,
            'currency' => 'EUR',
            'status' => PaymentStatus::Pending,
            'method' => PaymentMethod::BankTransfer,
            'provider' => 'bank_transfer',
            'provider_reference' => 'LPRO-'.strtoupper(Str::random(6)),
            'expires_at' => Carbon::now()->addDays(15)->endOfDay(),
            'metadata' => ['plan_key' => 'pro'],
        ]);
    }
}
