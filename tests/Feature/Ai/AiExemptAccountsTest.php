<?php

namespace Tests\Feature\Ai;

use App\Models\AiBudgetMonth;
use App\Models\AiBudgetOperation;
use App\Models\AiUsageEvent;
use App\Models\AuditEvent;
use App\Models\PlatformSetting;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Budget\AiBudgetExceeded;
use App\Services\Ai\Budget\AiBudgetReport;
use App\Services\Ai\Budget\AiExemptAccounts;
use App\Services\Ai\Gateway\AiAnswer;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiCapability;
use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiMonthlyAllowance;
use App\Services\Ai\Gateway\AiQuota;
use App\Services\Ai\Gateway\AiQuotaExceeded;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Providers\AnthropicProvider;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use ReflectionProperty;
use Tests\Support\ListsAiVendorsInForce;
use Tests\TestCase;

/**
 * Exempt accounts: no quotas, no plan, no money limit, their own credential and
 * their own total — and every safety rule exactly as for everybody else.
 *
 * Every account, key and figure here is made up and no real engine is called.
 * The arithmetic of `AiGlobalBudgetTest`: the maximum of one request is 100
 * cents (`ONE`).
 */
class AiExemptAccountsTest extends TestCase
{
    use ListsAiVendorsInForce;
    use RefreshDatabase;

    private const ONE = 1_000_000;

    private const PRODUCTION_KEY = 'fictitious-production-key-000000';

    private const ADMIN_KEY = 'fictitious-administration-key-000';

    private FakeAiTextProvider $engine;

    private User $regular;

    private User $exempt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->listAiVendorsInForce();

        config([
            'lapis.ai.driver' => 'fake',
            'lapis.ai.model' => 'fake-model',
            'lapis.ai.key' => self::PRODUCTION_KEY,
            'lapis.ai.admin_key' => self::ADMIN_KEY,
            'lapis.ai.max_output_tokens' => 1000,
            'lapis.ai.per_minute' => 1000,
            'lapis.ai.organization_per_minute' => 1000,
            'lapis.ai.user_monthly_tokens' => null,
            'lapis.ai.budget.monthly_cents' => '1000',
            'lapis.ai.budget.usd_to_eur' => '1',
            'lapis.ai.budget.surcharge_percent' => '0',
            'lapis.ai.budget.user_daily_share_percent' => 100,
            'lapis.ai.budget.exempt_alert_cents' => null,
            'lapis.ai.prices' => [
                'fake-model' => ['input' => 0, 'output' => 1000],
                'claude-sonnet-5-5' => ['input' => 0, 'output' => 1000],
            ],
        ]);

        $this->engine = app(FakeAiTextProvider::class);
        $this->regular = User::factory()->create();
        $this->exempt = User::factory()->create();
        $this->exemptIds((string) $this->exempt->id);
    }

    private function exemptIds(string $ids): void
    {
        config(['lapis.ai.budget.exempt_user_ids' => $ids]);
    }

    private function ask(User $user, AiUseCase $useCase = AiUseCase::HelpAnswer): AiAnswer
    {
        app(CurrentOrganization::class)->set($user->personalOrganization());

        return app(AiGateway::class)->ask(new AiAsk(
            useCase: $useCase,
            instruction: 'Responde OK.',
            content: app(AiPayloadSanitizer::class)->sanitise('Teste.'),
            promptVersion: 'teste/1',
        ), $user);
    }

    /** @param class-string<\Throwable> $expected */
    private function refused(User $user, string $expected): \Throwable
    {
        try {
            $this->ask($user);
        } catch (\Throwable $exception) {
            $this->assertInstanceOf($expected, $exception);

            return $exception;
        }

        $this->fail('The request went through.');
    }

    private function month(): AiBudgetMonth
    {
        return AiBudgetMonth::query()->sole();
    }

    #[Test]
    public function with_the_budget_exhausted_the_regular_account_stops_and_the_exempt_one_goes_on(): void
    {
        config(['lapis.ai.budget.monthly_cents' => '0']);

        $this->assertSame(AiBudgetExceeded::EXHAUSTED, $this->refused($this->regular, AiBudgetExceeded::class)->scope());

        for ($i = 0; $i < 3; $i++) {
            $this->ask($this->exempt);
        }

        $this->assertCount(3, $this->engine->received);
        $this->assertSame(['exempt'], AiBudgetOperation::query()->pluck('funding_source')->unique()->values()->all());
    }

    #[Test]
    public function the_exempt_account_has_no_money_limit_and_needs_no_configured_budget(): void
    {
        config(['lapis.ai.budget.monthly_cents' => null, 'lapis.ai.budget.user_daily_share_percent' => 1]);

        $this->assertSame(AiBudgetExceeded::UNCONFIGURED, $this->refused($this->regular, AiBudgetExceeded::class)->scope());

        for ($i = 0; $i < 20; $i++) {
            $this->engine->willFail(AiRequestFailed::timedOut(1));
            $this->refused($this->exempt, AiRequestFailed::class);
        }

        $this->assertSame(20 * self::ONE, $this->month()->exempt_settled_micros);
    }

    #[Test]
    public function exempt_consumption_never_lowers_the_balance_of_the_others(): void
    {
        config(['lapis.ai.budget.monthly_cents' => '100']);
        $this->engine->willFail(AiRequestFailed::timedOut(1));
        $this->refused($this->exempt, AiRequestFailed::class);
        $this->engine->willFail(AiRequestFailed::timedOut(1));
        $this->refused($this->exempt, AiRequestFailed::class);

        $report = app(AiBudgetReport::class)->currentMonth();
        $this->assertSame(100, $report['balance_cents']);
        $this->assertSame(0, $report['consumed_cents']);
        $this->assertSame(200, $report['exempt']['consumed_cents']);
        $this->assertSame(200, $report['total']['consumed_cents']);
        $this->assertSame([], $report['by_capability']);
        $this->assertSame('help_assistant', $report['exempt']['by_capability'][0]['key']);

        // The whole budget is still there for one maximum.
        $this->engine->willReturn('OK');
        $this->ask($this->regular);

        $report = app(AiBudgetReport::class)->currentMonth();
        $this->assertSame(1, $report['consumed_cents']);
        $this->assertSame(201, $report['total']['consumed_cents']);
    }

    #[Test]
    public function an_exempt_call_in_flight_does_not_interfere_with_the_last_regular_balance(): void
    {
        config(['lapis.ai.budget.monthly_cents' => '100']);
        $regular = null;

        $this->engine->willReturnUsing(function () use (&$regular): string {
            $this->engine->willReturn('OK');
            $regular = $this->ask($this->regular)->text;

            return 'OK';
        });

        $this->ask($this->exempt);

        $this->assertSame('OK', $regular);
        $this->assertSame(0, $this->month()->reserved_micros);
        $this->assertSame(0, $this->month()->exempt_reserved_micros);
    }

    #[Test]
    public function an_unsettled_exempt_reservation_of_an_earlier_month_stays_out_of_the_budget(): void
    {
        $this->engine->willReturnUsing(fn (): string => 'OK');
        $this->ask($this->exempt);
        AiBudgetOperation::query()->update(['status' => AiBudgetOperation::RESERVED, 'month' => '2000-01']);

        $report = app(AiBudgetReport::class)->currentMonth();

        $this->assertSame(0, $report['reserved_cents']);
        $this->assertSame(100, $report['exempt']['carried_over_cents']);
    }

    #[Test]
    public function quotas_and_the_organization_pool_do_not_apply_to_the_exempt_account(): void
    {
        config([
            'lapis.ai.user_monthly_tokens' => 0,
            'lapis.ai.quotas.help_assistant.user_daily' => 0,
            'lapis.ai.quotas.help_assistant.organization_monthly' => 0,
            'lapis.ai.pool.organization_monthly' => 0,
            'lapis.ai.pool.user_monthly' => 0,
        ]);

        $this->refused($this->regular, AiQuotaExceeded::class);
        $this->ask($this->exempt);

        $organization = $this->exempt->personalOrganization();
        app(CurrentOrganization::class)->set($organization);
        $this->assertNull(app(AiQuota::class)->userMonthlyPercentageUsed($organization, $this->exempt));
        $this->actingAs($this->exempt);
        $this->assertNull(app(AiMonthlyAllowance::class)->percentUsed($this->exempt));
    }

    #[Test]
    public function what_the_exempt_account_spends_counts_in_nobody_elses_ceiling(): void
    {
        $organization = $this->regular->personalOrganization();
        $this->exempt->organizations()->attach($organization->id, ['joined_at' => now()]);
        app(CurrentOrganization::class)->set($organization);
        app(AiGateway::class)->ask(new AiAsk(
            useCase: AiUseCase::HelpAnswer,
            instruction: 'a',
            content: app(AiPayloadSanitizer::class)->sanitise('b'),
            promptVersion: 'teste/1',
        ), $this->exempt);

        $quota = app(AiQuota::class);
        $this->assertTrue(AiUsageEvent::query()->sole()->budget_exempt);
        $this->assertSame(0, $quota->organizationUsageThisMonth(AiCapability::HelpAssistant, $organization));
        $this->assertSame(0, $quota->organizationPoolUsageThisMonth($organization));
    }

    #[Test]
    public function no_plan_is_needed_by_the_exempt_account(): void
    {
        DB::table('organization_subscriptions')->delete();
        app(CurrentOrganization::class)->set($this->regular->personalOrganization());

        $this->refused($this->regular, AiUnavailable::class);
        $this->ask($this->exempt);

        $this->actingAs($this->exempt);
        app(CurrentOrganization::class)->set($this->exempt->personalOrganization());
        $this->assertTrue(app(AiGateway::class)->isAvailable(AiCapability::Assessment));
    }

    #[Test]
    public function the_global_suspension_and_an_absent_engine_stop_the_exempt_account_too(): void
    {
        PlatformSetting::current()->update(['ai_enabled' => false, 'ai_provider' => 'fake']);
        $this->refused($this->exempt, AiUnavailable::class);

        PlatformSetting::query()->delete();
        config(['lapis.ai.driver' => null]);
        $this->refused($this->exempt, AiUnavailable::class);

        $this->assertSame([], $this->engine->received);
        $this->assertSame(0, AiBudgetOperation::query()->count());
    }

    #[Test]
    public function exclusions_and_feature_switches_stop_the_exempt_account_too(): void
    {
        $class = app(CurrentOrganization::class)->runFor(
            $this->exempt->personalOrganization(),
            fn (): SchoolClass => SchoolClass::factory()->create(['is_support_class' => true]),
        );
        app(CurrentOrganization::class)->set($this->exempt->personalOrganization());

        foreach ([[AiUseCase::AssessmentAnalysis, $class], [AiUseCase::FollowupSynthesis, null]] as [$useCase, $subject]) {
            try {
                app(AiGateway::class)->ask(new AiAsk(
                    useCase: $useCase,
                    instruction: 'a',
                    content: app(AiPayloadSanitizer::class)->sanitise('b'),
                    promptVersion: 'teste/1',
                    class: $subject,
                ), $this->exempt);
                $this->fail('An excluded content went through.');
            } catch (AiUnavailable $exception) {
                $this->assertSame('excluded', $exception->reason());
            }
        }

        // The real switches: everything off until the operator turns it on.
        $this->app->bind(AiFeatureSwitches::class, fn (): AiFeatureSwitches => new AiFeatureSwitches);
        $refusal = $this->refused($this->exempt, AiUnavailable::class);

        $this->assertInstanceOf(AiUnavailable::class, $refusal);
        $this->assertSame('off', $refusal->reason());
        $this->assertSame([], $this->engine->received);
        $this->assertSame(0, AiBudgetOperation::query()->count());
    }

    #[Test]
    public function an_unapproved_vendor_receives_nothing_from_the_exempt_account(): void
    {
        config(['lapis.ai.approved_providers' => [], 'lapis.ai.driver' => 'anthropic', 'lapis.ai.model' => 'claude-sonnet-5-5']);

        $this->refused($this->exempt, AiUnavailable::class);
        $this->actingAs($this->exempt);
        app(CurrentOrganization::class)->set($this->exempt->personalOrganization());

        $this->assertSame('provider_not_approved', app(AiGateway::class)->unavailableReason(AiCapability::HelpAssistant));
        $this->assertSame(0, AiBudgetOperation::query()->count());
    }

    #[Test]
    public function a_zero_limit_does_not_hide_the_feature_from_the_exempt_account(): void
    {
        config(['lapis.ai.quotas.help_assistant.user_daily' => 0]);

        foreach ([[$this->regular, 'off'], [$this->exempt, null]] as [$user, $expected]) {
            $this->actingAs($user);
            app(CurrentOrganization::class)->set($user->personalOrganization());

            $this->assertSame($expected, app(AiGateway::class)->unavailableReasonFor(AiUseCase::HelpAnswer));
        }
    }

    #[Test]
    public function the_per_minute_limit_still_applies_to_the_exempt_account(): void
    {
        config(['lapis.ai.per_minute' => 2]);

        $this->ask($this->exempt);
        $this->ask($this->exempt);
        $this->refused($this->exempt, AiQuotaExceeded::class);

        $this->assertCount(2, $this->engine->received);
    }

    #[Test]
    public function the_exemption_follows_the_account_id_and_nothing_else(): void
    {
        config(['lapis.ai.budget.monthly_cents' => '0']);
        $address = $this->exempt->email;

        $this->exempt->forceFill(['email' => 'changed@example.test'])->save();
        $heir = User::factory()->create(['email' => $address]);
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        $this->ask($this->exempt->refresh());
        $this->refused($heir, AiBudgetExceeded::class);
        $this->refused($admin, AiBudgetExceeded::class);
    }

    #[Test]
    public function only_plain_positive_ids_are_read_and_by_default_nobody_is_exempt(): void
    {
        $accounts = app(AiExemptAccounts::class);

        $this->exemptIds(' 7 , 9,abc,-3,0,1.5,7,'.$this->regular->email);
        $this->assertSame([7, 9], $accounts->ids());

        $this->exemptIds('');
        $this->assertFalse($accounts->includes($this->exempt));
    }

    #[Test]
    public function the_exemption_opens_no_other_organizations_data(): void
    {
        $class = app(CurrentOrganization::class)->runFor(
            $this->regular->personalOrganization(),
            fn (): SchoolClass => SchoolClass::factory()->create(),
        );
        app(CurrentOrganization::class)->set($this->exempt->personalOrganization());

        $this->assertFalse($this->exempt->can('view', $class));
        $this->assertNull(SchoolClass::query()->find($class->id));
    }

    #[Test]
    public function a_support_session_on_an_exempt_account_sends_nothing_and_says_why(): void
    {
        $keys = $this->fakeAnthropic();
        $technician = User::factory()->create();
        $technician->forceFill(['is_platform_admin' => true, 'is_support_technician' => true])->save();
        $this->actingAs($this->exempt)->withSession(['impersonator_id' => $technician->id]);
        app(CurrentOrganization::class)->set($this->exempt->personalOrganization());

        $this->post('/help/assistente', ['question' => 'Como criar uma turma?'])
            ->assertSessionHas('helpAnswerError');

        $this->assertStringContainsString('sessão de suporte técnico', (string) session('helpAnswerError.message'));
        $this->assertCount(0, $keys);
        $this->assertSame(0, AiBudgetOperation::query()->count());
        $this->assertSame(['support_session'], AiUsageEvent::query()->pluck('error_category')->all());

        // A regular account is refused in a support session as well (AiSupportSessionTest)…
        $this->actingAs($this->regular);
        $this->assertSame(AiUnavailable::SUPPORT_SESSION, $this->refused($this->regular, AiUnavailable::class)->reason());
        $this->assertCount(0, $keys);

        // …and outside it the exemption still never reaches a regular account.
        session()->forget('impersonator_id');
        $this->ask($this->regular);
        $this->assertSame([self::PRODUCTION_KEY], $keys->getArrayCopy());
    }

    #[Test]
    public function the_production_side_never_stores_or_sends_the_administration_credential(): void
    {
        $keys = $this->fakeAnthropic();
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        $this->actingAs($admin);

        // From the server setting, then one stored in the backoffice.
        $this->post('/admin/ai/credential', ['ai_credential' => self::ADMIN_KEY])->assertSessionHasErrors('ai_credential');
        config(['lapis.ai.admin_key' => null]);
        PlatformSetting::current()->storeAiAdminCredential(self::ADMIN_KEY);
        $this->post('/admin/ai/credential', ['ai_credential' => self::ADMIN_KEY])->assertSessionHasErrors('ai_credential');
        $this->assertFalse(PlatformSetting::current()->aiCredentialConfigured());

        // However it got there, it is not sent for a regular account.
        config(['lapis.ai.key' => self::ADMIN_KEY]);
        $this->refused($this->regular, AiUnavailable::class);
        $this->assertCount(0, $keys);
        $this->assertSame(0, AiBudgetOperation::query()->count());
    }

    #[Test]
    public function the_connection_test_counts_against_whoever_ran_it_on_the_production_credential(): void
    {
        $keys = $this->fakeAnthropic();
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        $this->actingAs($admin)->post('/admin/ai/test');
        $this->exemptIds((string) $admin->id);
        $this->post('/admin/ai/test');

        $this->assertSame([self::PRODUCTION_KEY, self::PRODUCTION_KEY], $keys->getArrayCopy());
        $this->assertSame(['platform', 'exempt'], AiBudgetOperation::query()->orderBy('id')->pluck('funding_source')->all());
        $this->assertSame($this->month()->settled_micros, $this->month()->exempt_settled_micros);
    }

    #[Test]
    public function a_module_switched_off_for_the_organization_stays_off_for_the_exempt_account(): void
    {
        DB::table('organization_module_overrides')->insert([
            'organization_id' => $this->exempt->personalOrganization()->id,
            'module_id' => DB::table('modules')->where('key', 'help_assistant')->value('id'),
            'enabled' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame('plan', $this->refused($this->exempt, AiUnavailable::class)->reason());
        $this->assertSame([], $this->engine->received);
    }

    /** @return list<string> the API key of each request that left */
    private function fakeAnthropic(int $status = 200): \ArrayObject
    {
        config(['lapis.ai.driver' => 'anthropic', 'lapis.ai.model' => 'claude-sonnet-5-5']);
        $keys = new \ArrayObject;
        $handler = new MockHandler;

        for ($i = 0; $i < 6; $i++) {
            $handler->append(function (RequestInterface $request) use ($keys, $status): Response {
                $keys[] = str_replace('Bearer ', '', $request->getHeaderLine('authorization'));

                return new Response($status, ['content-type' => 'application/json'], (string) json_encode($status === 200 ? [
                    'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-sonnet-5-5',
                    'content' => [['type' => 'text', 'text' => 'OK']],
                    'stop_reason' => 'end_turn', 'stop_sequence' => null,
                    'usage' => ['input_tokens' => 5, 'output_tokens' => 5],
                ] : ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'no']]));
            });
        }

        $this->app->singleton(AnthropicProvider::class, fn (Application $app, array $parameters = []): AnthropicProvider => new AnthropicProvider(
            key: (string) ($parameters['key'] ?? config('lapis.ai.key')),
            model: 'claude-sonnet-5-5',
            timeout: 5,
            maxOutputTokens: 1000,
            handler: \Closure::fromCallable($handler),
        ));

        return $keys;
    }

    #[Test]
    public function each_kind_of_account_uses_its_own_credential_and_never_the_others(): void
    {
        $keys = $this->fakeAnthropic();

        $this->ask($this->regular);
        $this->ask($this->exempt);
        $this->ask($this->regular);

        $this->assertSame([self::PRODUCTION_KEY, self::ADMIN_KEY, self::PRODUCTION_KEY], $keys->getArrayCopy());

        config(['lapis.ai.budget.monthly_cents' => '0']);
        $this->refused($this->regular, AiBudgetExceeded::class);
        $this->assertCount(3, $keys);
    }

    #[Test]
    public function the_real_binding_gives_the_passed_key_to_a_fresh_engine_only(): void
    {
        $key = new ReflectionProperty(AnthropicProvider::class, 'key');
        config(['lapis.ai.model' => 'claude-sonnet-5-5']);

        $administration = app()->make(AnthropicProvider::class, ['key' => self::ADMIN_KEY]);

        $this->assertSame(self::ADMIN_KEY, $key->getValue($administration));
        $this->assertSame(self::PRODUCTION_KEY, $key->getValue(app(AnthropicProvider::class)));
    }

    #[Test]
    public function without_its_credential_the_exempt_account_gets_nothing_from_the_other_workspace(): void
    {
        $keys = $this->fakeAnthropic();

        // Absent, and then the production key pasted where the other one goes.
        foreach ([null, self::PRODUCTION_KEY] as $admin) {
            config(['lapis.ai.admin_key' => $admin]);
            $refusal = $this->refused($this->exempt, AiUnavailable::class);
            $this->assertStringContainsString('credencial de administração', $refusal->publicMessage());
        }

        $this->assertCount(0, $keys);
        $this->assertSame(0, AiBudgetOperation::query()->count());
    }

    #[Test]
    public function a_rejected_administration_credential_is_said_and_no_other_is_tried(): void
    {
        $keys = $this->fakeAnthropic(401);

        $refusal = $this->refused($this->exempt, AiUnavailable::class);

        $this->assertStringContainsString('credencial de administração', $refusal->publicMessage());
        $this->assertSame([self::ADMIN_KEY], array_values(array_unique($keys->getArrayCopy())));
        $this->assertSame(0, $this->month()->reserved_micros + $this->month()->settled_micros);
    }

    #[Test]
    public function without_the_production_credential_regular_accounts_never_borrow_the_other(): void
    {
        $keys = $this->fakeAnthropic();
        config(['lapis.ai.key' => null]);

        $this->refused($this->regular, AiUnavailable::class);
        $this->assertCount(0, $keys);

        $this->ask($this->exempt);
        $this->assertSame([self::ADMIN_KEY], $keys->getArrayCopy());
    }

    #[Test]
    public function the_administration_credential_is_never_sent_to_another_vendor(): void
    {
        config([
            'lapis.ai.approved_providers' => ['anthropic', 'gemini'],
            'lapis.ai.driver' => 'gemini',
            'lapis.ai.model' => 'engine-a',
        ]);

        $this->refused($this->exempt, AiUnavailable::class);
        $this->assertSame(0, AiBudgetOperation::query()->count());
    }

    #[Test]
    public function informative_warnings_are_raised_once_per_multiple_and_block_nothing(): void
    {
        config(['lapis.ai.budget.exempt_alert_cents' => '150']);

        for ($i = 0; $i < 6; $i++) {
            $this->engine->willFail(AiRequestFailed::timedOut(1));
            $this->refused($this->exempt, AiRequestFailed::class);
        }

        $alerts = AuditEvent::withoutGlobalScope('organization')->where('event', 'ai.budget_exempt_alert')->orderBy('id')->get();
        $this->assertSame([1, 2, 3, 4], $alerts->map(fn (AuditEvent $event) => $event->properties['multiple'])->all());
        $this->assertSame(6 * self::ONE, $this->month()->exempt_settled_micros);
        $this->assertSame(600, app(AiBudgetReport::class)->currentMonth()['exempt']['alerted_cents']);
        $this->assertSame(0, AuditEvent::withoutGlobalScope('organization')->where('event', 'ai.budget_alert')->count());
    }

    #[Test]
    public function the_backoffice_stores_the_second_credential_encrypted_and_never_returns_it(): void
    {
        config(['lapis.ai.admin_key' => null]);
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        $this->actingAs($admin);

        $this->post('/admin/ai/admin-credential', ['ai_credential' => self::PRODUCTION_KEY])
            ->assertSessionHasErrors('ai_credential');
        $this->post('/admin/ai/admin-credential', ['ai_credential' => self::ADMIN_KEY])->assertSessionHasNoErrors();

        $settings = PlatformSetting::current();
        $this->assertSame(self::ADMIN_KEY, $settings->aiAdminCredential());
        $this->assertNotSame(self::ADMIN_KEY, $settings->getRawOriginal('ai_admin_api_key'));
        $this->assertFalse($settings->aiConfigured());

        $page = $this->get('/admin/ai')->assertOk()->assertInertia(fn ($page) => $page
            ->where('administration.credential_set', true)
            ->where('administration.can_test', false)
            ->where('administration.unavailable_reason', null));
        $this->assertStringNotContainsString(self::ADMIN_KEY, (string) $page->getContent());

        // An administrator who is not exempt may not spend on that workspace.
        $this->post('/admin/ai/admin-test');
        $this->assertSame([], $this->engine->received);

        $this->exemptIds((string) $admin->id);
        $this->post('/admin/ai/admin-test');
        $this->assertSame('exempt', AiBudgetOperation::query()->sole()->funding_source);

        // The ordinary connection test of an exempt account is not the others' money.
        $this->post('/admin/ai/test');
        $this->assertSame(['exempt', 'exempt'], AiBudgetOperation::query()->orderBy('id')->pluck('funding_source')->all());

        $this->delete('/admin/ai/admin-credential');
        $this->assertFalse(PlatformSetting::current()->aiAdminCredentialConfigured());
    }
}
