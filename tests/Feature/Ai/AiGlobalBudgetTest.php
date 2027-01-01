<?php

namespace Tests\Feature\Ai;

use App\Models\AiBudgetMonth;
use App\Models\AiBudgetOperation;
use App\Models\AiUsageEvent;
use App\Models\AuditEvent;
use App\Models\User;
use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\AiTextProviders;
use App\Services\Ai\AiTextRequest;
use App\Services\Ai\Budget\AiBudgetExceeded;
use App\Services\Ai\Budget\AiBudgetLedger;
use App\Services\Ai\Budget\AiBudgetPriceBook;
use App\Services\Ai\Budget\AiBudgetReport;
use App\Services\Ai\Budget\AiBudgetSettings;
use App\Services\Ai\Gateway\AiAnswer;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiUsageSummary;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Providers\AnthropicProvider;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Support\ApprovesEveryAiVendor;
use Tests\TestCase;

/**
 * The global monthly budget. No real engine is ever called and every figure is
 * arbitrary.
 *
 * THE ARITHMETIC: input is free, output costs 1000 USD per million tokens, the
 * output ceiling is 1000 tokens, rate 1 and no surcharge. So the maximum of one
 * request is exactly 100 cents (`ONE`), and an answer of N output tokens costs
 * N thousand micro-euros.
 */
class AiGlobalBudgetTest extends TestCase
{
    use ApprovesEveryAiVendor;
    use RefreshDatabase;

    private const ONE = 1_000_000;

    private FakeAiTextProvider $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->approveEveryAiVendor();

        // The real price book: an unlisted model has no price.
        $this->app->bind(AiBudgetPriceBook::class);

        config([
            'lapis.ai.driver' => 'fake',
            'lapis.ai.model' => 'fake-model',
            'lapis.ai.max_output_tokens' => 1000,
            'lapis.ai.per_minute' => 1000,
            'lapis.ai.organization_per_minute' => 1000,
            'lapis.ai.budget.monthly_cents' => '1000',
            'lapis.ai.budget.usd_to_eur' => '1',
            'lapis.ai.budget.surcharge_percent' => '0',
            'lapis.ai.budget.user_daily_share_percent' => 100,
        ]);
        $this->price('fake-model', 1000.0);

        $this->engine = app(FakeAiTextProvider::class);
    }

    private function price(string $model, float $output): void
    {
        $prices = (array) config('lapis.ai.prices');
        $prices[$model] = ['input' => 0, 'output' => $output];
        config(['lapis.ai.prices' => $prices]);
    }

    private function budget(int|string|null $cents): void
    {
        config(['lapis.ai.budget.monthly_cents' => $cents]);
    }

    private function request(?User $user = null): AiAnswer
    {
        // Platform traffic: no tenant, plan or quota in the way of the budget.
        return app(AiGateway::class)->ask(new AiAsk(
            useCase: AiUseCase::AdminConnectionTest,
            instruction: 'Responde OK.',
            content: app(AiPayloadSanitizer::class)->sanitise('Teste.'),
            promptVersion: 'teste/1',
        ), $user ?? User::factory()->create());
    }

    private function refusal(?User $user = null): AiBudgetExceeded
    {
        try {
            $this->request($user);
        } catch (AiBudgetExceeded $exception) {
            return $exception;
        }

        $this->fail('The budget let the request through.');
    }

    private function failWith(AiRequestFailed $failure): void
    {
        $this->engine->willFail($failure);

        try {
            $this->request();
            $this->fail('The failure was swallowed.');
        } catch (AiRequestFailed) {
        }
    }

    private function committed(): int
    {
        $month = AiBudgetMonth::query()->where('month', app(AiBudgetLedger::class)->currentMonth())->first();

        return $month === null ? 0 : $month->reserved_micros + $month->settled_micros;
    }

    /** @return array<string, array{int|string|null}> */
    public static function unconfiguredBudgets(): array
    {
        return ['absent' => [null], 'empty' => [''], 'text' => ['abc'], 'negative' => ['-5'], 'decimal' => ['10.5']];
    }

    #[Test]
    #[DataProvider('unconfiguredBudgets')]
    public function without_a_configured_budget_nothing_is_sent(int|string|null $value): void
    {
        $this->budget($value);

        $refusal = $this->refusal();

        $this->assertSame(AiBudgetExceeded::UNCONFIGURED, $refusal->scope());
        $this->assertStringNotContainsString('temporariamente atingida', $refusal->publicMessage());
        $this->assertSame([], $this->engine->received);
        $this->assertSame(AiBudgetExceeded::UNCONFIGURED, AiUsageEvent::query()->sole()->error_category);
        $this->assertSame(0, AiBudgetOperation::query()->count());
    }

    #[Test]
    public function an_unusable_rate_or_surcharge_also_refuses(): void
    {
        foreach (['lapis.ai.budget.usd_to_eur' => '0', 'lapis.ai.budget.surcharge_percent' => ''] as $key => $value) {
            $previous = config($key);
            config([$key => $value]);
            $this->assertSame(AiBudgetExceeded::UNCONFIGURED, $this->refusal()->scope());
            config([$key => $previous]);
        }

        $this->assertSame([], $this->engine->received);
    }

    #[Test]
    public function a_model_without_a_price_is_never_called(): void
    {
        config(['lapis.ai.prices' => []]);

        $this->assertSame(AiBudgetExceeded::PRICE_UNKNOWN, $this->refusal()->scope());
        $this->assertSame([], $this->engine->received);
    }

    #[Test]
    public function a_maximum_cost_above_the_balance_is_refused_before_sending(): void
    {
        $this->budget(99);

        $refusal = $this->refusal();

        $this->assertSame(AiBudgetExceeded::EXHAUSTED, $refusal->scope());
        $this->assertStringContainsString(
            'A capacidade de utilização da inteligência artificial disponibilizada nesta fase experimental foi temporariamente atingida. Pode continuar a utilizar todas as restantes funcionalidades do LÁPISPRO.',
            $refusal->publicMessage(),
        );
        $this->assertStringContainsString('próximo mês', $refusal->publicMessage());
        $this->assertDoesNotMatchRegularExpression('/\d|quota|orçamento/u', $refusal->publicMessage());
        $this->assertSame([], $this->engine->received);
        $this->assertSame(0, $this->committed());
    }

    #[Test]
    public function the_exchange_rate_and_surcharge_raise_the_reservation(): void
    {
        config(['lapis.ai.budget.usd_to_eur' => '1.2', 'lapis.ai.budget.surcharge_percent' => '25']);
        $this->engine->willFail(AiRequestFailed::timedOut(1));

        try {
            $this->request();
        } catch (AiRequestFailed) {
        }

        $this->assertSame((int) (self::ONE * 1.5), $this->committed());
    }

    #[Test]
    public function a_success_settles_the_real_usage_and_frees_the_rest(): void
    {
        $this->engine->willReturn('OK');

        $this->request();

        $operation = AiBudgetOperation::query()->sole();
        $this->assertSame(AiBudgetOperation::SETTLED, $operation->status);
        $this->assertSame(AiBudgetOperation::BASIS_USAGE, $operation->basis);
        $this->assertSame(self::ONE, $operation->reserved_micros);
        // The fake counts one output token per character of the content.
        $this->assertSame(6 * 1000, $operation->settled_micros);
        $this->assertSame(6 * 1000, $this->committed());
    }

    #[Test]
    public function the_last_balance_goes_to_only_one_of_two_overlapping_requests(): void
    {
        $this->budget(150);
        $second = null;

        $this->engine->willReturnUsing(function () use (&$second): string {
            // A second request arrives while the first is still with the vendor.
            $second = $this->refusal()->scope();

            return 'OK';
        });

        $this->request();

        // Only the call in flight is in the way: not the month running out.
        $this->assertSame(AiBudgetExceeded::BUSY, $second);
        $this->assertCount(1, $this->engine->received);
        $this->assertNull(AiBudgetMonth::query()->sole()->exhausted_at);
        $this->assertSame(0, AuditEvent::withoutGlobalScope('organization')->where('event', 'ai.budget_refusing')->count());
    }

    #[Test]
    public function consumption_never_exceeds_the_budget(): void
    {
        $sent = 0;

        for ($i = 0; $i < 15; $i++) {
            $this->engine->willFail(AiRequestFailed::timedOut(1));

            try {
                $this->request();
            } catch (AiBudgetExceeded) {
                continue;
            } catch (AiRequestFailed) {
                $sent++;
            }

            $this->assertLessThanOrEqual(10 * self::ONE, $this->committed());
        }

        $this->assertSame(10, $sent);
        $this->assertSame(10 * self::ONE, $this->committed());
    }

    #[Test]
    public function every_retry_is_reserved_on_its_own(): void
    {
        $this->budget(200);
        $this->failWith(AiRequestFailed::timedOut(1));
        $this->failWith(AiRequestFailed::timedOut(1));

        $this->refusal();

        $this->assertSame(2, AiBudgetOperation::query()->count());
    }

    /** @return array<string, array{AiRequestFailed, int}> */
    public static function failures(): array
    {
        return [
            'billed with usage' => [AiRequestFailed::truncatedAnswer('x')->withUsage(10, 500), 500_000],
            'billed, usage incomplete' => [AiRequestFailed::unusableAnswer('x')->withUsage(10, null), self::ONE],
            'timeout' => [AiRequestFailed::timedOut(1), self::ONE],
            'connection lost' => [AiRequestFailed::unreachable(), self::ONE],
            'server error' => [AiRequestFailed::refused(500), self::ONE],
            'unreadable answer' => [AiRequestFailed::unusableAnswer('x'), self::ONE],
            'bad request' => [AiRequestFailed::refused(400), 0],
            'bad credential' => [AiRequestFailed::refused(401), 0],
            'rate limited' => [AiRequestFailed::refused(429), 0],
        ];
    }

    #[Test]
    #[DataProvider('failures')]
    public function a_failure_is_charged_unless_it_certainly_was_not(AiRequestFailed $failure, int $charged): void
    {
        $this->failWith($failure);

        $this->assertSame($charged, $this->committed());
        $this->assertNotSame(AiBudgetOperation::RESERVED, AiBudgetOperation::query()->sole()->status);
    }

    #[Test]
    public function an_unexpected_error_is_charged_at_the_maximum(): void
    {
        $this->engine->willReturnUsing(fn (AiTextRequest $request): string => throw new RuntimeException('boom'));

        try {
            $this->request();
            $this->fail('The error was swallowed.');
        } catch (RuntimeException) {
        }

        $this->assertSame(self::ONE, $this->committed());
    }

    #[Test]
    public function settling_the_same_operation_twice_counts_it_once(): void
    {
        $this->engine->willReturn('OK');
        $this->request();
        $operation = AiBudgetOperation::query()->sole();
        $operation->status = AiBudgetOperation::RESERVED; // a stale copy

        $ledger = app(AiBudgetLedger::class);
        $ledger->settle($operation, $operation->model, 1, 6);
        $ledger->settleMaximum($operation);
        $ledger->release($operation);

        $this->assertSame(6 * 1000, $this->committed());
    }

    #[Test]
    public function a_price_rise_during_the_call_is_charged_and_a_price_drop_is_not_trusted(): void
    {
        $this->engine->willReturnUsing(function (): string {
            $this->price('fake-model', 1500.0);

            return 'OK';
        });
        $this->request();
        $this->assertSame(6 * 1500, $this->committed());

        $this->engine->willReturnUsing(function (): string {
            $this->price('fake-model', 1.0);

            return 'OK';
        });
        $this->request();
        $this->assertSame(6 * 1500 + 6 * 1500, $this->committed());
    }

    #[Test]
    public function a_new_month_starts_with_the_budget_and_nothing_carried_from_what_was_unspent(): void
    {
        $this->budget(100);
        Carbon::setTestNow(Carbon::parse('2027-01-31 23:30', 'Europe/Lisbon'));
        $this->failWith(AiRequestFailed::timedOut(1));
        $this->refusal();

        Carbon::setTestNow(Carbon::parse('2027-02-01 00:30', 'Europe/Lisbon'));
        $this->engine->willReturn('OK');
        $this->request();
        $this->engine->willFail(AiRequestFailed::timedOut(1));
        $this->refusal(); // one maximum does not fit beside what February already spent

        $this->assertSame(['2027-01', '2027-02'], AiBudgetMonth::query()->orderBy('month')->pluck('month')->all());
    }

    #[Test]
    public function a_pending_reservation_stays_committed_weighs_on_the_next_month_and_is_reconciled(): void
    {
        $this->budget(100);
        Carbon::setTestNow(Carbon::parse('2027-01-10 10:00', 'Europe/Lisbon'));
        $ledger = app(AiBudgetLedger::class);
        // As if the process died while the request was with the vendor.
        $operation = $ledger->reserve($this->engine, new AiTextRequest('a', 'b', maxOutputTokens: 1000), new AiAsk(
            useCase: AiUseCase::AdminConnectionTest,
            instruction: 'a',
            content: app(AiPayloadSanitizer::class)->sanitise('b'),
            promptVersion: 'teste/1',
        ), null, null);

        Carbon::setTestNow(Carbon::parse('2027-01-20 10:00', 'Europe/Lisbon'));
        $this->assertSame(AiBudgetExceeded::EXHAUSTED, $this->refusal()->scope());
        $pending = app(AiBudgetReport::class)->currentMonth()['pending'];
        $this->assertSame($operation->operation_id, $pending[0]['operation_id']);
        // A stale reservation will not settle itself: this is exhaustion.
        $this->assertNotNull(AiBudgetMonth::query()->where('month', '2027-01')->value('exhausted_at'));

        Carbon::setTestNow(Carbon::parse('2027-02-02 10:00', 'Europe/Lisbon'));
        $this->assertSame(AiBudgetExceeded::EXHAUSTED, $this->refusal()->scope());
        $this->assertSame(100, app(AiBudgetReport::class)->currentMonth()['carried_over_cents']);

        $this->artisan('lapis:ai-budget-reconcile', ['operation' => $operation->operation_id])->assertFailed();
        $this->artisan('lapis:ai-budget-reconcile', ['operation' => $operation->operation_id, '--charged' => true])
            ->assertSuccessful();

        $this->engine->willReturn('OK');
        $this->request();
        $this->assertSame(self::ONE, AiBudgetMonth::query()->where('month', '2027-01')->value('settled_micros'));
    }

    private function reservation(): AiBudgetOperation
    {
        return app(AiBudgetLedger::class)->reserve($this->engine, new AiTextRequest('a', 'b', maxOutputTokens: 1000), new AiAsk(
            useCase: AiUseCase::AdminConnectionTest,
            instruction: 'a',
            content: app(AiPayloadSanitizer::class)->sanitise('b'),
            promptVersion: 'teste/1',
        ), null, null);
    }

    private function viewer(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true, 'can_view_usage_insights' => true])->save();

        return $admin;
    }

    #[Test]
    public function a_user_who_has_used_nothing_is_never_stopped_by_the_daily_share(): void
    {
        config(['lapis.ai.budget.user_daily_share_percent' => 25]);
        $this->budget(100); // room for exactly one maximum
        $this->engine->willReturn('OK');

        $this->request();

        $this->assertCount(1, $this->engine->received);
    }

    /** @return array<string, array{string, string}> */
    public static function emptySettings(): array
    {
        return [
            'share' => ['user_daily_share_percent', ''],
            'pending' => ['pending_after_minutes', ''],
            'overhead' => ['input_overhead_tokens', ''],
        ];
    }

    #[Test]
    #[DataProvider('emptySettings')]
    public function an_empty_setting_means_the_default(string $key, string $value): void
    {
        config(['lapis.ai.budget.'.$key => $value]);
        $settings = app(AiBudgetSettings::class);

        $this->assertSame(25, $key === 'user_daily_share_percent' ? $settings->userDailySharePercent() : 25);
        $this->assertSame(30, $key === 'pending_after_minutes' ? $settings->pendingAfterMinutes() : 30);
        $this->assertSame(1000, $key === 'input_overhead_tokens' ? $settings->inputOverheadTokens() : 1000);
    }

    #[Test]
    public function a_request_that_may_still_be_in_flight_cannot_be_reconciled(): void
    {
        // Shorter than the HTTP timeout: the timeout wins.
        config(['lapis.ai.budget.pending_after_minutes' => 1, 'lapis.ai.timeout' => 600]);
        // Mid-month: travelling a few minutes never crosses into another budget month.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $operation = $this->reservation();
        $this->travel(5)->minutes();

        $this->artisan('lapis:ai-budget-reconcile', ['operation' => $operation->operation_id, '--not-charged' => true])
            ->assertFailed();

        $this->assertSame(AiBudgetOperation::RESERVED, $operation->refresh()->status);
        $this->assertSame(self::ONE, $this->committed());
    }

    #[Test]
    public function what_the_call_reports_prevails_over_a_manual_release(): void
    {
        // Mid-month: run at 23:40 on the last day, the 31 minutes below crossed into the next budget month, and
        // the month read was an empty one.
        $this->travelTo(Carbon::parse('2026-12-15 10:00:00'));
        $operation = $this->reservation();
        $this->travel(31)->minutes();
        $this->artisan('lapis:ai-budget-reconcile', ['operation' => $operation->operation_id, '--not-charged' => true])
            ->assertSuccessful();
        $this->assertSame(0, $this->committed());

        app(AiBudgetLedger::class)->settle($operation, 'fake-model', 1, 500);

        $this->assertSame(500_000, $this->committed());
        $this->assertSame(AiBudgetOperation::BASIS_USAGE, $operation->refresh()->basis);
    }

    #[Test]
    public function a_maximum_charged_out_of_doubt_can_be_corrected_but_not_below_known_usage(): void
    {
        $this->failWith(AiRequestFailed::timedOut(1));
        $this->failWith(AiRequestFailed::unusableAnswer('x')->withUsage(null, 200));
        [$unknown, $partial] = AiBudgetOperation::query()->orderBy('id')->get()->all();

        $this->artisan('lapis:ai-budget-reconcile', ['operation' => $unknown->operation_id, '--charged' => true])->assertFailed();
        $this->artisan('lapis:ai-budget-reconcile', ['operation' => $unknown->operation_id, '--not-charged' => true])->assertSuccessful();
        $this->assertSame(self::ONE, $this->committed());

        $this->artisan('lapis:ai-budget-reconcile', ['operation' => $partial->operation_id, '--input' => '5', '--output' => '50'])
            ->assertSuccessful();
        $this->assertSame(200_000, $this->committed());

        // Settled from counts now: nothing left to correct.
        $this->artisan('lapis:ai-budget-reconcile', ['operation' => $partial->operation_id, '--not-charged' => true])->assertFailed();
        $this->assertSame(2, AuditEvent::withoutGlobalScope('organization')->where('event', 'ai.budget_reconciled')->count());
    }

    #[Test]
    public function a_call_settled_from_usage_cannot_be_lowered_by_hand(): void
    {
        $this->engine->willReturn('OK');
        $this->request();

        $this->artisan('lapis:ai-budget-reconcile', [
            'operation' => AiBudgetOperation::query()->sole()->operation_id, '--not-charged' => true,
        ])->assertFailed();

        $this->assertSame(6 * 1000, $this->committed());
    }

    #[Test]
    public function per_user_figures_reach_only_usage_insight_holders_and_leave_a_trail(): void
    {
        $this->engine->willReturn('OK');
        $this->request();
        $trail = fn (): int => AuditEvent::withoutGlobalScope('organization')->where('event', 'admin.ai_usage_viewed')->count();

        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        $this->actingAs($admin)->get('/admin/ai')->assertOk()
            ->assertInertia(fn ($page) => $page->where('budget.by_user', null));
        $this->assertSame(0, $trail());

        $viewer = $this->viewer();
        $this->actingAs($viewer)->get('/admin/ai')->assertOk()
            ->assertInertia(fn ($page) => $page->has('budget.by_user', 1));
        $this->actingAs($viewer)->get('/admin/ai')->assertOk();
        $this->assertSame(1, $trail());
    }

    /** A call whose configured model is cheap and whose fallback is 2.5 times dearer. */
    private function uncertainCallWithDearerFallback(AiRequestFailed $failure): AiBudgetOperation
    {
        config([
            'lapis.ai.driver' => 'gemini',
            'lapis.ai.model' => 'engine-a',
            'lapis.ai.key' => 'test-key',
            'lapis.ai.gemini.fallback_models' => ['engine-b'],
        ]);
        $this->price('engine-a', 400.0);
        $this->price('engine-b', 1000.0);
        Http::fake(['*' => Http::response([], 500)]);

        $ledger = app(AiBudgetLedger::class);
        $operation = $ledger->reserve(app(AiTextProviders::class)->make(), new AiTextRequest('a', 'b', maxOutputTokens: 1000), new AiAsk(
            useCase: AiUseCase::AdminConnectionTest,
            instruction: 'a',
            content: app(AiPayloadSanitizer::class)->sanitise('b'),
            promptVersion: 'teste/1',
        ), null, null);
        $ledger->settle($operation, $failure->answeringModel(), $failure->inputTokens(), $failure->outputTokens());

        return $operation->refresh();
    }

    #[Test]
    public function a_correction_uses_the_dearest_model_when_nobody_knows_which_answered(): void
    {
        $operation = $this->uncertainCallWithDearerFallback(AiRequestFailed::timedOut(1));

        $this->artisan('lapis:ai-budget-reconcile', ['operation' => $operation->operation_id, '--input' => '10', '--output' => '100'])
            ->assertSuccessful();

        $this->assertSame(100 * 1000, $operation->refresh()->settled_micros);
    }

    #[Test]
    public function an_answering_model_without_a_price_keeps_its_counts(): void
    {
        $operation = $this->uncertainCallWithDearerFallback(
            AiRequestFailed::unusableAnswer('x')->withUsage(10, 500, 'engine-unknown'),
        );

        $this->assertSame([AiBudgetOperation::BASIS_MAXIMUM, 10, 500, 'engine-unknown'], [
            $operation->basis, $operation->input_tokens, $operation->output_tokens, $operation->settled_model,
        ]);

        // Still unpriced: the maximum stands. Once priced, never below the counts.
        $ledger = app(AiBudgetLedger::class);
        $ledger->correctMaximum($operation, null, null);
        $this->assertSame($operation->reserved_micros, $operation->refresh()->settled_micros);

        $this->price('engine-unknown', 100.0);
        $operation->update(['basis' => AiBudgetOperation::BASIS_MAXIMUM]);
        $ledger->correctMaximum($operation, 1, 1);
        $this->assertSame(500 * 1000, $operation->refresh()->settled_micros);
    }

    #[Test]
    public function a_users_own_call_in_flight_is_not_reported_as_the_days_share(): void
    {
        config(['lapis.ai.budget.user_daily_share_percent' => 25]);
        $user = User::factory()->create();
        $second = null;

        $this->engine->willReturnUsing(function () use ($user, &$second): string {
            $this->budget(300); // one maximum is now the whole share
            $second = $this->refusal($user)->scope();

            return 'OK';
        });
        $this->request($user);

        $this->assertSame(AiBudgetExceeded::BUSY, $second);
    }

    #[Test]
    public function maxima_charged_out_of_doubt_are_listed_for_correction(): void
    {
        $this->failWith(AiRequestFailed::timedOut(1));
        $operation = AiBudgetOperation::query()->sole();

        $listed = app(AiBudgetReport::class)->currentMonth()['charged_at_maximum'];
        $this->assertSame(
            [$operation->operation_id, 'platform', 'fake-model'],
            [$listed[0]['operation_id'], $listed[0]['capability'], $listed[0]['model']],
        );
        $this->artisan('lapis:ai-budget-reconcile')->expectsOutputToContain($operation->operation_id)->assertSuccessful();

        $this->artisan('lapis:ai-budget-reconcile', ['operation' => $operation->operation_id, '--not-charged' => true])
            ->assertSuccessful();
        $this->assertSame([], app(AiBudgetReport::class)->currentMonth()['charged_at_maximum']);
    }

    #[Test]
    public function the_panel_is_told_how_far_the_month_has_gone(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->failWith(AiRequestFailed::timedOut(1));
        }
        $this->refusal();

        $report = app(AiBudgetReport::class)->currentMonth();

        $this->assertSame([100, 100, 100], [$report['consumed_percent'], $report['committed_percent'], $report['alert_level']]);
        $this->assertNotNull($report['exhausted_at']);
    }

    #[Test]
    public function every_budget_refusal_has_an_operator_label(): void
    {
        foreach (AiBudgetExceeded::SCOPES as $scope) {
            $this->assertNotSame($scope, AiUsageSummary::blockedLabel($scope));
        }
    }

    #[Test]
    public function each_threshold_alerts_once_a_month_without_amounts(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->failWith(AiRequestFailed::timedOut(1));
        }
        $this->refusal();
        $this->refusal();

        $alerts = AuditEvent::withoutGlobalScope('organization')->where('event', 'ai.budget_alert')->orderBy('id')->get();
        $this->assertSame([50, 75, 90, 100], $alerts->map(fn (AuditEvent $event) => $event->properties['threshold'])->all());
        $this->assertSame(1, AuditEvent::withoutGlobalScope('organization')->where('event', 'ai.budget_refusing')->count());

        foreach ($alerts as $alert) {
            $this->assertNull($alert->organization_id);
            $this->assertSame(['month', 'threshold'], array_keys(collect($alert->properties)->sortKeys()->all()));
        }
    }

    #[Test]
    public function one_user_cannot_take_more_than_a_share_of_what_is_left(): void
    {
        config(['lapis.ai.budget.user_daily_share_percent' => 25]);
        $user = User::factory()->create();

        for ($i = 0; $i < 2; $i++) {
            $this->engine->willFail(AiRequestFailed::timedOut(1));
            try {
                $this->request($user);
            } catch (AiRequestFailed) {
            }
        }

        $refusal = $this->refusal($user);
        $this->assertSame(AiBudgetExceeded::CONCENTRATION, $refusal->scope());
        $this->assertStringNotContainsString('temporariamente atingida', $refusal->publicMessage());

        $this->engine->willReturn('OK');
        $this->request();
        $this->assertSame(3, AiBudgetOperation::query()->count());
    }

    #[Test]
    public function an_exhausted_budget_reaches_no_provider_at_all(): void
    {
        Http::fake();
        config([
            'lapis.ai.driver' => 'gemini',
            'lapis.ai.model' => 'engine-a',
            'lapis.ai.key' => 'test-key',
            'lapis.ai.gemini.fallback_models' => ['engine-b'],
        ]);
        $this->price('engine-a', 10.0);
        $this->price('engine-b', 1000.0);
        $this->budget(99);

        // The configured model would fit; its dearer fallback would not.
        $this->assertSame(AiBudgetExceeded::EXHAUSTED, $this->refusal()->scope());
        Http::assertNothingSent();
    }

    #[Test]
    public function a_fallback_model_without_a_price_blocks_the_call(): void
    {
        Http::fake();
        config([
            'lapis.ai.driver' => 'gemini',
            'lapis.ai.model' => 'engine-a',
            'lapis.ai.key' => 'test-key',
            'lapis.ai.gemini.fallback_models' => ['unpriced'],
        ]);
        $this->price('engine-a', 10.0);

        $this->assertSame(AiBudgetExceeded::PRICE_UNKNOWN, $this->refusal()->scope());
        Http::assertNothingSent();
    }

    #[Test]
    public function every_server_side_fallback_target_is_counted_as_a_possible_charge(): void
    {
        $attempts = (new AnthropicProvider('k', 'claude-sonnet-5-5', 5, 100))->billableAttempts();

        $this->assertGreaterThan(1, count($attempts));

        // And each of them is priced in the shipped table.
        $book = new AiBudgetPriceBook;
        foreach (array_merge(...$attempts) as $model) {
            $this->assertNotNull($book->priceFor($model), $model);
        }
    }

    #[Test]
    public function a_tenant_request_refused_by_the_budget_is_metered_as_blocked(): void
    {
        $this->budget(0);
        $user = User::factory()->create();
        app(CurrentOrganization::class)->set($user->personalOrganization());

        try {
            app(AiGateway::class)->ask(new AiAsk(
                useCase: AiUseCase::HelpAnswer,
                instruction: 'a',
                content: app(AiPayloadSanitizer::class)->sanitise('b'),
                promptVersion: 'teste/1',
            ), $user);
            $this->fail('Sent.');
        } catch (AiBudgetExceeded) {
        }

        $event = AiUsageEvent::query()->sole();
        $this->assertSame($user->personalOrganization()->getKey(), $event->organization_id);
        $this->assertSame(AiUsageEvent::BLOCKED, $event->status);
    }

    #[Test]
    public function the_ledger_has_nowhere_to_keep_content(): void
    {
        $this->assertSame([], array_intersect(
            Schema::getColumnListing('ai_budget_operations'),
            ['prompt', 'instruction', 'content', 'answer', 'text', 'response'],
        ));
    }

    #[Test]
    public function only_a_platform_admin_sees_the_budget(): void
    {
        $this->engine->willReturn('OK');
        $this->request();

        $teacher = User::factory()->create();
        $this->actingAs($teacher)->get('/admin/ai')->assertForbidden();

        $this->actingAs($this->viewer())->get('/admin/ai')->assertOk()->assertInertia(fn ($page) => $page
            ->where('budget.configured', true)
            ->where('budget.budget_cents', 1000)
            ->where('budget.consumed_cents', 1)
            ->where('budget.balance_cents', 999)
            ->where('budget.by_capability.0.key', 'platform')
            ->where('budget.by_provider.0.key', 'fake')
            ->has('budget.by_user', 1)
            ->has('budget.by_day', 1)
        );
    }
}
