<?php

namespace Tests\Feature\Ai;

use App\Models\AiBudgetOperation;
use App\Models\AiUsageEvent;
use App\Models\Module;
use App\Models\OrganizationModuleOverride;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Ai\Budget\AiBudgetReport;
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
        $this->assertGreaterThan(0, $report['internal_demo']['consumed_cents']);
        $this->assertSame([AiCapability::Assessment->value], array_column($report['internal_demo']['by_capability'], 'key'));

        // …and NOT taken out: the regular budget, the total and the per-user rows still carry it.
        $this->assertSame($settled(), $report['consumed_cents']);
        $this->assertSame($report['consumed_cents'], $report['total']['consumed_cents']);
        $this->assertContains((string) $demo->getKey(), array_column($report['by_user'], 'key'));
        $this->assertSame(3, array_sum(array_column($report['by_capability'], 'calls')));

        // The usage summary of the panel counts it too.
        $this->assertSame(3, app(AiUsageSummary::class)->platform(now()->startOfMonth())['totals']['billable']);
        $this->assertSame(2, AiUsageEvent::query()->where('user_id', $demo->getKey())->where('organization_id', $demo->personalOrganization()->getKey())->count());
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
