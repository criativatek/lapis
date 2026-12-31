<?php

namespace Tests\Feature\Admin\Commercial;

use App\Actions\Organizations\ActivateProTrial;
use App\Models\BillingPeriod;
use App\Models\CommercialCondition;
use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\PaymentMethod;
use App\Models\PaymentStatus;
use App\Models\Plan;
use App\Models\SubscriptionPayment;
use App\Models\TrialReminder;
use App\Models\TrialReminderEmailStatus;
use App\Models\User;
use App\Services\Organizations\ChangeOrganizationPlan;
use App\Support\Commercial\ContractedTerms;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O período experimental Pro no Backoffice: as colunas por conta (início, fim,
 * dias que faltam, avisos comunicados, próximo aviso, resultado), os filtros
 * «termina nas próximas 24 horas / 3 dias / 7 dias» e os indicadores
 * agregados por intervalo — só para administradores da plataforma, nunca numa
 * sessão de suporte técnico.
 */
class TrialBackofficeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // O mecanismo «corre» desde antes destes períodos (a ativação tem testes próprios).
        config(['trial.reminders.active_since' => '2026-01-01']);
        $this->travelTo(Carbon::parse('2027-01-05 10:00', 'Europe/Lisbon'));
    }

    protected function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        return $admin;
    }

    /**
     * Um período experimental que termina daqui a `$hours` horas (negativo: já terminou).
     *
     * @return array{User, Organization, OrganizationSubscription}
     */
    protected function trialEndingIn(int $hours, string $name): array
    {
        $now = Carbon::now();
        $this->travelTo($now->copy()->addHours($hours)->subDays(30));
        $user = User::factory()->create(['name' => $name]);
        $organization = $user->personalOrganization();
        $organization->forceFill(['name' => $name])->save();
        $trial = app(ActivateProTrial::class)->activate($user, $organization->fresh());
        $this->travelTo($now);

        return [$user, $organization->fresh(), $trial];
    }

    #[Test]
    public function the_listing_shows_each_accounts_trial_and_filters_by_how_soon_it_ends(): void
    {
        $this->trialEndingIn(20, 'Conta Vinte Horas');
        $this->trialEndingIn(24 * 5, 'Conta Cinco Dias');
        // Sete dias e umas horas: está na etapa dos 7 dias, e o filtro dos 7 dias apanha-a.
        $this->trialEndingIn(24 * 7 + 3, 'Conta Sete Dias');
        $this->trialEndingIn(24 * 20, 'Conta Vinte Dias');

        $admin = $this->admin();

        $this->actingAs($admin)->get('/admin/commercial?trial_ending=24h')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Commercial')
                ->where('filters.trial_ending', '24h')
                ->has('subscriptions.data', 1)
                ->where('subscriptions.data.0.organization', 'Conta Vinte Horas')
                ->where('subscriptions.data.0.trial.ends_at', '06/01/2027')
                ->where('subscriptions.data.0.trial.days_left', 1)
                ->where('subscriptions.data.0.trial.outcome_label', 'Em curso')
                ->where('subscriptions.data.0.trial.next.label', 'Fim do período'));

        $this->actingAs($admin)->get('/admin/commercial?trial_ending=3d')
            ->assertInertia(fn (Assert $page) => $page->has('subscriptions.data', 1));

        $this->actingAs($admin)->get('/admin/commercial?trial_ending=7d')
            ->assertInertia(fn (Assert $page) => $page->has('subscriptions.data', 3));

        // Um valor inventado não filtra nada.
        $this->actingAs($admin)->get('/admin/commercial?trial_ending=1y')
            ->assertInertia(fn (Assert $page) => $page->missing('filters.trial_ending'));
    }

    #[Test]
    public function the_row_lists_the_notices_already_communicated_and_the_next_one(): void
    {
        Mail::fake();
        $this->trialEndingIn(24 * 5, 'Conta Cinco Dias');
        $this->artisan('trial:send-reminders')->assertSuccessful();

        $this->actingAs($this->admin())->get('/admin/commercial?trial_ending=7d')
            ->assertInertia(fn (Assert $page) => $page
                ->where('subscriptions.data.0.trial.sent.0.label', '7 dias antes')
                ->where('subscriptions.data.0.trial.sent.0.at', '05/01/2027')
                ->where('subscriptions.data.0.trial.sent.0.email', 'Enviado em 05/01/2027')
                ->where('subscriptions.data.0.trial.next.label', '3 dias antes')
                ->where('subscriptions.data.0.trial.next.at', '07/01/2027')
                ->where('subscriptions.data.0.trial.next.email', false));
    }

    #[Test]
    public function the_aggregate_indicators_come_from_the_subscriptions_and_respect_the_date_range(): void
    {
        // Ativo.
        $this->trialEndingIn(24 * 10, 'Ativa');
        // Terminado a 03/01 e de volta ao Base.
        $this->trialEndingIn(-48, 'Regressou');
        // Terminado a 04/01 e depois aderiu ao Pro.
        [, $converted] = $this->trialEndingIn(-24, 'Aderiu');
        // Uma adesão paga: o Pro, com o pagamento recebido.
        app(ChangeOrganizationPlan::class)->to($converted, Plan::where('key', 'pro')->firstOrFail(), new ContractedTerms(
            condition: CommercialCondition::Standard,
            priceCents: 4990,
            currency: 'EUR',
            billingPeriod: BillingPeriod::Annual,
            termEndsAt: null,
        ));
        SubscriptionPayment::withoutGlobalScope('organization')->create([
            'organization_id' => $converted->getKey(),
            'amount_cents' => 4990,
            'currency' => 'EUR',
            'status' => PaymentStatus::Paid,
            'method' => PaymentMethod::BankTransfer,
            'paid_at' => Carbon::now(),
        ]);
        // Terminado em dezembro, fora do intervalo escolhido abaixo.
        $this->trialEndingIn(-24 * 20, 'Antiga');

        $admin = $this->admin();

        $this->actingAs($admin)->get('/admin/commercial')
            ->assertInertia(fn (Assert $page) => $page
                ->where('trialMetrics.active', 1)
                ->where('trialMetrics.ended', 3)
                ->where('trialMetrics.converted', 1)
                ->where('trialMetrics.returned_to_base', 2)
                ->where('trialMetrics.conversion_rate', 33.3));

        $this->actingAs($admin)->get('/admin/commercial?from=2027-01-01&to=2027-01-31')
            ->assertInertia(fn (Assert $page) => $page
                ->where('trialMetrics.active', 1)
                ->where('trialMetrics.ended', 2)
                ->where('trialMetrics.converted', 1)
                ->where('trialMetrics.returned_to_base', 1)
                ->where('trialMetrics.conversion_rate', fn ($rate): bool => (float) $rate === 50.0));
    }

    #[Test]
    public function the_outcome_names_the_plan_after_the_trial_and_the_indicators_skip_test_accounts(): void
    {
        $pro = Plan::where('key', 'pro')->firstOrFail();

        // Institucional depois do período experimental.
        [, $institutional] = $this->trialEndingIn(-24, 'Passou Institucional');
        app(ChangeOrganizationPlan::class)->to($institutional, Plan::where('key', 'institutional')->firstOrFail());
        // Pro por concessão administrativa: não é uma adesão.
        [, $granted] = $this->trialEndingIn(-24, 'Concessao');
        app(ChangeOrganizationPlan::class)->to($granted, $pro, new ContractedTerms(
            condition: CommercialCondition::AdminGrant,
            priceCents: 0,
            currency: 'EUR',
            billingPeriod: BillingPeriod::None,
            termEndsAt: null,
        ));
        // Pagou depois do início, sem a mudança de plano (ainda) feita: aderiu.
        [, $paid] = $this->trialEndingIn(-24, 'Pagou');
        SubscriptionPayment::withoutGlobalScope('organization')->create([
            'organization_id' => $paid->getKey(),
            'amount_cents' => 4990,
            'currency' => 'EUR',
            'status' => PaymentStatus::Paid,
            'method' => PaymentMethod::BankTransfer,
            'paid_at' => Carbon::now(),
            'period_starts_at' => Carbon::now(),
            'period_ends_at' => Carbon::now()->addYear(),
        ]);
        // Uma conta de teste que regressou ao Base: aparece na lista, não nos indicadores.
        [, $test] = $this->trialEndingIn(-24, 'Conta Teste');
        $test->forceFill(['usage_classification' => 'test'])->save();

        $admin = $this->admin();
        $rows = collect();
        $this->actingAs($admin)->get('/admin/commercial')
            ->assertInertia(function (Assert $page) use (&$rows) {
                $rows = collect($page->toArray()['props']['subscriptions']['data'])->keyBy('organization');

                return $page
                    ->where('trialMetrics.ended', 3)
                    ->where('trialMetrics.converted', 1)
                    ->where('trialMetrics.returned_to_base', 0);
            });

        $this->assertSame('Passou ao Institucional', $rows['Passou Institucional']['trial']['outcome_label']);
        $this->assertSame('Pro por concessão administrativa', $rows['Concessao']['trial']['outcome_label']);
        $this->assertSame('Aderiu ao Pro', $rows['Pagou']['trial']['outcome_label']);
        $this->assertSame('Regressou ao Base', $rows['Conta Teste']['trial']['outcome_label']);
        $this->assertSame('Sem avisos: conta de teste', $rows['Conta Teste']['trial']['excluded']);
    }

    #[Test]
    public function a_voucher_pro_and_an_unpaid_pro_are_not_conversions_and_the_voucher_is_counted_apart(): void
    {
        $pro = Plan::where('key', 'pro')->firstOrFail();

        [, $voucher] = $this->trialEndingIn(-24, 'Por Voucher');
        app(ChangeOrganizationPlan::class)->to($voucher, $pro, new ContractedTerms(
            condition: CommercialCondition::Voucher,
            priceCents: 0,
            currency: 'EUR',
            billingPeriod: BillingPeriod::None,
            termEndsAt: Carbon::now()->addMonths(6),
        ));
        // Mudado à mão, sem condição nem pagamento.
        [, $unpaid] = $this->trialEndingIn(-24, 'Sem Pagamento');
        app(ChangeOrganizationPlan::class)->to($unpaid, $pro);

        $rows = collect();
        $this->actingAs($this->admin())->get('/admin/commercial')
            ->assertInertia(function (Assert $page) use (&$rows) {
                $rows = collect($page->toArray()['props']['subscriptions']['data'])->keyBy('organization');

                return $page
                    ->where('trialMetrics.ended', 2)
                    ->where('trialMetrics.converted', 0)
                    ->where('trialMetrics.voucher', 1)
                    ->where('trialMetrics.conversion_rate', fn ($rate): bool => (float) $rate === 0.0);
            });

        $this->assertSame('Pro por oferta (voucher)', $rows['Por Voucher']['trial']['outcome_label']);
        $this->assertSame('Pro sem pagamento registado', $rows['Sem Pagamento']['trial']['outcome_label']);
    }

    #[Test]
    public function the_csv_export_carries_the_trial_columns(): void
    {
        Mail::fake();
        $this->trialEndingIn(24 * 5, 'Conta Cinco Dias');
        $this->artisan('trial:send-reminders')->assertSuccessful();

        $csv = $this->actingAs($this->admin())->get('/admin/commercial/export?trial_ending=7d')->streamedContent();
        $lines = array_values(array_filter(explode("\n", $csv)));

        $this->assertStringContainsString('"Período experimental: início"', $lines[0]);
        $this->assertStringContainsString('Resultado do período experimental', $lines[0]);
        $this->assertStringContainsString('10/01/2027', $lines[1]);
        $this->assertStringContainsString('7 dias antes (05/01/2027, enviado em 05/01/2027)', $lines[1]);
        $this->assertStringContainsString('3 dias antes (07/01/2027)', $lines[1]);
        $this->assertStringContainsString('Em curso', $lines[1]);
    }

    #[Test]
    public function a_payment_dated_the_day_the_trial_began_counts_as_a_conversion(): void
    {
        // Período iniciado às 10:00 de 02/12/2026; pagamento com a data desse dia (00:00).
        [, $organization, $trial] = $this->trialEndingIn(-24 * 3, 'Pagou no Primeiro Dia');
        $this->assertSame('10:00', $trial->starts_at->format('H:i'));
        SubscriptionPayment::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->getKey(),
            'amount_cents' => 4990,
            'currency' => 'EUR',
            'status' => PaymentStatus::Paid,
            'method' => PaymentMethod::BankTransfer,
            'paid_at' => $trial->starts_at->copy()->startOfDay(),
        ]);

        $this->actingAs($this->admin())->get('/admin/commercial?search=Primeiro')
            ->assertInertia(fn (Assert $page) => $page
                ->where('subscriptions.data.0.trial.outcome_label', 'Aderiu ao Pro')
                ->where('trialMetrics.converted', 1)
                ->where('trialMetrics.ended', 1));
    }

    #[Test]
    public function a_failure_after_an_earlier_send_is_shown_with_the_earlier_date_in_the_listing_and_the_csv(): void
    {
        Mail::fake();
        $this->trialEndingIn(24 * 5, 'Conta Cinco Dias');
        $this->artisan('trial:send-reminders')->assertSuccessful();

        // Um envio posterior (outra data do fim) falhou: a falha vê-se, e o envio anterior também.
        TrialReminder::withoutGlobalScope('organization')->update([
            'email_status' => TrialReminderEmailStatus::Failed->value,
            'email_failed_at' => Carbon::now(),
        ]);

        $admin = $this->admin();
        $this->actingAs($admin)->get('/admin/commercial?trial_ending=7d')
            ->assertInertia(fn (Assert $page) => $page
                ->where('subscriptions.data.0.trial.sent.0.email', 'Email falhou, enviado antes em 05/01/2027'));

        $csv = $this->actingAs($admin)->get('/admin/commercial/export?trial_ending=7d')->streamedContent();
        $this->assertStringContainsString('7 dias antes (05/01/2027, email falhou, enviado antes em 05/01/2027)', $csv);
    }

    #[Test]
    public function the_accounts_listing_carries_a_summary_of_the_trial(): void
    {
        $this->trialEndingIn(24 * 5, 'Conta Cinco Dias');

        $this->actingAs($this->admin())->get('/admin?search=Cinco')
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/Accounts')
                ->where('organizations.data.0.trial.ends_at', '10/01/2027')
                ->where('organizations.data.0.trial.days_left', 5)
                ->where('organizations.data.0.trial.next.label', '3 dias antes'));
    }

    #[Test]
    public function only_platform_admins_reach_it_and_never_from_a_support_session(): void
    {
        [$teacher] = $this->trialEndingIn(24 * 5, 'Conta Cinco Dias');
        $admin = $this->admin();

        $this->actingAs($teacher)->get('/admin/commercial?trial_ending=7d')->assertForbidden();

        // Numa sessão de suporte técnico quem está autenticado é o professor: o Backoffice recusa.
        $this->actingAs($teacher)
            ->withSession(['impersonator_id' => $admin->id, 'organization_id' => $teacher->personalOrganization()->id])
            ->get('/admin/commercial?trial_ending=7d')
            ->assertForbidden();
    }
}
