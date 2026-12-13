<?php

namespace Tests\Feature\Ai;

use App\Models\AiUsageEvent;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\User;
use App\Services\Ai\Gateway\AiUseCase;
use App\Support\Retention\RetentionPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O consumo de IA por utilizador, do operador da plataforma (ADR-0019): quem lá
 * chega, o que soma, o que exporta, o que audita e o que se conserva.
 */
class AiUsagePerUserTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-12 12:00', (string) config('app.timezone')));

        $this->operator = $this->admin(usageInsights: true);
    }

    private function admin(bool $usageInsights): User
    {
        $user = User::factory()->create();
        $user->forceFill(['is_platform_admin' => true, 'can_view_usage_insights' => $usageInsights])->save();

        return $user;
    }

    private function event(
        ?User $user,
        ?Organization $organization,
        string $at = '2026-12-05 10:00:00',
        string $status = AiUsageEvent::SUCCEEDED,
        ?int $input = 1000,
        ?int $output = 500,
        string $model = 'claude-sonnet-5-5',
        string $capability = 'ai_reports',
    ): AiUsageEvent {
        return AiUsageEvent::create([
            'organization_id' => $organization?->getKey(),
            'user_id' => $user?->getKey(),
            'capability' => $capability,
            'use_case' => AiUseCase::ReportSectionRewrite,
            'provider' => 'anthropic',
            'model' => $model,
            'input_tokens' => $status === AiUsageEvent::SUCCEEDED ? $input : null,
            'output_tokens' => $status === AiUsageEvent::SUCCEEDED ? $output : null,
            'status' => $status,
            'created_at' => $at,
        ]);
    }

    /** @return array<string, mixed> */
    private function props(array $query = []): array
    {
        $props = [];

        $this->actingAs($this->operator)->get(route('admin.ai.users.index', $query))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$props): void {
                $page->component('admin/AiUsers');
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    // ---------------------------------------------------------------- acesso

    #[Test]
    public function only_an_authorised_platform_admin_reaches_the_screen_and_the_export(): void
    {
        $teacher = User::factory()->create();
        $flagOnly = User::factory()->create();
        $flagOnly->forceFill(['can_view_usage_insights' => true])->save();

        foreach ([$teacher, $flagOnly, $this->admin(usageInsights: false)] as $refused) {
            $this->actingAs($refused)->get('/admin/ai/users')->assertForbidden();
            $this->actingAs($refused)->get('/admin/ai/users/export')->assertForbidden();
        }

        $this->assertSame(0, AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'like', 'admin.ai_usage_%')->count());

        $this->actingAs($this->operator)->get('/admin/ai/users')->assertOk();
        $this->actingAs($this->operator)->get('/admin/ai/users/export')->assertOk();
    }

    #[Test]
    public function a_guest_is_sent_to_sign_in(): void
    {
        $this->get('/admin/ai/users')->assertRedirect('/login');
    }

    // ---------------------------------------------------------------- somas

    #[Test]
    public function it_sums_one_row_per_person_and_account(): void
    {
        $ana = User::factory()->create(['name' => 'Ana Exemplo']);
        $school = Organization::factory()->create(['name' => 'Escola Exemplo']);

        $this->event($ana, $school, '2026-12-03 09:00:00');
        $this->event($ana, $school, '2026-12-07 15:30:00', input: 2000, output: 1000, capability: 'ai_followup');
        $this->event($ana, $school, '2026-12-08 09:00:00', AiUsageEvent::FAILED);
        $this->event($ana, $school, '2026-12-09 09:00:00', AiUsageEvent::BLOCKED, capability: 'help_assistant');

        $props = $this->props();

        $this->assertCount(1, $props['rows']);
        $row = $props['rows'][0];
        $this->assertSame('Ana Exemplo', $row['user']);
        $this->assertSame('Escola Exemplo', $row['account']);
        $this->assertSame(4, $row['requests']);
        $this->assertSame(2, $row['succeeded']);
        $this->assertSame(1, $row['failed']);
        $this->assertSame(1, $row['blocked']);
        $this->assertSame(3000, $row['input_tokens']);
        $this->assertSame(1500, $row['output_tokens']);
        // 3000 × 2 + 1500 × 10, por milhão.
        $this->assertEqualsWithDelta(0.021, $row['cost'], 0.0000001);
        $this->assertFalse($row['unpriced']);
        // O pedido bloqueado não é uma funcionalidade usada nem o último uso.
        $this->assertSame(['IA no acompanhamento do aluno', 'IA nos relatórios'], $row['capabilities']);
        $this->assertStringStartsWith('2026-12-08T09:00:00', $row['last_used_at']);
        $this->assertSame(1, $props['totals']['users']);
        $this->assertSame(4, $props['totals']['requests']);
    }

    #[Test]
    public function rows_without_a_user_or_account_stay_in_the_totals(): void
    {
        $school = Organization::factory()->create(['name' => 'Escola Exemplo']);

        $this->event(null, $school);
        $this->event(null, null, capability: 'platform');
        $this->event($this->operator, null, capability: 'platform');

        $props = $this->props();

        $this->assertCount(3, $props['rows']);
        $this->assertSame(3, $props['totals']['requests']);
        $this->assertSame(3000, $props['totals']['input_tokens']);
        $this->assertSame(1, $props['totals']['users']);
        $this->assertContains('Sem utilizador (eliminado ou sistema)', array_column($props['rows'], 'user'));
        $this->assertContains('Sem conta (plataforma ou conta eliminada)', array_column($props['rows'], 'account'));
    }

    #[Test]
    public function a_month_starts_at_its_first_second_and_ends_before_the_next(): void
    {
        $ana = User::factory()->create();

        $this->event($ana, null, '2026-10-31 23:59:59', input: 1);
        $this->event($ana, null, '2026-11-01 00:00:00', input: 10);
        $this->event($ana, null, '2026-11-30 23:59:59', input: 100);
        $this->event($ana, null, '2026-12-01 00:00:00', input: 1000);

        $this->assertSame(110, $this->props(['month' => '2026-11'])['totals']['input_tokens']);
        $this->assertSame(1000, $this->props()['totals']['input_tokens']);
    }

    #[Test]
    public function a_short_month_is_read_correctly_on_the_last_day_of_a_long_one(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00', (string) config('app.timezone')));
        $this->event(User::factory()->create(), null, '2026-11-30 10:00:00');

        $props = $this->props(['month' => '2026-11']);

        $this->assertSame('2026-11', $props['month']);
        $this->assertSame(1, $props['totals']['requests']);
    }

    #[Test]
    public function the_month_selector_covers_the_retention_window(): void
    {
        $props = $this->props();

        $this->assertSame('2026-12', $props['month']);
        $this->assertCount(13, $props['months']);
        $this->assertSame('2026-12', $props['months'][0]);
        $this->assertSame('2025-12', $props['months'][12]);
    }

    #[Test]
    public function a_malformed_month_is_refused(): void
    {
        $this->actingAs($this->operator)->get('/admin/ai/users?month=novembro')->assertSessionHasErrors('month');
    }

    // ---------------------------------------------------------------- quota

    #[Test]
    public function the_current_month_shows_each_persons_tokens_across_accounts_against_the_ceiling(): void
    {
        config(['lapis.ai.user_monthly_tokens' => 4000]);
        $ana = User::factory()->create(['name' => 'Ana Exemplo']);

        $this->event($ana, $ana->personalOrganization());
        $this->event($ana, Organization::factory()->create());
        $this->event($ana, null, '2026-11-05 10:00:00');
        $this->event(null, null);

        $rows = collect($this->props()['rows']);

        foreach ($rows->where('user', 'Ana Exemplo') as $row) {
            $this->assertSame(['tokens' => 3000, 'ceiling' => 4000], $row['quota']);
        }

        $this->assertNull($rows->firstWhere('user', 'Sem utilizador (eliminado ou sistema)')['quota']);
        // O teto de um mês passado não se guarda, por isso não se mostra.
        $this->assertNull($this->props(['month' => '2026-11'])['rows'][0]['quota']);
    }

    // ---------------------------------------------------------------- custo

    #[Test]
    public function a_model_without_a_price_has_no_cost_and_is_declared_as_left_out(): void
    {
        $ana = User::factory()->create(['name' => 'Ana Exemplo']);
        $bruno = User::factory()->create(['name' => 'Bruno Exemplo']);

        $this->event($ana, null, input: 1_000_000, output: 1_000_000, model: 'claude-opus-5-5');
        $this->event($ana, null, model: 'modelo.sem-preco');
        $this->event($bruno, null, input: 10, output: 10, model: 'modelo.sem-preco');

        $props = $this->props();
        $rows = collect($props['rows'])->keyBy('user');

        $this->assertEqualsWithDelta(24.0, $rows['Ana Exemplo']['cost'], 0.0000001);
        $this->assertTrue($rows['Ana Exemplo']['unpriced']);
        $this->assertNull($rows['Bruno Exemplo']['cost']);
        $this->assertTrue($rows['Bruno Exemplo']['unpriced']);
        $this->assertEqualsWithDelta(24.0, $props['totals']['cost'], 0.0000001);
        $this->assertTrue($props['totals']['unpriced']);
        $this->assertNull(collect($props['models'])->firstWhere('model', 'modelo.sem-preco')['cost']);
    }

    #[Test]
    public function a_blocked_request_on_an_unpriced_model_leaves_nothing_out(): void
    {
        $this->event(User::factory()->create(), null, status: AiUsageEvent::BLOCKED, model: 'none');

        $props = $this->props();

        $this->assertFalse($props['totals']['unpriced']);
        $this->assertSame([], $props['models']);
    }

    // ---------------------------------------------------------------- CSV

    #[Test]
    public function the_export_carries_the_month_and_neutralises_formulas(): void
    {
        $mallory = User::factory()->create(['name' => '=HYPERLINK("http://exemplo.invalid")']);
        $split = Organization::factory()->create(['name' => 'Escola;+SOMA(A1)']);

        $this->event($mallory, $split);
        $this->event($mallory, $split, '2026-11-05 10:00:00');

        $response = $this->actingAs($this->operator)->get('/admin/ai/users/export?month=2026-12');

        $response->assertOk();
        $this->assertStringContainsString('Lapispro-consumo-ia-2026-12.csv', (string) $response->headers->get('Content-Disposition'));

        $content = $response->streamedContent();
        $this->assertStringStartsWith("\u{FEFF}", $content);

        $lines = array_values(array_filter(explode("\n", substr($content, 3))));
        $this->assertCount(2, $lines);

        $fields = str_getcsv($lines[1], ';', '"', '');
        $this->assertSame('\'=HYPERLINK("http://exemplo.invalid")', $fields[0]);
        $this->assertSame("Escola;'+SOMA(A1)", $fields[1]);
        $this->assertSame('1', $fields[2]);
        $this->assertSame('0,0070', $fields[8]);
        $this->assertSame('2026-12-05 10:00', $fields[11]);
    }

    // ---------------------------------------------------------------- auditoria

    #[Test]
    public function views_and_exports_are_audited_on_the_platform_trail(): void
    {
        $this->actingAs($this->operator)->get('/admin/ai/users')->assertOk();
        $this->actingAs($this->operator)->get('/admin/ai/users')->assertOk();
        $this->actingAs($this->operator)->get('/admin/ai/users?month=2026-11')->assertOk();
        $this->actingAs($this->operator)->get('/admin/ai/users/export')->assertOk();
        $this->actingAs($this->operator)->get('/admin/ai/users/export')->assertOk();

        $events = AuditEvent::query()->withoutGlobalScope('organization')->where('event', 'like', 'admin.ai_usage_%')->get();

        $this->assertCount(2, $events->where('event', 'admin.ai_usage_viewed'));
        $this->assertCount(2, $events->where('event', 'admin.ai_usage_exported'));
        $this->assertTrue($events->every(fn (AuditEvent $event): bool => $event->organization_id === null && $event->causer_id === $this->operator->id));
        $this->assertSame(['month' => '2026-12'], $events->firstWhere('event', 'admin.ai_usage_exported')?->properties);
    }

    // ---------------------------------------------------------------- conservação

    #[Test]
    public function the_prune_keeps_thirteen_calendar_months_by_default(): void
    {
        $old = $this->event(null, null, '2025-11-30 23:59:59');
        $oldestKept = $this->event(null, null, '2025-12-01 00:00:00');
        $current = $this->event(null, null, '2026-12-12 09:00:00');

        $this->artisan('ai-usage:prune')->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($oldestKept);
        $this->assertModelExists($current);
    }

    #[Test]
    public function the_prune_never_reaches_the_current_month(): void
    {
        config(['retention.ai_usage_months' => 0]);
        $lastMonth = $this->event(null, null, '2026-11-30 23:59:59');
        $firstOfMonth = $this->event(null, null, '2026-12-01 00:00:00');

        $this->assertSame(1, app(RetentionPolicy::class)->aiUsageMonths());
        $this->artisan('ai-usage:prune')->assertSuccessful();

        $this->assertModelMissing($lastMonth);
        $this->assertModelExists($firstOfMonth);
    }

    #[Test]
    public function the_prune_is_scheduled_daily(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('ai-usage:prune')->assertSuccessful();
    }
}
