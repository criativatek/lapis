<?php

namespace Tests\Feature\Ai;

use App\Domain\Reporting\SectionKey;
use App\Models\AiUsageEvent;
use App\Models\Enrollment;
use App\Models\Module;
use App\Models\Organization;
use App\Models\OrganizationModuleOverride;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\PlatformSetting;
use App\Models\Report;
use App\Models\ReportSection;
use App\Models\SchoolClass;
use App\Models\SubscriptionStatus;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\Ai\AiExternalCommunication;
use App\Services\Ai\AiModelCatalog;
use App\Services\Ai\AiModelList;
use App\Services\Ai\AiTextProviders;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Providers\AnthropicProvider;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Services\Ai\Providers\GeminiProvider;
use App\Services\Assessment\Progress\BuildStudentProgress;
use App\Services\Reporting\CreateReport;
use App\Support\Entitlements\Entitlements;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Database\Seeders\DemoDataSeeder;
use Database\Seeders\EntitlementsSeeder;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use Tests\Support\ApprovesEveryAiVendor;
use Tests\Support\LiftsAiUseCaseLock;
use Tests\TestCase;

/**
 * THE GLOBAL AI SWITCH WINS OVER EVERYTHING, ON EVERY PATH.
 *
 * With `platform_settings.ai_enabled` off, nothing in the application may talk
 * to an AI vendor — not a teacher's request, not the administrator's tests, not
 * the automatic model update and not the refresh of the vendor's model list —
 * whatever vendor, credential or environment configuration is in place.
 *
 * THE SETUP IS THE HARD CASE ON PURPOSE: the switch is stored off, a vendor and
 * a (fictitious) credential are stored, AND the environment names a driver and a
 * key too. The boot override that shuts the engine is then re-run, exactly as it
 * runs on a real boot. If anything still reaches a vendor from here, it is a
 * path that does not ask the switch.
 *
 * NOTHING HERE LEAVES THE PROCESS. The engine is a spy, Gemini goes through
 * `Http::fake()` with stray requests refused, and Anthropic through a Guzzle
 * mock handler. Every credential is an obvious invention.
 *
 * WHAT IS RECORDED, AS IT IS TODAY: the gateway writes a `blocked` /
 * `provider_unavailable` event for the eight use cases a customer reaches; the
 * two administrator use cases write none. Five of the seven teacher routes
 * answer before they reach the gateway and leave no event either, and neither
 * do the administrator's test and probe. This file documents that; it does not
 * add a trail.
 */
class GlobalAiSwitchContainmentTest extends TestCase
{
    use ApprovesEveryAiVendor;
    use LiftsAiUseCaseLock;
    use RefreshDatabase;

    private const KEY = 'CHAVE-FICTICIA-PARA-TESTES-0000';

    private const GEMINI_ANSWER = [
        'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'OK']]]]],
        'usageMetadata' => ['promptTokenCount' => 3, 'candidatesTokenCount' => 1],
    ];

    protected User $teacher;

    protected Organization $organization;

    protected FakeAiTextProvider $spy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->approveEveryAiVendor();
        // As sete rotas continuam cobertas, incluindo a das ocorrências (fechada no código).
        $this->liftAiUseCaseLock();

        $this->teacher = User::factory()->create(['email' => 'ana.martins@lapis.test']);
        $this->seed(DemoDataSeeder::class);
        $this->organization = $this->teacher->personalOrganization();
        $this->seed(EntitlementsSeeder::class);
        $this->givePlan('pro');

        // Nothing may reach a network, and the spy stands in for the engine.
        Http::fake(fn ($request) => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/models')
            ? Http::response(['models' => [['name' => 'models/gemini-9-flash', 'displayName' => 'Gemini 9 Flash', 'supportedGenerationMethods' => ['generateContent']]]])
            : Http::response(self::GEMINI_ANSWER));
        Http::preventStrayRequests();

        $this->spy = new FakeAiTextProvider('gemini-2.5-flash');
        $this->app->instance(GeminiProvider::class, $this->spy);
    }

    // ------------------------------------------------------------------ state

    #[Test]
    public function the_switch_off_beats_a_driver_and_a_key_in_the_environment(): void
    {
        $this->armSwitch(false);

        $this->assertNull(config('lapis.ai.driver'));
        $this->assertSame('off', app(AiTextProviders::class)->unavailableReason());
        $this->assertFalse(app(AiTextProviders::class)->isConfigured());
        // What the environment said is kept as the fallback, not as the driver.
        $this->assertSame('gemini', config('lapis.ai.environment_provider'));
    }

    #[Test]
    public function the_switch_on_resolves_the_stored_engine(): void
    {
        $this->armSwitch(true);

        $this->assertSame('gemini', config('lapis.ai.driver'));
        $this->assertNull(app(AiTextProviders::class)->unavailableReason());
        $this->assertTrue(app(AiTextProviders::class)->isConfigured());
    }

    // ------------------------------------------------------- the seven routes

    #[Test]
    public function the_seven_teacher_routes_stay_inside_with_the_switch_off(): void
    {
        $this->armSwitch(false);

        foreach ($this->teacherRequests() as $name => [$from, $url, $payload]) {
            $response = $this->actingAs($this->teacher)->from($from)->post($url, $payload);

            $this->assertLessThan(500, $response->getStatusCode(), "{$name} must not fail with a server error.");
            $response->assertRedirect();

            $messages = json_encode(session()->all(), JSON_UNESCAPED_UNICODE);
            $this->assertMatchesRegularExpression(
                '/n[ãa]o est[áa] (configurad|dispon|ativad)|indispon[ií]vel|n[ãa]o foi poss[ií]vel/iu',
                (string) $messages,
                "{$name} must say the assistant is unavailable.",
            );
        }

        $this->assertSame([], $this->spy->received, 'The engine must not be reached.');
        Http::assertNothingSent();
    }

    #[Test]
    public function the_seven_teacher_routes_still_reach_the_engine_with_the_switch_on(): void
    {
        $this->armSwitch(true);

        foreach ($this->teacherRequests() as $name => [$from, $url, $payload]) {
            $before = count($this->spy->received);

            $response = $this->actingAs($this->teacher)->from($from)->post($url, $payload);

            $this->assertLessThan(500, $response->getStatusCode(), "{$name} must not fail with a server error.");
            $this->assertGreaterThan($before, count($this->spy->received), "{$name} must reach the engine when the switch is on.");
        }

        Http::assertNothingSent();
    }

    // ------------------------------------------------------------ the gateway

    #[Test]
    public function every_use_case_is_refused_by_the_gateway_with_the_switch_off(): void
    {
        $this->armSwitch(false);
        $user = $this->grantEveryCapability();

        foreach (AiUseCase::cases() as $useCase) {
            try {
                app(AiGateway::class)->ask($this->ask($useCase), $user);
                $this->fail("{$useCase->value} reached an engine.");
            } catch (AiUnavailable) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame([], $this->spy->received);
        Http::assertNothingSent();

        // A customer's use case leaves one `blocked` row; the administrator's two leave none.
        $this->assertCount(11, AiUseCase::cases());

        foreach (AiUseCase::cases() as $useCase) {
            $events = AiUsageEvent::query()->where('use_case', $useCase->value);

            if ($useCase->capability() === null) {
                $this->assertSame(0, $events->count(), "{$useCase->value} writes no event.");

                continue;
            }

            $this->assertSame(1, $events->count(), "{$useCase->value} writes one event.");
            $event = $events->firstOrFail();
            $this->assertSame(AiUsageEvent::BLOCKED, $event->status);
            $this->assertSame('provider_unavailable', $event->error_category);
        }
    }

    // ---------------------------------------------------------- administration

    #[Test]
    public function the_administrators_test_and_probe_send_nothing_with_the_switch_off(): void
    {
        $this->armSwitch(false);
        $admin = $this->admin();

        $this->actingAs($admin)->post('/admin/ai/test')->assertRedirect();
        $this->actingAs($admin)->post('/admin/ai/probe')->assertRedirect();

        $this->assertSame([], $this->spy->received);
        Http::assertNothingSent();
        $this->assertSame(0, AiUsageEvent::query()->count());
    }

    #[Test]
    public function the_administrators_test_reaches_the_engine_with_the_switch_on(): void
    {
        $this->armSwitch(true);

        $this->actingAs($this->admin())->post('/admin/ai/test')->assertRedirect();

        $this->assertCount(1, $this->spy->received);
    }

    // ------------------------------------------------------ the automatic update

    #[Test]
    public function the_automatic_model_update_is_skipped_with_the_switch_off(): void
    {
        $this->armSwitch(false, provider: 'anthropic', automatic: true);
        $catalog = $this->catalogSpy();

        $this->artisan('ai:update-model')
            ->expectsOutput('ai:update-model: skipped')
            ->assertExitCode(0);

        $this->assertSame(0, $catalog->calls);
        Http::assertNothingSent();
    }

    #[Test]
    public function the_automatic_model_update_asks_the_catalogue_once_with_the_switch_on(): void
    {
        $this->armSwitch(true, provider: 'anthropic', automatic: true);
        $catalog = $this->catalogSpy();

        $this->artisan('ai:update-model')->assertExitCode(1);

        $this->assertSame(1, $catalog->calls);
    }

    // ------------------------------------------------- the model list (the find)

    #[Test]
    public function refreshing_the_model_list_asks_no_vendor_with_the_switch_off(): void
    {
        $this->armSwitch(false);
        $admin = $this->admin();

        foreach (['gemini', 'anthropic'] as $provider) {
            $this->actingAs($admin)->getJson("/admin/ai/models?provider={$provider}&refresh=1")
                ->assertOk()
                ->assertJsonPath('status', AiModelList::SUSPENDED)
                ->assertJsonPath('suspended', true)
                ->assertJsonPath('models', []);

            $this->actingAs($admin)->getJson("/admin/ai/models?provider={$provider}")
                ->assertOk()
                ->assertJsonPath('suspended', true);
        }

        Http::assertNothingSent();
    }

    #[Test]
    public function the_explanation_is_in_portuguese_and_says_the_ai_is_off(): void
    {
        $this->armSwitch(false);

        $message = (string) $this->actingAs($this->admin())
            ->getJson('/admin/ai/models?provider=gemini&refresh=1')
            ->json('message');

        $this->assertStringContainsString('indisponível', $message);
        $this->assertStringContainsString('IA está desativada', $message);
        $this->assertStringContainsString('lista já guardada continua disponível', $message);
    }

    #[Test]
    public function the_list_already_known_stays_readable_with_the_switch_off(): void
    {
        $this->armSwitch(true);
        $admin = $this->admin();

        $this->actingAs($admin)->getJson('/admin/ai/models?provider=gemini&refresh=1')
            ->assertOk()
            ->assertJsonPath('status', AiModelList::OK)
            ->assertJsonPath('models.0.id', 'gemini-9-flash');
        Http::assertSentCount(1);

        PlatformSetting::current()->forceFill(['ai_enabled' => false])->save();
        $this->applySettings();

        foreach (['', '&refresh=1'] as $refresh) {
            $this->actingAs($admin)->getJson("/admin/ai/models?provider=gemini{$refresh}")
                ->assertOk()
                ->assertJsonPath('status', AiModelList::OK)
                ->assertJsonPath('suspended', true)
                ->assertJsonPath('models.0.id', 'gemini-9-flash');
        }

        // Still one: the switch off never asked the vendor again.
        Http::assertSentCount(1);
    }

    #[Test]
    public function the_administration_page_still_opens_with_the_switch_off(): void
    {
        $this->armSwitch(false);

        $this->actingAs($this->admin())->get('/admin/ai')->assertOk();

        Http::assertNothingSent();
    }

    // ---------------------------------------------------------------- adapters

    #[Test]
    public function the_real_gemini_adapter_is_never_built_with_the_switch_off_and_works_with_it_on(): void
    {
        $this->app->forgetInstance(GeminiProvider::class);
        $this->armSwitch(false);

        try {
            app(AiGateway::class)->ask($this->ask(AiUseCase::AdminConnectionTest), $this->admin());
            $this->fail('The adapter was reached.');
        } catch (AiUnavailable) {
            Http::assertNothingSent();
        }

        $this->armSwitch(true);
        $this->app->forgetInstance(GeminiProvider::class);

        $answer = app(AiGateway::class)->ask($this->ask(AiUseCase::AdminConnectionTest), $this->admin());

        $this->assertSame('OK', $answer->text);
        Http::assertSentCount(1);
    }

    #[Test]
    public function the_real_anthropic_adapter_is_never_reached_with_the_switch_off_and_works_with_it_on(): void
    {
        $network = new MockHandler;
        $network->append(new Psr7Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'id' => 'msg_ficticio',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-5-5',
            'content' => [['type' => 'text', 'text' => 'OK']],
            'stop_reason' => 'end_turn',
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 3, 'output_tokens' => 1],
        ])));
        $this->app->singleton(AnthropicProvider::class, fn (): AnthropicProvider => new AnthropicProvider(
            key: (string) config('lapis.ai.key'),
            model: (string) config('lapis.ai.model'),
            timeout: 5,
            maxOutputTokens: 64,
            handler: Closure::fromCallable($network),
        ));

        $this->armSwitch(false, provider: 'anthropic');

        try {
            app(AiGateway::class)->ask($this->ask(AiUseCase::AdminConnectionTest), $this->admin());
            $this->fail('The adapter was reached.');
        } catch (AiUnavailable) {
            $this->assertSame(1, $network->count(), 'The queued answer must still be unused.');
        }

        $this->armSwitch(true, provider: 'anthropic');
        $this->app->forgetInstance(AnthropicProvider::class);

        $answer = app(AiGateway::class)->ask($this->ask(AiUseCase::AdminConnectionTest), $this->admin());

        $this->assertSame('OK', $answer->text);
        $this->assertSame(0, $network->count());
        Http::assertNothingSent();
    }

    // --------------------------------------------- a driver of its own (the wire)

    #[Test]
    public function a_candidate_trial_with_a_driver_of_its_own_sends_nothing_with_the_switch_off(): void
    {
        $this->armSwitch(false);

        // `askCandidate()` puts its own driver, model and key in force. With the
        // switch off the boot override has nulled the driver, and this override
        // would put one straight back: only the check at the wire stops it.
        try {
            app(AiGateway::class)->askCandidate($this->ask(AiUseCase::AdminCapabilityProbe), [
                'lapis.ai.driver' => 'gemini',
                'lapis.ai.model' => 'gemini-9-flash',
                'lapis.ai.key' => self::KEY,
            ]);
            $this->fail('A candidate trial reached an engine with the switch off.');
        } catch (AiUnavailable) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame([], $this->spy->received);
        Http::assertNothingSent();
        // The operator's own traffic writes no event, refused or not.
        $this->assertSame(0, AiUsageEvent::query()->count());
        // The override was put back: the switch still leaves no engine.
        $this->assertNull(config('lapis.ai.driver'));
    }

    #[Test]
    public function a_customer_use_case_refused_at_the_wire_leaves_a_blocked_event(): void
    {
        // The routes above never get this far with the switch off (no engine is in
        // force); a caller that put one in force for a customer's use case would.
        // The wire refuses it, and the refusal is on the record like any other.
        $user = $this->grantEveryCapability();
        config(['lapis.ai.driver' => 'gemini', 'lapis.ai.key' => self::KEY, 'lapis.ai.model' => 'gemini-2.5-flash']);
        $external = $this->createMock(AiExternalCommunication::class);
        $external->method('suspension')->willReturn('switched_off');
        $this->app->instance(AiExternalCommunication::class, $external);

        try {
            app(AiGateway::class)->ask($this->ask(AiUseCase::ReportSectionRewrite), $user);
            $this->fail('A customer use case reached an engine with the switch off.');
        } catch (AiUnavailable) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame([], $this->spy->received);
        $event = AiUsageEvent::query()->sole();
        $this->assertSame(AiUsageEvent::BLOCKED, $event->status);
        $this->assertSame('switched_off', $event->error_category);
    }

    #[Test]
    public function a_candidate_trial_reaches_the_engine_with_the_switch_on(): void
    {
        $this->armSwitch(true);

        app(AiGateway::class)->askCandidate($this->ask(AiUseCase::AdminCapabilityProbe), [
            'lapis.ai.driver' => 'gemini',
            'lapis.ai.model' => 'gemini-9-flash',
            'lapis.ai.key' => self::KEY,
        ]);

        // `trying()` drops the bound engine, so the real adapter answers, through the fake network.
        Http::assertSentCount(1);
    }

    #[Test]
    public function accepting_a_pending_model_asks_no_vendor_with_the_switch_off(): void
    {
        $this->armSwitch(false, provider: 'anthropic', automatic: true);
        PlatformSetting::current()->forceFill(['ai_model_pending' => 'claude-sonnet-9-9'])->save();
        $catalog = $this->catalogSpy();

        $this->actingAs($this->admin())
            ->post('/admin/ai/model/accept', ['model' => 'claude-sonnet-9-9'])
            ->assertRedirect();

        $this->assertSame(0, $catalog->calls);
        $this->assertSame([], $this->spy->received);
        Http::assertNothingSent();
        $this->assertSame('claude-sonnet-5-5', PlatformSetting::current()->ai_model);
    }

    #[Test]
    public function saving_the_settings_with_the_ai_left_off_asks_no_vendor(): void
    {
        $this->armSwitch(false);
        $catalog = $this->catalogSpy();

        // Changing the model while leaving the engine off: nothing to confirm
        // with the vendor, because nothing will be sent with it.
        $this->actingAs($this->admin())->put('/admin/ai', [
            'ai_enabled' => false,
            'ai_provider' => 'gemini',
            'ai_model' => 'gemini-9-flash',
            'ai_model_mode' => PlatformSetting::MODEL_MANUAL,
        ]);

        $this->assertSame(0, $catalog->calls);
        $this->assertSame([], $this->spy->received);
        Http::assertNothingSent();
        $this->assertFalse((bool) PlatformSetting::current()->ai_enabled);
    }

    // ------------------------------------------------- the conventional product

    #[Test]
    public function the_conventional_pages_do_not_depend_on_the_ai_with_the_switch_off(): void
    {
        $this->armSwitch(false);
        $this->grantModule('accompaniment');
        $class = $this->schoolClass();
        $report = $this->report();

        foreach ([
            '/dashboard',
            "/classes/{$class->ulid}/results",
            "/classes/{$class->ulid}/results/quadro-sintese",
            "/classes/{$class->ulid}/pauta-avaliacao",
            "/reports/{$report->ulid}",
            '/acompanhamento',
        ] as $url) {
            $this->assertSame(200, $this->actingAs($this->teacher)->get($url)->getStatusCode(), "{$url} must load.");
        }

        // The rule-based report exports, with no engine in the way.
        $this->actingAs($this->teacher)->get("/reports/{$report->ulid}/word")->assertOk();

        $this->assertSame([], $this->spy->received);
        Http::assertNothingSent();
    }

    // ---------------------------------------------------------------- helpers

    /**
     * The stored configuration: a vendor, a model and a credential, with the
     * switch as asked — and the environment naming a driver and key as well.
     */
    private function armSwitch(bool $enabled, string $provider = 'gemini', bool $automatic = false): void
    {
        $settings = PlatformSetting::current();
        $settings->forceFill([
            'ai_enabled' => $enabled,
            'ai_provider' => $provider,
            'ai_model' => $provider === 'gemini' ? 'gemini-2.5-flash' : 'claude-sonnet-5-5',
            'ai_model_mode' => $automatic ? PlatformSetting::MODEL_AUTOMATIC : PlatformSetting::MODEL_MANUAL,
        ])->save();
        $settings->storeAiCredential(self::KEY);

        $this->applySettings($provider);
    }

    /** Runs the boot override again, with the environment naming a driver of its own. */
    private function applySettings(string $provider = 'gemini'): void
    {
        config([
            'lapis.ai.driver' => $provider,
            'lapis.ai.key' => self::KEY,
            'lapis.ai.model' => $provider === 'gemini' ? 'gemini-2.5-flash' : 'claude-sonnet-5-5',
        ]);

        $boot = new AppServiceProvider($this->app);
        $method = new ReflectionMethod($boot, 'applyPlatformAiSettings');
        $method->invoke($boot);
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        return $admin;
    }

    private function ask(AiUseCase $useCase): AiAsk
    {
        return new AiAsk(
            useCase: $useCase,
            instruction: 'Responde exclusivamente com a palavra OK.',
            content: app(AiPayloadSanitizer::class)->sanitise('Teste de ligação.'),
            promptVersion: 'teste/1',
            class: new SchoolClass,
        );
    }

    private function grantModule(string $key): void
    {
        OrganizationModuleOverride::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->organization->getKey(), 'module_id' => Module::where('key', $key)->firstOrFail()->getKey()],
            ['enabled' => true],
        );

        app(Entitlements::class)->flush();
    }

    /** A teacher with its organization resolved and every AI capability granted. */
    private function grantEveryCapability(): User
    {
        app(CurrentOrganization::class)->set($this->organization);

        foreach (AiUseCase::cases() as $useCase) {
            $capability = $useCase->capability();

            if ($capability === null) {
                continue;
            }

            OrganizationModuleOverride::withoutGlobalScope('organization')->updateOrCreate(
                ['organization_id' => $this->organization->getKey(), 'module_id' => Module::where('key', $capability->value)->firstOrFail()->getKey()],
                ['enabled' => true],
            );
        }

        app(Entitlements::class)->flush();

        return $this->teacher;
    }

    /**
     * The catalogue, counting how often the updater asked it. The answer is an
     * outage, so nothing is changed when the switch is on.
     */
    private function catalogSpy(): object
    {
        $catalog = new class extends AiModelCatalog
        {
            public int $calls = 0;

            public function for(?string $provider, bool $refresh = false): AiModelList
            {
                $this->calls++;

                return new AiModelList($provider, AiModelList::FAILED, message: 'indisponível');
            }
        };

        $this->app->instance(AiModelCatalog::class, $catalog);

        return $catalog;
    }

    /**
     * The seven routes a teacher can press an AI button on, with a payload each.
     *
     * @return array<string, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function teacherRequests(): array
    {
        $class = $this->schoolClass();
        $enrollment = $this->enrollment();
        $report = $this->report();
        $section = $this->asTenant(fn (): ReportSection => $report->sections()->where('key', SectionKey::OverallAssessment->value)->firstOrFail());
        $this->asTenant(fn () => $section->update(['body' => 'A turma manteve o desempenho ao longo do intervalo analisado.']));
        $domainId = $this->asTenant(fn (): int => (int) app(BuildStudentProgress::class)->for($class, $enrollment)['domains']['rows'][0]['domain_id']);

        return [
            'análise de resultados' => ["/classes/{$class->ulid}/results", "/classes/{$class->ulid}/results/analise-ia", []],
            'análise da estatística' => ["/classes/{$class->ulid}/results/estatistica", "/classes/{$class->ulid}/results/estatistica/analise-ia", []],
            'síntese de acompanhamento' => ["/classes/{$class->ulid}/evolucao/{$enrollment->ulid}", "/classes/{$class->ulid}/evolucao/{$enrollment->ulid}/sintese-ia", []],
            'sugestão de estratégia' => ["/classes/{$class->ulid}/evolucao/{$enrollment->ulid}", "/classes/{$class->ulid}/evolucao/{$enrollment->ulid}/sugestao-estrategia", [
                'domain_id' => $domainId,
                'purpose' => 'improvement',
                'teacher_objective' => 'Aprofundar a leitura expressiva.',
            ]],
            'reescrita de relatório' => ["/reports/{$report->ulid}", "/reports/{$report->ulid}/seccoes/{$section->ulid}/aperfeicoar", ['mode' => 'clearer']],
            'descrição de ocorrência' => ["/classes/{$class->ulid}/records", "/classes/{$class->ulid}/records/aperfeicoar-descricao", [
                'kind' => 'incident',
                'description' => 'Houve um desentendimento durante a aula de leitura.',
            ]],
            'assistente de ajuda' => ['/help', '/help/assistente', ['question' => 'Como crio uma turma?']],
        ];
    }

    private function report(): Report
    {
        return $this->reportCache ??= $this->asTenant(fn (): Report => app(CreateReport::class)->forClass(
            class: $this->schoolClass(),
            author: $this->teacher,
            period: $this->schoolClass()->academicYear->periods()->orderBy('sequence')->firstOrFail(),
        ));
    }

    private ?Report $reportCache = null;

    protected function givePlan(string $key): void
    {
        OrganizationSubscription::withoutGlobalScope('organization')->updateOrCreate(
            ['organization_id' => $this->organization->getKey()],
            [
                'plan_id' => Plan::where('key', $key)->firstOrFail()->getKey(),
                'status' => SubscriptionStatus::Active,
                'starts_at' => Carbon::parse('2026-01-01 00:00:00'),
                'ends_at' => null,
            ],
        );

        app(Entitlements::class)->flush();
    }

    private function asTenant(callable $callback): mixed
    {
        return app(CurrentOrganization::class)->runFor($this->organization, $callback);
    }

    private function schoolClass(): SchoolClass
    {
        return $this->asTenant(fn (): SchoolClass => SchoolClass::where('label', '7.º A')->firstOrFail());
    }

    private function enrollment(): Enrollment
    {
        return $this->asTenant(fn (): Enrollment => $this->schoolClass()->enrollments()->where('class_number', 1)->firstOrFail());
    }
}
