<?php

namespace Tests\Feature\Console;

use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\PaymentStatus;
use App\Models\SubscriptionPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `lapis:payments-mark-internal-test`: a marca do Backoffice, a partir do servidor.
 *
 * Sem `--apply` não escreve nada; com ele, corre a mesma ação, com o mesmo evento
 * (sem autor pessoal, ou em nome do administrador indicado). Nunca imprime o nome
 * da conta, o do titular nem o email.
 */
class MarkPaymentRequestAsInternalTestCommandTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = 'Docente Fictícia Consola';

    private const EMAIL = 'docente.consola@example.invalid';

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
    public function without_apply_it_only_describes_the_request(): void
    {
        [$organization, $request] = $this->accountWithRequest();

        $code = Artisan::call('lapis:payments-mark-internal-test', [
            '--reference' => $request->provider_reference,
            '--reason' => 'Ensaio da equipa.',
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('antes: id='.$request->getKey(), $output);
        $this->assertStringContainsString('estado=pending', $output);
        $this->assertStringContainsString('expirado=0', $output);
        $this->assertStringContainsString('lugar_fundador=1', $output);
        $this->assertStringContainsString('subscricao=-', $output);
        $this->assertStringContainsString('resultado=simulacao', $output);
        $this->assertNoPersonalData($output, $organization);
        $this->assertSame(PaymentStatus::Pending, $request->fresh()->status);
        $this->assertSame(0, AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'commercial.payment_marked_internal_test')->count());
    }

    #[Test]
    public function with_apply_it_marks_without_a_personal_author(): void
    {
        [$organization, $request] = $this->accountWithRequest();

        $code = Artisan::call('lapis:payments-mark-internal-test', [
            '--reference' => $request->provider_reference,
            '--reason' => 'Ensaio da equipa ao checkout.',
            '--apply' => true,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('depois: id='.$request->getKey(), $output);
        $this->assertStringContainsString('estado=internal_test', $output);
        $this->assertStringContainsString('lugar_fundador=0', $output);
        $this->assertStringContainsString('resultado=marcado', $output);
        $this->assertNoPersonalData($output, $organization);

        $marked = $request->fresh();
        $this->assertSame(PaymentStatus::InternalTest, $marked->status);
        $this->assertNull($marked->status_changed_by);

        $event = AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'commercial.payment_marked_internal_test')->sole();
        $this->assertNull($event->causer_id);
        $this->assertSame('console', $event->properties['channel']);
        $this->assertSame($organization->getKey(), $event->organization_id);

        // Uma segunda vez recusa: já não é um pedido pendente.
        $this->assertSame(1, Artisan::call('lapis:payments-mark-internal-test', [
            '--reference' => $request->provider_reference,
            '--reason' => 'Outra vez.',
            '--apply' => true,
        ]));
        $this->assertStringContainsString('resultado=recusado', Artisan::output());
    }

    #[Test]
    public function the_operator_given_must_be_a_platform_admin(): void
    {
        [, $request] = $this->accountWithRequest();
        $teacher = User::factory()->create();
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        $this->assertSame(2, Artisan::call('lapis:payments-mark-internal-test', [
            '--reference' => $request->provider_reference,
            '--reason' => 'Ensaio da equipa.',
            '--operator-id' => $teacher->getKey(),
            '--apply' => true,
        ]));
        $this->assertSame(PaymentStatus::Pending, $request->fresh()->status);

        $this->assertSame(0, Artisan::call('lapis:payments-mark-internal-test', [
            '--reference' => $request->provider_reference,
            '--reason' => 'Ensaio da equipa.',
            '--operator-id' => $admin->getKey(),
            '--apply' => true,
        ]));
        $this->assertSame($admin->getKey(), $request->fresh()->status_changed_by);
        $this->assertSame($admin->getKey(), AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'commercial.payment_marked_internal_test')->sole()->causer_id);
    }

    #[Test]
    public function it_refuses_bad_input_and_unknown_references(): void
    {
        $this->assertSame(2, Artisan::call('lapis:payments-mark-internal-test', ['--reason' => 'Ensaio da equipa.']));
        $this->assertSame(2, Artisan::call('lapis:payments-mark-internal-test', ['--reference' => 'LPRO-ABCDEF']));
        $this->assertSame(1, Artisan::call('lapis:payments-mark-internal-test', ['--reference' => 'LPRO-ZZZZZZ', '--reason' => 'Ensaio da equipa.']));
        $this->assertStringContainsString('referencia_inexistente', Artisan::output());
    }

    /** @return array{Organization, SubscriptionPayment} */
    private function accountWithRequest(): array
    {
        $buyer = User::factory()->create(['name' => self::NAME, 'email' => self::EMAIL]);
        $organization = $buyer->personalOrganization();
        $organization->forceFill(['name' => 'Conta Fictícia Consola'])->save();

        $this->actingAs($buyer)->post('/settings/plan/checkout', [
            'name' => 'Faturação Fictícia Consola',
            'tax_number' => '501234567',
            'address_line1' => 'Rua de Exemplo, 1',
            'postal_code' => '1000-001',
            'city' => 'Lisboa',
            'country' => 'PT',
            'email' => 'faturacao.consola@example.invalid',
            'quoted_price_cents' => 4990,
        ])->assertSessionHasNoErrors();

        // O comando corre sem sessão, como no servidor.
        auth()->logout();

        $request = SubscriptionPayment::withoutGlobalScope('organization')->where('organization_id', $organization->getKey())->sole();

        return [$organization->fresh(), $request];
    }

    private function assertNoPersonalData(string $output, Organization $organization): void
    {
        foreach ([self::NAME, self::EMAIL, 'faturacao.consola@example.invalid', 'Faturação Fictícia Consola', $organization->name] as $personal) {
            $this->assertStringNotContainsString($personal, $output);
        }
    }
}
