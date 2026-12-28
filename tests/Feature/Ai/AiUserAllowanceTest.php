<?php

namespace Tests\Feature\Ai;

use App\Actions\Organizations\ActivateProTrial;
use App\Models\AiUsageEvent;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\SchoolClass;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\Ai\AiRequestFailed;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiCapability;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiQuota;
use App\Services\Ai\Gateway\AiQuotaExceeded;
use App\Services\Ai\Gateway\AiUsageSummary;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Services\Organizations\ChangeOrganizationPlan;
use App\Support\Entitlements\Entitlements;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\PublishesPlanVersions;
use Tests\TestCase;

/**
 * The two per-person limits: the monthly token allowance, and the lower daily
 * ceiling the Base plan has on the help assistant.
 */
class AiUserAllowanceTest extends TestCase
{
    use PublishesPlanVersions;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', (string) config('app.timezone')));

        $this->teacher = User::factory()->create();
        $this->organization = $this->teacher->personalOrganization();

        app(CurrentOrganization::class)->set($this->organization);

        config(['lapis.ai.driver' => 'fake', 'lapis.ai.model' => 'modelo-de-teste', 'lapis.ai.per_minute' => 600, 'lapis.ai.organization_per_minute' => 6000]);

        $engine = new FakeAiTextProvider('modelo-de-teste');
        $engine->willReturn('OK');
        $this->app->instance(FakeAiTextProvider::class, $engine);
    }

    // ------------------------------------------------------- monthly tokens

    #[Test]
    public function the_default_allowance_is_half_a_million_tokens(): void
    {
        $this->assertSame(500000, app(AiQuota::class)->userMonthlyTokenLimit($this->organization));
    }

    #[Test]
    public function a_spent_allowance_stops_the_next_request_records_it_and_says_when_it_renews(): void
    {
        config(['lapis.ai.user_monthly_tokens' => 1000]);

        $this->spend(600, 400);

        try {
            $this->ask();
            $this->fail('A request went through a spent allowance.');
        } catch (AiQuotaExceeded $exception) {
            $this->assertSame('user_monthly_tokens', $exception->scope());
            $this->assertStringContainsString('quota mensal', $exception->publicMessage());
            $this->assertStringContainsString('dia 1', $exception->publicMessage());
            $this->assertStringNotContainsString('1000', $exception->publicMessage());
            $this->assertStringNotContainsString('modelo', $exception->publicMessage());
        }

        $this->assertSame('user_monthly_tokens', AiUsageEvent::query()->where('status', AiUsageEvent::BLOCKED)->sole()->error_category);
        $this->assertSame('Quota mensal de IA do utilizador esgotada', AiUsageSummary::blockedLabel('user_monthly_tokens'));
    }

    #[Test]
    public function the_call_that_crosses_the_line_still_goes_through(): void
    {
        config(['lapis.ai.user_monthly_tokens' => 1000]);

        $this->spend(600, 399);
        $this->ask();

        $this->assertGreaterThanOrEqual(1000, app(AiQuota::class)->userTokensThisMonth($this->teacher));

        $this->expectException(AiQuotaExceeded::class);
        $this->ask();
    }

    #[Test]
    public function it_counts_every_capability_and_every_organization_and_nobody_else(): void
    {
        $school = Organization::factory()->create();

        $this->spend(100, 10, capability: 'help_assistant');
        $this->spend(200, 20, capability: 'ai_reports', organization: $school);
        $this->spend(9000, 9000, user: User::factory()->create());

        $this->assertSame(330, app(AiQuota::class)->userTokensThisMonth($this->teacher));
    }

    #[Test]
    public function the_previous_month_does_not_count(): void
    {
        config(['lapis.ai.user_monthly_tokens' => 1000]);

        $this->spend(5000, 5000, at: '2026-11-30 23:59:59');
        $this->spend(1, 1, at: '2026-12-01 00:00:00');

        $this->assertSame(2, app(AiQuota::class)->userTokensThisMonth($this->teacher));
        $this->ask();

        $this->travelTo(CarbonImmutable::parse('2027-01-01 00:00:00', (string) config('app.timezone')));
        $this->assertSame(0, app(AiQuota::class)->userTokensThisMonth($this->teacher));
    }

    #[Test]
    public function failed_and_blocked_calls_add_no_tokens(): void
    {
        config(['lapis.ai.user_monthly_tokens' => 10]);

        $this->spend(null, null, status: AiUsageEvent::FAILED);
        $this->spend(null, null, status: AiUsageEvent::BLOCKED);

        $this->assertSame(0, app(AiQuota::class)->userTokensThisMonth($this->teacher));
        $this->ask();
    }

    #[Test]
    public function an_empty_ceiling_is_no_ceiling_and_zero_is_shut(): void
    {
        config(['lapis.ai.user_monthly_tokens' => null]);
        $this->spend(10_000_000, 10_000_000);
        $this->ask();

        config(['lapis.ai.user_monthly_tokens' => 0]);
        AiUsageEvent::query()->delete();

        $this->expectException(AiQuotaExceeded::class);
        $this->ask();
    }

    #[Test]
    public function a_plan_version_figure_wins_over_the_platform_one_in_both_directions(): void
    {
        config(['lapis.ai.user_monthly_tokens' => 1000]);

        $this->contractNewLimitsFor($this->organization, 'base', ['ai_user_tokens' => ['monthly' => 5000]]);
        $this->assertSame(5000, app(AiQuota::class)->userMonthlyTokenLimit($this->organization));

        $this->contractNewLimitsFor($this->organization, 'base', ['ai_user_tokens' => ['monthly' => 100]]);
        $this->spend(80, 20);

        $this->expectException(AiQuotaExceeded::class);
        $this->ask();
    }

    #[Test]
    public function the_backoffice_stores_the_allowance_and_it_is_applied_at_boot(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true]);

        $this->actingAs($admin)
            ->put('/admin/ai', [
                'ai_enabled' => true,
                'ai_provider' => 'fake',
                'ai_model' => 'modelo-de-teste',
                'ai_quotas' => [AiQuota::USER_TOKENS_LIMIT_KEY => ['monthly' => 750000]],
            ])
            ->assertSessionHasNoErrors();

        $this->applyStoredSettings();
        $this->assertSame(750000, config('lapis.ai.user_monthly_tokens'));
        $this->assertNull(config('lapis.ai.quotas.'.AiQuota::USER_TOKENS_LIMIT_KEY));

        // Left blank by the operator: stored null, no ceiling.
        PlatformSetting::current()->update(['ai_quotas' => [AiQuota::USER_TOKENS_LIMIT_KEY => ['monthly' => null]]]);
        $this->applyStoredSettings();
        $this->assertNull(config('lapis.ai.user_monthly_tokens'));
    }

    #[Test]
    public function the_backoffice_keeps_the_allowance_key_closed(): void
    {
        $admin = User::factory()->create(['is_platform_admin' => true]);

        foreach ([['monthly' => -1], ['monthly' => 'muito'], ['user_daily' => 5], ['outra' => 5]] as $value) {
            $this->actingAs($admin)
                ->from('/admin/ai')
                ->put('/admin/ai', ['ai_enabled' => true, 'ai_quotas' => [AiQuota::USER_TOKENS_LIMIT_KEY => $value]])
                ->assertSessionHasErrors();
        }

        $this->assertNotContains(AiQuota::USER_TOKENS_LIMIT_KEY, array_column(AiCapability::cases(), 'value'));
    }

    // ------------------------------------------- the Base plan's help ceiling

    #[Test]
    public function base_gets_ten_questions_a_day(): void
    {
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->ask();
        }

        try {
            $this->ask();
            $this->fail('An eleventh question went through on Base.');
        } catch (AiQuotaExceeded $exception) {
            $this->assertSame('user_daily', $exception->scope());
            $this->assertStringContainsString('10', $exception->publicMessage());
        }

        // Tomorrow it starts again.
        $this->travel(1)->days();
        $this->ask();
    }

    #[Test]
    #[DataProvider('paidPlans')]
    public function paid_plans_stay_at_sixty(string $planKey): void
    {
        $this->moveTo($planKey);

        $this->assertSame(60, $this->helpDaily());

        for ($attempt = 0; $attempt < 11; $attempt++) {
            $this->ask();
        }

        $this->assertNull(app(AiQuota::class)->poolLimit($this->organization, 'user_monthly'));
    }

    /** @return array<string, array{string}> */
    public static function paidPlans(): array
    {
        return ['pro' => ['pro'], 'institutional' => ['institutional']];
    }

    #[Test]
    public function the_base_ceiling_touches_only_the_help_assistant_per_user_window(): void
    {
        $quota = app(AiQuota::class);

        $this->assertSame(3000, $quota->limit($this->organization, AiCapability::HelpAssistant, 'organization_monthly'));
        $this->assertSame(40, $quota->limit($this->organization, AiCapability::PedagogicalAnalysis, 'user_daily'));
    }

    #[Test]
    public function the_platform_figure_can_tighten_base_and_never_raise_it(): void
    {
        foreach ([[500, 10], [60, 10], [5, 5], [0, 0], [null, 10]] as [$global, $expected]) {
            config(['lapis.ai.quotas.help_assistant.user_daily' => $global]);

            $this->assertSame($expected, $this->helpDaily(), 'global '.var_export($global, true));
        }

        // The stored backoffice number goes the same way.
        PlatformSetting::current()->update([
            'ai_enabled' => true,
            'ai_provider' => 'fake',
            'ai_model' => 'modelo-de-teste',
            'ai_quotas' => ['help_assistant' => ['user_daily' => 200]],
        ]);
        $this->applyStoredSettings();

        $this->assertSame(200, config('lapis.ai.quotas.help_assistant.user_daily'));
        $this->assertSame(10, $this->helpDaily());
    }

    #[Test]
    public function a_base_plan_version_that_sets_its_own_figure_wins_over_the_ceiling(): void
    {
        $this->contractNewLimitsFor($this->organization, 'base', ['ai_quota' => ['help_assistant' => ['user_daily' => 25]]]);

        $this->assertSame(25, $this->helpDaily());
    }

    #[Test]
    public function it_follows_the_plan_key_so_every_base_version_has_it(): void
    {
        // Contracted on whatever was current at sign-up; a newer version
        // changes nothing for this organization, and it has the ceiling anyway.
        $this->assertSame(10, $this->helpDaily());

        $this->publishNextVersionOf('base');
        $this->assertSame(10, $this->helpDaily());

        $newcomer = User::factory()->create()->personalOrganization();
        $this->assertSame(10, app(AiQuota::class)->limit($newcomer, AiCapability::HelpAssistant, 'user_daily'));
    }

    #[Test]
    public function a_pro_trial_has_the_pro_figure_and_the_base_one_returns_when_it_ends(): void
    {
        app(ActivateProTrial::class)->activate($this->teacher, $this->organization);
        app(Entitlements::class)->flush();

        $this->assertSame(60, $this->helpDaily());

        $this->travel(90)->days();
        app(Entitlements::class)->flush();

        $this->assertSame(10, $this->helpDaily());
    }

    #[Test]
    public function a_module_override_grants_the_capability_and_not_a_higher_ceiling(): void
    {
        OrganizationModuleOverride::withoutGlobalScope('organization')->updateOrCreate(
            [
                'organization_id' => $this->organization->getKey(),
                'module_id' => Module::where('key', 'help_assistant')->firstOrFail()->getKey(),
            ],
            ['enabled' => true],
        );
        app(Entitlements::class)->flush();

        $this->assertSame(10, $this->helpDaily());
    }

    #[Test]
    public function without_a_subscription_in_force_only_the_platform_figure_applies(): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())
            ->delete();

        $this->assertSame(60, $this->helpDaily());
        $this->assertSame(500000, app(AiQuota::class)->userMonthlyTokenLimit($this->organization));
    }

    // ---------------------------------------------------------------- helpers

    private function helpDaily(): ?int
    {
        return app(AiQuota::class)->limit($this->organization, AiCapability::HelpAssistant, 'user_daily');
    }

    private function moveTo(string $planKey): void
    {
        app(ChangeOrganizationPlan::class)->to($this->organization->fresh(), Plan::where('key', $planKey)->firstOrFail());
        app(Entitlements::class)->flush();
    }

    private function applyStoredSettings(): void
    {
        (new class(app()) extends AppServiceProvider
        {
            public function reapply(): void
            {
                $this->applyPlatformAiSettings();
            }
        })->reapply();
    }

    private function spend(
        ?int $input,
        ?int $output,
        string $status = AiUsageEvent::SUCCEEDED,
        string $capability = 'ai_reports',
        ?Organization $organization = null,
        ?User $user = null,
        ?string $at = null,
    ): void {
        AiUsageEvent::create([
            'organization_id' => ($organization ?? $this->organization)->getKey(),
            'user_id' => ($user ?? $this->teacher)->getKey(),
            'capability' => $capability,
            'use_case' => AiUseCase::ReportSectionRewrite,
            'provider' => 'fake',
            'model' => 'modelo-de-teste',
            'input_tokens' => $input,
            'output_tokens' => $output,
            'status' => $status,
            'created_at' => $at ?? now(),
        ]);
    }

    private function ask(): void
    {
        app(AiGateway::class)->ask(new AiAsk(
            useCase: AiUseCase::HelpAnswer,
            instruction: 'Responde a partir dos artigos do Centro de Ajuda.',
            content: app(AiPayloadSanitizer::class)->sanitise('Como crio uma turma?'),
            promptVersion: 'teste/1',
            class: new SchoolClass,
        ), $this->teacher);
    }

    // ------------------------------------------------------- failed, billed

    #[Test]
    public function a_failed_call_the_engine_answered_counts_towards_the_allowance(): void
    {
        $engine = app(FakeAiTextProvider::class);
        $engine->willFail(AiRequestFailed::truncatedAnswer('MAX_TOKENS')->withUsage(300, 700, 'modelo-que-respondeu'));

        // The scripted success from setUp goes first.
        $this->ask();
        $before = app(AiQuota::class)->userTokensThisMonth($this->teacher);

        try {
            $this->ask();
            $this->fail('The engine did not fail.');
        } catch (AiRequestFailed) {
        }

        $event = AiUsageEvent::query()->where('status', AiUsageEvent::FAILED)->sole();

        $this->assertSame([300, 700, 1000], [$event->input_tokens, $event->output_tokens, $event->total_tokens]);
        $this->assertSame('modelo-que-respondeu', $event->model);
        $this->assertSame($before + 1000, app(AiQuota::class)->userTokensThisMonth($this->teacher));
    }

    #[Test]
    public function a_failed_call_with_no_answer_records_no_tokens(): void
    {
        app(FakeAiTextProvider::class)->willFail(AiRequestFailed::timedOut(20));
        $this->ask();

        try {
            $this->ask();
            $this->fail('The engine did not fail.');
        } catch (AiRequestFailed) {
        }

        $event = AiUsageEvent::query()->where('status', AiUsageEvent::FAILED)->sole();

        $this->assertNull($event->input_tokens);
        $this->assertNull($event->output_tokens);
        $this->assertNull($event->total_tokens);
        $this->assertSame('modelo-de-teste', $event->model);
    }

    // ------------------------------------------------- what the teacher sees

    #[Test]
    public function the_plan_page_shows_the_percentage_used_capped_at_one_hundred(): void
    {
        config(['lapis.ai.user_monthly_tokens' => 1000]);

        $this->assertSame(0, $this->shownPercentage());

        $this->spend(200, 139);
        $this->assertSame(33, $this->shownPercentage());

        $this->spend(900, 900);
        $this->assertSame(100, $this->shownPercentage());
    }

    #[Test]
    public function the_percentage_is_hidden_without_a_ceiling_or_without_ai(): void
    {
        config(['lapis.ai.user_monthly_tokens' => null]);
        $this->assertNull($this->shownPercentage());

        config(['lapis.ai.user_monthly_tokens' => 1000, 'lapis.ai.driver' => null]);
        $this->assertNull($this->shownPercentage());

        config(['lapis.ai.driver' => 'fake']);
        OrganizationSubscription::withoutGlobalScope('organization')
            ->where('organization_id', $this->organization->getKey())
            ->delete();
        app(Entitlements::class)->flush();
        $this->assertNull($this->shownPercentage());
    }

    private function shownPercentage(): ?int
    {
        $shown = null;

        $this->actingAs($this->teacher)
            ->get(route('settings.plan.edit'))
            ->assertInertia(function (AssertableInertia $page) use (&$shown): void {
                $shown = $page->toArray()['props']['aiUsagePercent'];
            });

        return $shown;
    }
}
