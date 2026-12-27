<?php

namespace Tests\Feature\Admin;

use App\Models\AiUsageEvent;
use App\Models\AuditEvent;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\Ai\AiModelCatalog;
use App\Services\Ai\Providers\AnthropicProvider;
use App\Services\Diagnostics\Ai\AiCapabilityProbe;
use Closure;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ApprovesEveryAiVendor;
use Tests\TestCase;

/**
 * The automatic model selection. The vendor is stood in for on both doors — the
 * model list and the messages endpoint — so nothing here touches a network. An
 * empty queue that receives a request fails the test by itself.
 */
class AdminAiModelSelectionTest extends TestCase
{
    use ApprovesEveryAiVendor;
    use RefreshDatabase;

    private const KEY = 'FICTITIOUS-KEY-FOR-TESTS-1234ABCD';

    private const USABLE = <<<'ANSWER'
    SINTESE: Os registos mostram um percurso estável, com um domínio mais consolidado do que os restantes.
    POSITIVOS:
    - Os registos mostram um resultado consolidado em Números e operações.
    ATENCAO:
    - Os registos mostram dois trabalhos de casa por realizar.
    MUDOU:
    - O resultado do período mantém-se face ao período anterior.
    PROXIMO:
    - Pode ser útil verificar com o aluno o que torna Geometria e medida mais difícil.
    CAUTELAS:
    - Um domínio ficou sem resultado no período, pelo que a cobertura é parcial.
    ANSWER;

    private MockHandler $listing;

    private MockHandler $messages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->approveEveryAiVendor();

        // An engine is named, as at boot with the switch on: the model list is only
        // consulted while the global switch lets anything leave (see GlobalAiSwitchContainmentTest).
        config(['lapis.ai.driver' => 'anthropic', 'lapis.ai.key' => null, 'lapis.ai.model' => null]);

        Http::preventStrayRequests();

        $this->listing = new MockHandler;
        $this->messages = new MockHandler;

        $this->app->instance(AiModelCatalog::class, new AiModelCatalog(Closure::fromCallable($this->listing)));
        $this->app->singleton(AnthropicProvider::class, fn (): AnthropicProvider => new AnthropicProvider(
            key: (string) config('lapis.ai.key'),
            model: (string) config('lapis.ai.model'),
            timeout: 20,
            maxOutputTokens: 2048,
            handler: Closure::fromCallable($this->messages),
        ));
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        return $admin;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function configure(array $overrides = []): PlatformSetting
    {
        $settings = PlatformSetting::current();
        $settings->storeAiCredential(self::KEY);
        $settings->forceFill([
            'ai_enabled' => true,
            'ai_provider' => 'anthropic',
            'ai_model' => 'claude-sonnet-5',
            'ai_model_mode' => 'automatic',
            ...$overrides,
        ])->save();

        return $settings;
    }

    private function settings(): PlatformSetting
    {
        return PlatformSetting::query()->sole();
    }

    /**
     * @param  array<string, string>  $models  id => creation date
     */
    private function lists(array $models = ['claude-sonnet-9-preview' => '2026-11-01', 'claude-sonnet-5-5' => '2026-09-01', 'claude-sonnet-5' => '2026-05-01']): void
    {
        $data = [];

        foreach ($models as $id => $date) {
            $data[] = ['type' => 'model', 'id' => $id, 'display_name' => $id, 'created_at' => $date.'T00:00:00Z'];
        }

        $this->listing->append(new Psr7Response(200, ['content-type' => 'application/json'], (string) json_encode([
            'data' => $data,
            'has_more' => false,
            'first_id' => $data[0]['id'],
            'last_id' => $data[count($data) - 1]['id'],
        ])));
    }

    private function answers(string $model, string $text = self::USABLE, ?Closure $beforeReply = null): void
    {
        $response = new Psr7Response(200, ['content-type' => 'application/json'], (string) json_encode([
            'id' => 'msg_ficticio',
            'type' => 'message',
            'role' => 'assistant',
            'model' => $model,
            'content' => [['type' => 'text', 'text' => $text]],
            'stop_reason' => 'end_turn',
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 31, 'output_tokens' => 120],
        ]));

        $this->messages->append($beforeReply === null ? $response : function () use ($beforeReply, $response): Psr7Response {
            $beforeReply();

            return $response;
        });
    }

    private function assertNothingAsked(): void
    {
        $this->assertNull($this->listing->getLastRequest());
        $this->assertNull($this->messages->getLastRequest());
        Http::assertNothingSent();
    }

    private function updates(): int
    {
        return AuditEvent::withoutGlobalScope('organization')->where('event', 'ai.model_updated')->count();
    }

    #[Test]
    public function an_existing_installation_is_manual_and_nothing_is_asked_or_changed(): void
    {
        $settings = PlatformSetting::current();
        $settings->storeAiCredential(self::KEY);
        $settings->forceFill(['ai_enabled' => true, 'ai_provider' => 'anthropic', 'ai_model' => 'Sonnet'])->save();

        $this->assertSame('manual', $this->settings()->ai_model_mode);

        $this->artisan('ai:update-model')->assertSuccessful();

        $this->assertNothingAsked();
        $this->assertSame('Sonnet', $this->settings()->ai_model);
        $this->assertNull($this->settings()->ai_model_checked_at);
    }

    #[Test]
    public function nothing_happens_with_the_engine_off_or_another_vendor(): void
    {
        $this->configure(['ai_enabled' => false]);
        $this->artisan('ai:update-model')->assertSuccessful();

        $this->configure(['ai_provider' => 'gemini']);
        $this->artisan('ai:update-model')->assertSuccessful();

        $this->assertNothingAsked();
        $this->assertSame('claude-sonnet-5', $this->settings()->ai_model);
    }

    #[Test]
    public function it_moves_to_the_newest_stable_model_of_the_family_after_testing_it(): void
    {
        $this->configure();
        $this->lists();
        $this->answers('claude-sonnet-5-5');

        $this->artisan('ai:update-model')->assertSuccessful();

        $settings = $this->settings();
        $this->assertSame('claude-sonnet-5-5', $settings->ai_model);
        $this->assertSame('anthropic', $settings->ai_provider);
        $this->assertTrue($settings->ai_enabled);
        $this->assertSame(self::KEY, $settings->aiCredential());
        $this->assertNotNull($settings->ai_model_changed_at);
        $this->assertNotNull($settings->ai_model_checked_at);

        // Asked the way the application asks, with the fixed fictitious record.
        $sent = json_decode((string) $this->messages->getLastRequest()->getBody(), associative: true);
        $this->assertSame('claude-sonnet-5-5', $sent['model']);
        $this->assertSame(['type' => 'adaptive'], $sent['thinking']);
        $this->assertSame(AiCapabilityProbe::content(), $sent['messages'][0]['content']);

        // Nobody's quota.
        $row = AiUsageEvent::query()->sole();
        $this->assertNull($row->organization_id);
        $this->assertNull($row->user_id);

        $event = AuditEvent::withoutGlobalScope('organization')->where('event', 'ai.model_updated')->sole();
        $this->assertNull($event->organization_id);
        $this->assertSame('claude-sonnet-5', $event->properties['from']);
        $this->assertSame('claude-sonnet-5-5', $event->properties['to']);
        $this->assertStringNotContainsString(self::KEY, (string) json_encode($event->getAttributes()));
    }

    #[Test]
    public function it_never_changes_family(): void
    {
        $this->configure(['ai_model' => 'claude-opus-4-8']);
        $this->lists(['claude-sonnet-5-5' => '2026-09-01', 'claude-opus-5-5' => '2026-08-01', 'claude-opus-4-8' => '2026-01-01']);
        $this->answers('claude-opus-5-5');

        $this->artisan('ai:update-model')->assertSuccessful();

        $this->assertSame('claude-opus-5-5', $this->settings()->ai_model);
    }

    #[Test]
    public function it_never_goes_back_to_an_older_version_that_happens_to_be_the_only_undated_one(): void
    {
        $this->configure(['ai_model' => 'claude-sonnet-5-5']);
        $this->lists(['claude-sonnet-5-5-20260901' => '2026-09-01', 'claude-sonnet-5' => '2026-05-01']);

        $this->artisan('ai:update-model')->assertSuccessful();

        $this->assertSame('claude-sonnet-5-5', $this->settings()->ai_model);
        $this->assertNull($this->messages->getLastRequest());
    }

    /**
     * @return array<string, array{array<string, array{input: float, output: float}>, string, string, string}>
     */
    public static function needsAPerson(): array
    {
        $old = ['input' => 2.0, 'output' => 10.0];

        return [
            'no price' => [['claude-sonnet-5' => $old], 'claude-sonnet-5', 'claude-sonnet-6', 'price_unknown'],
            'dearer output' => [['claude-sonnet-5' => $old, 'claude-sonnet-6' => ['input' => 2.0, 'output' => 12.0]], 'claude-sonnet-5', 'claude-sonnet-6', 'more_expensive'],
            'dearer input' => [['claude-sonnet-5' => $old, 'claude-sonnet-6' => ['input' => 2.5, 'output' => 8.0]], 'claude-sonnet-5', 'claude-sonnet-6', 'more_expensive'],
            'current has no price' => [['claude-sonnet-6' => $old], 'Sonnet', 'claude-sonnet-6', 'current_price_unknown'],
            'unknown to the application' => [['claude-sonnet-5' => $old, 'claude-sonnet-6' => $old], 'claude-sonnet-5', 'claude-sonnet-6', 'unknown_to_application'],
        ];
    }

    /**
     * @param  array<string, array{input: float, output: float}>  $prices
     */
    #[Test]
    #[DataProvider('needsAPerson')]
    public function a_change_that_needs_validation_is_set_aside(array $prices, string $current, string $candidate, string $reason): void
    {
        config(['lapis.ai.prices' => $prices]);
        $this->configure(['ai_model' => $current]);
        $this->lists([$candidate => '2026-12-01', 'claude-sonnet-5' => '2026-05-01']);

        $this->artisan('ai:update-model')->assertSuccessful();

        $this->assertSame($current, $this->settings()->ai_model);
        $this->assertSame($candidate, $this->settings()->ai_model_pending);
        $this->assertNull($this->messages->getLastRequest());
        $this->assertSame(0, $this->updates());

        $this->actingAs($this->admin())->get('/admin/ai')->assertInertia(fn ($page) => $page
            ->where('settings.model_selection.pending', $candidate)
            ->where('settings.model_selection.pending_reason', $reason));
    }

    #[Test]
    public function the_pending_model_is_accepted_in_one_click_after_the_test(): void
    {
        $this->configure(['ai_model_pending' => 'claude-sonnet-6']);
        $this->lists(['claude-sonnet-6' => '2026-12-01', 'claude-sonnet-5' => '2026-05-01']);
        $this->answers('claude-sonnet-6');

        $this->actingAs($this->admin())->post('/admin/ai/model/accept', ['model' => 'claude-sonnet-6'])->assertRedirect();

        $this->assertSame('claude-sonnet-6', $this->settings()->ai_model);
        $this->assertNull($this->settings()->ai_model_pending);
        $this->assertSame('accepted', AuditEvent::withoutGlobalScope('organization')->where('event', 'ai.model_updated')->sole()->properties['trigger']);
        $this->assertNull(AiUsageEvent::query()->sole()->user_id);
    }

    #[Test]
    public function only_the_pending_model_can_be_accepted_and_only_by_an_administrator(): void
    {
        $this->configure(['ai_model_pending' => 'claude-sonnet-6']);

        $this->actingAs(User::factory()->create())->post('/admin/ai/model/accept', ['model' => 'claude-sonnet-6'])->assertForbidden();
        $this->actingAs($this->admin())->post('/admin/ai/model/accept', ['model' => 'claude-opus-5-5'])->assertRedirect();

        $this->assertNothingAsked();
        $this->assertSame('claude-sonnet-5', $this->settings()->ai_model);
    }

    /**
     * @return array<string, array{int, string, string}>
     */
    public static function brokenTests(): array
    {
        return [
            'the vendor fails' => [500, self::USABLE, 'provider_error'],
            'the model cannot take the request' => [400, self::USABLE, 'refused'],
            'the answer cannot be used' => [200, 'OK', 'unparsable_answer'],
        ];
    }

    #[Test]
    #[DataProvider('brokenTests')]
    public function a_model_that_fails_the_test_is_not_adopted(int $status, string $text, string $failure): void
    {
        $this->configure();
        $this->lists();

        if ($status === 200) {
            $this->answers('claude-sonnet-5-5', $text);
        } else {
            $this->messages->append(new Psr7Response($status, ['content-type' => 'application/json'], '{}'));
        }

        $this->artisan('ai:update-model')->assertFailed();

        $this->assertSame('claude-sonnet-5', $this->settings()->ai_model);
        $this->assertSame($failure, $this->settings()->ai_model_failure);
        $this->assertNotNull($this->settings()->ai_model_failed_at);
        $this->assertNull($this->settings()->ai_model_changed_at);
        $this->assertSame(0, $this->updates());
        $this->assertNotSame('claude-sonnet-5-5', config('lapis.ai.model'));
    }

    #[Test]
    public function the_newest_stable_sonnet_within_both_rates_is_preferred_over_an_ineligible_release(): void
    {
        $this->configure();
        $this->lists([
            'claude-sonnet-9-preview' => '2026-12-04',
            'claude-sonnet-6' => '2026-12-03',
            'claude-sonnet-5-5' => '2026-09-01',
            'claude-sonnet-5' => '2026-05-01',
        ]);
        $this->answers('claude-sonnet-5-5');

        $this->artisan('ai:update-model')->assertSuccessful();

        $this->assertSame('claude-sonnet-5-5', $this->settings()->ai_model);
    }

    #[Test]
    public function a_valid_answer_from_a_prefix_match_is_not_accepted(): void
    {
        $this->configure(['ai_model' => 'claude-sonnet-4-5', 'ai_model_pending' => 'claude-sonnet-5']);
        $this->lists(['claude-sonnet-5' => '2026-05-01', 'claude-sonnet-4-5' => '2025-11-01']);
        $this->answers('claude-sonnet-5-5');

        $this->actingAs($this->admin())->post('/admin/ai/model/accept', ['model' => 'claude-sonnet-5'])->assertRedirect();

        $this->assertSame('claude-sonnet-4-5', $this->settings()->ai_model);
        $this->assertSame('unusable_answer', $this->settings()->ai_model_failure);
        $this->assertSame(0, $this->updates());
    }

    #[Test]
    public function a_stale_pending_approval_cannot_override_a_new_choice(): void
    {
        $this->configure(['ai_model_pending' => 'claude-sonnet-6']);
        $this->lists(['claude-sonnet-6' => '2026-12-01', 'claude-sonnet-5' => '2026-05-01']);
        $this->answers('claude-sonnet-6', beforeReply: function (): void {
            $this->settings()->forceFill(['ai_model_pending' => 'claude-sonnet-7'])->save();
        });

        $this->actingAs($this->admin())->post('/admin/ai/model/accept', ['model' => 'claude-sonnet-6'])->assertRedirect();

        $this->assertSame('claude-sonnet-5', $this->settings()->ai_model);
        $this->assertSame('claude-sonnet-7', $this->settings()->ai_model_pending);
        $this->assertSame(0, $this->updates());
    }

    #[Test]
    public function a_known_model_missing_from_the_catalogue_is_not_downgraded(): void
    {
        $this->configure(['ai_model' => 'claude-sonnet-5-5']);
        $this->lists(['claude-sonnet-5' => '2026-05-01']);

        $this->artisan('ai:update-model')->assertSuccessful();

        $this->assertSame('claude-sonnet-5-5', $this->settings()->ai_model);
        $this->assertNull($this->messages->getLastRequest());
    }

    #[Test]
    public function an_outage_cannot_adopt_an_accepted_pending_model(): void
    {
        $this->configure(['ai_model_pending' => 'claude-sonnet-6']);
        $this->listing->append(new Psr7Response(500, [], 'boom'));

        $this->actingAs($this->admin())->post('/admin/ai/model/accept', ['model' => 'claude-sonnet-6'])->assertRedirect();

        $this->assertSame('claude-sonnet-5', $this->settings()->ai_model);
        $this->assertSame('claude-sonnet-6', $this->settings()->ai_model_pending);
        $this->assertNull($this->messages->getLastRequest());
        $this->assertSame(0, $this->updates());
    }

    #[Test]
    public function an_unavailable_list_keeps_the_model(): void
    {
        $this->configure(['ai_model_pending' => 'claude-sonnet-6']);
        $this->listing->append(new Psr7Response(500, [], 'boom'));

        $this->artisan('ai:update-model')->assertFailed();

        $this->assertSame('claude-sonnet-5', $this->settings()->ai_model);
        $this->assertSame('list_unavailable', $this->settings()->ai_model_failure);
        $this->assertSame('claude-sonnet-6', $this->settings()->ai_model_pending);
    }

    #[Test]
    public function turning_the_mode_on_checks_at_once_and_ignores_the_typed_model(): void
    {
        $this->configure(['ai_model_mode' => 'manual']);
        $this->lists();
        $this->answers('claude-sonnet-5-5');

        $this->actingAs($this->admin())->put('/admin/ai', [
            'ai_enabled' => true,
            'ai_provider' => 'anthropic',
            'ai_model' => 'typed-and-ignored',
            'ai_model_mode' => 'automatic',
        ])->assertSessionHasNoErrors();

        $this->assertSame('claude-sonnet-5-5', $this->settings()->ai_model);
    }

    #[Test]
    public function saving_something_else_in_automatic_mode_asks_nothing_and_keeps_the_model(): void
    {
        $this->configure();

        $this->actingAs($this->admin())->put('/admin/ai', [
            'ai_enabled' => true,
            'ai_provider' => 'anthropic',
            'ai_model' => 'a-stale-form',
            'ai_model_mode' => 'automatic',
            'ai_timeout_seconds' => 30,
        ])->assertSessionHasNoErrors();

        $this->assertNothingAsked();
        $this->assertSame('claude-sonnet-5', $this->settings()->ai_model);
    }

    #[Test]
    public function manual_selection_is_always_possible_again(): void
    {
        $this->configure(['ai_model_pending' => 'claude-sonnet-6', 'ai_model_failure' => 'timeout']);
        $this->lists();

        $this->actingAs($this->admin())->put('/admin/ai', [
            'ai_enabled' => true,
            'ai_provider' => 'anthropic',
            'ai_model' => 'claude-sonnet-5-5',
            'ai_model_mode' => 'manual',
        ])->assertSessionHasNoErrors();

        $settings = $this->settings();
        $this->assertSame('manual', $settings->ai_model_mode);
        $this->assertSame('claude-sonnet-5-5', $settings->ai_model);
        $this->assertNull($settings->ai_model_pending);
        $this->assertNull($settings->ai_model_failure);
        $this->assertNotNull($settings->ai_model_changed_at);
        $this->assertNull($this->messages->getLastRequest());
    }

    #[Test]
    public function the_automatic_mode_is_refused_for_another_vendor(): void
    {
        $this->configure(['ai_model_mode' => 'manual']);

        $this->actingAs($this->admin())->put('/admin/ai', [
            'ai_enabled' => true,
            'ai_provider' => 'gemini',
            'ai_model_mode' => 'automatic',
        ])->assertSessionHasErrors('ai_model_mode');

        $this->assertNothingAsked();
    }

    #[Test]
    public function it_runs_once_a_day_without_overlapping(): void
    {
        $event = collect($this->app->make(Schedule::class)->events())
            ->sole(fn ($event) => str_contains((string) $event->command, 'ai:update-model'));

        $this->assertSame('10 4 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
