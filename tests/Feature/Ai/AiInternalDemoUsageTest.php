<?php

namespace Tests\Feature\Ai;

use App\Models\AiBudgetMonth;
use App\Models\AiBudgetOperation;
use App\Models\AiUsageEvent;
use App\Models\Module;
use App\Models\OrganizationModuleOverride;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Ai\Budget\AiBudgetLedger;
use App\Services\Ai\Budget\AiBudgetPriceBook;
use App\Services\Ai\Budget\AiBudgetReport;
use App\Services\Ai\Budget\AiFundingSource;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiCapability;
use App\Services\Ai\Gateway\AiFeatureSwitches;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiUsageSummary;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Support\Entitlements\Entitlements;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\AllAiFeaturesOn;
use Tests\TestCase;

/**
 * THE INTERNAL DEMONSTRATION ACCOUNT SPENDS LIKE A TEACHER, AND IS SEEN APART.
 *
 * The mark (`organizations.is_internal_demo`) takes the account out of the
 * commercial and usage indicators, never out of the AI ledger: its requests
 * go through the same gateway, count in the monthly budget and in the per-user
 * figures, and the Backoffice panel only tells them apart (`internal_demo`).
 */
class AiInternalDemoUsageTest extends TestCase
{
    use RefreshDatabase;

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
        app(FakeAiTextProvider::class)->willReturn('SINTESE: Uma leitura.');

        // The real price book, with a price high enough for each call to cost
        // whole cents: rounded to one cent each, the sums would prove nothing.
        $this->app->bind(AiBudgetPriceBook::class);
        config([
            'lapis.ai.max_output_tokens' => 1000,
            'lapis.ai.budget.usd_to_eur' => '1',
            'lapis.ai.budget.surcharge_percent' => '0',
            'lapis.ai.prices' => [...(array) config('lapis.ai.prices'), 'fake-model' => ['input' => 0, 'output' => 100_000.0]],
        ]);
    }

    private function reservation(User $user, string $month, int $micros): void
    {
        DB::table('ai_budget_operations')->insert([
            'operation_id' => (string) Str::ulid(), 'month' => $month, 'day' => $month.'-01',
            'funding_source' => AiFundingSource::Platform->value, 'provider' => 'fake', 'model' => 'fake-model',
            'capability' => AiCapability::Assessment->value, 'use_case' => AiUseCase::AssessmentAnalysis->value,
            'organization_id' => $user->personalOrganization()->getKey(), 'user_id' => $user->getKey(),
            'status' => AiBudgetOperation::RESERVED, 'reserved_micros' => $micros, 'pricing' => '{}', 'created_at' => now(),
        ]);
    }

    private function teacher(bool $demo): User
    {
        $user = User::factory()->create();
        $organization = $user->personalOrganization();
        $demo && $organization->forceFill(['is_internal_demo' => true])->save();

        OrganizationModuleOverride::withoutGlobalScope('organization')->create([
            'organization_id' => $organization->getKey(),
            'module_id' => Module::where('key', AiCapability::Assessment->value)->firstOrFail()->getKey(),
            'enabled' => true,
        ]);
        app(Entitlements::class)->flush();

        return $user;
    }

    private function ask(User $user): void
    {
        app(CurrentOrganization::class)->set($user->personalOrganization());
        app(AiGateway::class)->ask(new AiAsk(
            useCase: AiUseCase::AssessmentAnalysis,
            instruction: 'Instrução de teste.',
            content: app(AiPayloadSanitizer::class)->sanitise('Conteúdo de teste.'),
            promptVersion: 'teste/1',
            class: new SchoolClass,
        ), $user);
    }

    #[Test]
    public function the_demonstration_spend_is_in_the_budget_the_total_and_the_per_user_figures_and_is_told_apart(): void
    {
        $demo = $this->teacher(demo: true);
        $regular = $this->teacher(demo: false);

        $this->ask($demo);
        $this->ask($demo);
        $this->ask($regular);

        $report = app(AiBudgetReport::class)->currentMonth(withUsers: true);
        $settled = fn (?int $userId = null): int => (int) ceil(AiBudgetOperation::query()
            ->when($userId !== null, fn ($query) => $query->where('user_id', $userId))
            ->where('status', AiBudgetOperation::SETTLED)->sum('settled_micros') / 10_000);

        // Told apart…
        $this->assertSame(1, $report['internal_demo']['organizations']);
        $this->assertSame(2, $report['internal_demo']['calls']);
        $this->assertSame(0, $report['internal_demo']['exempt_calls']);
        $this->assertSame($settled((int) $demo->getKey()), $report['internal_demo']['consumed_cents']);
        $this->assertGreaterThan(1, $report['internal_demo']['consumed_cents']);
        $this->assertSame([AiCapability::Assessment->value], array_column($report['internal_demo']['by_capability'], 'key'));

        // …and NOT taken out: the regular budget, the total and the per-user rows still carry it.
        $this->assertSame($settled(), $report['consumed_cents']);
        $this->assertSame($report['consumed_cents'], $report['total']['consumed_cents']);
        $this->assertGreaterThan($report['internal_demo']['consumed_cents'], $report['consumed_cents'], 'the regular line is the demonstration plus the other teacher');
        $this->assertContains((string) $demo->getKey(), array_column($report['by_user'], 'key'));
        $this->assertSame(3, array_sum(array_column($report['by_capability'], 'calls')));

        // The usage summary of the panel counts it too.
        $this->assertSame(3, app(AiUsageSummary::class)->platform(now()->startOfMonth())['totals']['billable']);
        $this->assertSame(2, AiUsageEvent::query()->where('user_id', $demo->getKey())->where('organization_id', $demo->personalOrganization()->getKey())->count());
    }

    #[Test]
    public function open_reservations_this_month_and_carried_over_are_in_the_line_and_in_the_regular_reserved(): void
    {
        $demo = $this->teacher(demo: true);
        $this->ask($demo);
        $month = app(AiBudgetLedger::class)->currentMonth();

        // One still open this month (the ledger counts it in the month row), one left from last month.
        $this->reservation($demo, $month, 300_000);
        AiBudgetMonth::query()->where('month', $month)->increment('reserved_micros', 300_000);
        $this->reservation($demo, now()->subMonthNoOverflow()->format('Y-m'), 200_000);

        $report = app(AiBudgetReport::class)->currentMonth();

        $this->assertSame(50, $report['internal_demo']['reserved_cents']);
        $this->assertSame(50, $report['reserved_cents']);
        $this->assertSame(50, $report['total']['reserved_cents']);
    }

    #[Test]
    public function an_exempt_operation_of_the_demonstration_account_is_not_in_the_line_and_is_flagged(): void
    {
        $demo = $this->teacher(demo: true);
        config(['lapis.ai.budget.exempt_user_ids' => (string) $demo->getKey(), 'lapis.ai.admin_key' => 'fictitious-administration-key-000']);

        $this->ask($demo);

        $report = app(AiBudgetReport::class)->currentMonth();

        $this->assertSame(0, $report['internal_demo']['calls']);
        $this->assertSame(1, $report['internal_demo']['exempt_calls']);
        $this->assertSame(0, $report['internal_demo']['consumed_cents']);
        $this->assertSame(0, $report['consumed_cents']);
        $this->assertGreaterThan(0, $report['exempt']['consumed_cents']);
    }

    #[Test]
    public function without_a_demonstration_account_the_line_is_empty(): void
    {
        $this->ask($this->teacher(demo: false));

        $report = app(AiBudgetReport::class)->currentMonth();

        $this->assertSame(0, $report['internal_demo']['organizations']);
        $this->assertSame(0, $report['internal_demo']['calls']);
        $this->assertSame(0, $report['internal_demo']['consumed_cents']);
    }

    #[Test]
    public function the_backoffice_ai_page_carries_the_line_for_the_platform_admin(): void
    {
        $demo = $this->teacher(demo: true);
        $this->ask($demo);
        app(CurrentOrganization::class)->forget();

        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        $this->actingAs($admin)->get('/admin/ai')->assertOk()
            ->assertInertia(fn ($page) => $page->where('budget.internal_demo.calls', 1)->where('budget.internal_demo.organizations', 1));
    }
}
