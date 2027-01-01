<?php

namespace Tests\Feature\Ai;

use App\Models\AiUsageEvent;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Budget\AiBudgetExceeded;
use App\Services\Ai\Budget\AiBudgetPriceBook;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiQuotaExceeded;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Support\Entitlements\Entitlements;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AllAiFeaturesOn;
use Tests\TestCase;
use Throwable;

/**
 * THE FOUR PEDAGOGICAL FEATURES, ONE LIMIT AT A TIME, through the same door
 * (`AiGateway::ask`) the services use. The gateway tests prove each limit on
 * one capability; this proves that none of the four gets past any of them:
 *
 *   - the plan's right (`ai_*`): Base has none of the four;
 *   - the per-user daily and per-organization monthly quotas, per capability;
 *   - the per-minute rate, per user and per organization;
 *   - the global monthly budget, which fails closed (no figure is printed).
 *
 * Every refusal is metered as `blocked` and nothing reaches the engine.
 */
class AiPedagogicalLimitsTest extends TestCase
{
    use RefreshDatabase;

    private FakeAiTextProvider $engine;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'lapis.ai.driver' => 'fake',
            'lapis.ai.model' => 'fake-model',
            'lapis.ai.per_minute' => 1000,
            'lapis.ai.organization_per_minute' => 1000,
        ]);
        $this->app->bind(AiFeatureSwitches::class, AllAiFeaturesOn::class);
        $this->engine = app(FakeAiTextProvider::class)->willReturn('SINTESE: Uma leitura.');
    }

    /** @return array<string, array{AiUseCase}> */
    public static function pedagogical(): array
    {
        return [
            'resultados' => [AiUseCase::AssessmentAnalysis],
            'estratégias' => [AiUseCase::PedagogicalStrategySuggestion],
            'relatórios' => [AiUseCase::ReportSectionRewrite],
            'análise da turma' => [AiUseCase::PedagogicalAnalysis],
        ];
    }

    private function teacher(AiUseCase $useCase, bool $granted = true): User
    {
        $user = User::factory()->create();
        $organization = $user->personalOrganization();
        app(CurrentOrganization::class)->set($organization);

        if ($granted) {
            $this->grant($organization, $useCase);
        }

        return $user;
    }

    private function grant(Organization $organization, AiUseCase $useCase): void
    {
        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->getKey(),
            'module_id' => Module::where('key', $useCase->capability()?->value)->firstOrFail()->getKey(),
            'enabled' => true,
        ]);

        app(Entitlements::class)->flush();
    }

    private function ask(AiUseCase $useCase, User $user): void
    {
        app(AiGateway::class)->ask(new AiAsk(
            useCase: $useCase,
            instruction: 'Instrução de teste.',
            content: app(AiPayloadSanitizer::class)->sanitise('Conteúdo agregado de teste.'),
            promptVersion: 'teste/1',
            class: new SchoolClass,
        ), $user);
    }

    private function quota(AiUseCase $useCase, ?int $userDaily, ?int $organizationMonthly): void
    {
        $key = 'lapis.ai.quotas.'.$useCase->capability()?->value;
        config([$key.'.user_daily' => $userDaily, $key.'.organization_monthly' => $organizationMonthly]);
    }

    /**
     * @template TRefusal of Throwable
     *
     * @param  class-string<TRefusal>  $expected
     * @return TRefusal
     */
    private function refused(AiUseCase $useCase, User $user, string $expected): Throwable
    {
        $sentBefore = $this->engine->lastRequest();

        try {
            $this->ask($useCase, $user);
        } catch (Throwable $exception) {
            $this->assertInstanceOf($expected, $exception);
            $this->assertSame($sentBefore, $this->engine->lastRequest(), 'a refused request reached the engine');

            return $exception;
        }

        $this->fail('The request went through.');
    }

    #[Test]
    #[DataProvider('pedagogical')]
    public function base_does_not_include_it_and_the_refusal_names_the_plan(AiUseCase $useCase): void
    {
        $user = $this->teacher($useCase, granted: false);

        $this->assertSame('plan', app(AiGateway::class)->unavailableReasonFor($useCase, new SchoolClass));
        $refusal = $this->refused($useCase, $user, AiUnavailable::class);
        $this->assertSame('plan', $refusal->reason());
        $this->assertNull($this->engine->lastRequest());
    }

    #[Test]
    #[DataProvider('pedagogical')]
    public function the_per_user_daily_quota_stops_the_next_request(AiUseCase $useCase): void
    {
        $this->quota($useCase, userDaily: 1, organizationMonthly: null);
        $user = $this->teacher($useCase);

        $this->ask($useCase, $user);
        $refusal = $this->refused($useCase, $user, AiQuotaExceeded::class);

        $this->assertSame('user_daily', $refusal->scope());
        $this->assertSame(1, AiUsageEvent::query()->where('use_case', $useCase->value)->where('status', AiUsageEvent::BLOCKED)->count());
    }

    #[Test]
    #[DataProvider('pedagogical')]
    public function the_per_organization_monthly_quota_stops_the_next_request(AiUseCase $useCase): void
    {
        $this->quota($useCase, userDaily: null, organizationMonthly: 1);
        $user = $this->teacher($useCase);

        $this->ask($useCase, $user);
        $this->assertSame('organization_monthly', $this->refused($useCase, $user, AiQuotaExceeded::class)->scope());

        // The ceiling is the ORGANIZATION's: a colleague who has asked nothing is stopped too.
        $colleague = User::factory()->create();
        $user->personalOrganization()->members()->attach($colleague, ['joined_at' => now()]);
        $this->assertSame('organization_monthly', $this->refused($useCase, $colleague, AiQuotaExceeded::class)->scope());
    }

    #[Test]
    #[DataProvider('pedagogical')]
    public function the_per_minute_rate_holds_for_the_user_and_for_the_organization(AiUseCase $useCase): void
    {
        $this->quota($useCase, userDaily: null, organizationMonthly: null);
        config(['lapis.ai.per_minute' => 1]);
        $user = $this->teacher($useCase);

        $this->ask($useCase, $user);
        $this->refused($useCase, $user, AiQuotaExceeded::class);
        $this->assertSame('rate_limited', AiUsageEvent::query()->where('status', AiUsageEvent::BLOCKED)->latest('id')->firstOrFail()->error_category);

        config(['lapis.ai.per_minute' => 1000, 'lapis.ai.organization_per_minute' => 1]);
        $colleague = User::factory()->create();
        $user->personalOrganization()->members()->attach($colleague, ['joined_at' => now()]);
        $this->refused($useCase, $colleague, AiQuotaExceeded::class);
    }

    #[Test]
    #[DataProvider('pedagogical')]
    public function the_monthly_token_allowance_of_the_user_stops_the_next_request(AiUseCase $useCase): void
    {
        $this->quota($useCase, userDaily: null, organizationMonthly: null);
        config(['lapis.ai.user_monthly_tokens' => 1]);
        $user = $this->teacher($useCase);

        // The call that crosses the line still goes through; the next one does not.
        $this->ask($useCase, $user);
        $this->assertSame('user_monthly_tokens', $this->refused($useCase, $user, AiQuotaExceeded::class)->scope());
    }

    #[Test]
    #[DataProvider('pedagogical')]
    public function without_a_configured_monthly_budget_nothing_is_sent(AiUseCase $useCase): void
    {
        config(['lapis.ai.budget.monthly_cents' => null]);
        $user = $this->teacher($useCase);

        $refusal = $this->refused($useCase, $user, AiBudgetExceeded::class);

        $this->assertSame(AiBudgetExceeded::UNCONFIGURED, $refusal->scope());
        $this->assertNull($this->engine->lastRequest());
        $this->assertSame(0, AiUsageEvent::query()->billable()->count());
    }

    #[Test]
    #[DataProvider('pedagogical')]
    public function an_exhausted_monthly_budget_refuses_before_the_engine(AiUseCase $useCase): void
    {
        // One cent of budget and a price that makes any request cost more than that.
        $this->app->bind(AiBudgetPriceBook::class);
        config([
            'lapis.ai.budget.monthly_cents' => '1',
            'lapis.ai.budget.usd_to_eur' => '1',
            'lapis.ai.budget.surcharge_percent' => '0',
            'lapis.ai.prices' => ['fake-model' => ['input' => 0, 'output' => 1_000_000.0]],
        ]);
        $user = $this->teacher($useCase);

        $refusal = $this->refused($useCase, $user, AiBudgetExceeded::class);

        $this->assertSame(AiBudgetExceeded::EXHAUSTED, $refusal->scope());
        $this->assertNull($this->engine->lastRequest());
    }
}
