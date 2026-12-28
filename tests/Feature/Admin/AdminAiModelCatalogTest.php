<?php

namespace Tests\Feature\Admin;

use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\Ai\AiModelCatalog;
use App\Services\Ai\Budget\AiBudgetPriceBook;
use App\Services\Ai\Gateway\AiPriceTable;
use Closure;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ApprovesEveryAiVendor;
use Tests\TestCase;

/**
 * The model list on Admin → Inteligência Artificial, and the check of what is
 * typed there. Both vendors are stood in for: nothing here touches a network.
 * The model ids are invented shapes of the real ones, and the key is fictitious.
 */
class AdminAiModelCatalogTest extends TestCase
{
    use ApprovesEveryAiVendor;
    use RefreshDatabase;

    private const KEY = 'FICTITIOUS-KEY-FOR-TESTS-1234ABCD';

    private MockHandler $anthropic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->approveEveryAiVendor();

        // An engine is named, as at boot with the switch on: the model list is only
        // consulted while the global switch lets anything leave (see GlobalAiSwitchContainmentTest).
        config(['lapis.ai.driver' => 'anthropic', 'lapis.ai.key' => null, 'lapis.ai.model' => null]);

        Http::preventStrayRequests();

        $this->anthropic = new MockHandler;
        $this->app->instance(AiModelCatalog::class, new AiModelCatalog(Closure::fromCallable($this->anthropic)));
    }

    private function admin(): User
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();

        return $admin;
    }

    private function storeCredential(): void
    {
        PlatformSetting::current()->storeAiCredential(self::KEY);
        PlatformSetting::current()->forceFill(['ai_enabled' => true])->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function claude(string $id, string $name, string $createdAt, string $lifecycle = 'active'): array
    {
        return ['type' => 'model', 'id' => $id, 'display_name' => $name, 'created_at' => $createdAt, 'lifecycle' => $lifecycle];
    }

    /**
     * @param  list<array<string, mixed>>  $models
     */
    private function claudePage(array $models, bool $hasMore = false): Psr7Response
    {
        return new Psr7Response(200, ['content-type' => 'application/json'], (string) json_encode([
            'data' => $models,
            'has_more' => $hasMore,
            'first_id' => $models[0]['id'] ?? null,
            'last_id' => $models === [] ? null : $models[count($models) - 1]['id'],
        ]));
    }

    private function claudeCatalogue(): Psr7Response
    {
        return $this->claudePage([
            $this->claude('claude-sonnet-9-preview', 'Claude Sonnet 9 Preview', '2026-11-01T00:00:00Z'),
            $this->claude('claude-sonnet-5-5', 'Claude Sonnet 5.5', '2026-09-01T00:00:00Z'),
            $this->claude('claude-opus-5-5', 'Claude Opus 5.5', '2026-08-01T00:00:00Z'),
            $this->claude('claude-sonnet-5', 'Claude Sonnet 5', '2026-05-01T00:00:00Z'),
            $this->claude('claude-haiku-4-5-20251001', 'Claude Haiku 4.5', '2025-10-01T00:00:00Z'),
        ]);
    }

    private function geminiModel(string $id, array $methods = ['generateContent', 'countTokens']): array
    {
        return ['name' => 'models/'.$id, 'displayName' => ucwords(str_replace('-', ' ', $id)), 'supportedGenerationMethods' => $methods];
    }

    private function fakeGemini(): void
    {
        Http::fake(['*/models*' => Http::response(['models' => [
            $this->geminiModel('gemini-2.5-flash'),
            $this->geminiModel('gemini-3.5-flash'),
            $this->geminiModel('gemini-3.5-flash-lite'),
            $this->geminiModel('gemini-3.1-pro'),
            $this->geminiModel('gemini-4-flash-preview'),
            $this->geminiModel('gemini-4-flash-image'),
            $this->geminiModel('gemini-2.0-flash-001'),
            $this->geminiModel('text-embedding-9', ['embedContent']),
        ]])]);
    }

    private function save(array $changes): mixed
    {
        return $this->actingAs($this->admin())->put('/admin/ai', [
            'ai_enabled' => true,
            'ai_provider' => 'anthropic',
            ...$changes,
        ]);
    }

    // ------------------------------------------------------------------- list

    #[Test]
    public function it_lists_the_claude_models_by_family_and_marks_the_newest_of_each(): void
    {
        $this->storeCredential();
        $this->anthropic->append($this->claudeCatalogue());

        $response = $this->actingAs($this->admin())->getJson('/admin/ai/models?provider=anthropic')
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $models = collect($response->json('models'))->keyBy('id');

        // The recommended family first, newest first inside it.
        $this->assertSame('claude-sonnet-9-preview', $response->json('models.0.id'));
        $this->assertSame('sonnet', $response->json('models.0.family'));
        $this->assertTrue($models['claude-sonnet-5-5']['latest']);
        $this->assertTrue($models['claude-sonnet-5-5']['recommended']);
        $this->assertTrue($models['claude-opus-5-5']['latest']);
        $this->assertFalse($models['claude-opus-5-5']['recommended']);
        // Preview and dated ids are listed but never «the newest».
        $this->assertFalse($models['claude-sonnet-9-preview']['latest']);
        $this->assertFalse($models['claude-haiku-4-5-20251001']['latest']);
        $this->assertFalse($models['claude-sonnet-5']['latest']);

        $request = $this->anthropic->getLastRequest();
        $this->assertSame('/v1/models', $request->getUri()->getPath());
        $this->assertSame('Bearer '.self::KEY, $request->getHeaderLine('authorization'));
        $this->assertStringNotContainsString(self::KEY, (string) $request->getUri());
        $this->assertStringNotContainsString(self::KEY, (string) $response->getContent());
    }

    #[Test]
    public function it_follows_the_claude_pages(): void
    {
        $this->storeCredential();
        $this->anthropic->append(
            $this->claudePage([$this->claude('claude-sonnet-5-5', 'Claude Sonnet 5.5', '2026-09-01T00:00:00Z')], hasMore: true),
            $this->claudePage([$this->claude('claude-opus-5-5', 'Claude Opus 5.5', '2026-08-01T00:00:00Z')]),
        );

        $this->actingAs($this->admin())->getJson('/admin/ai/models?provider=anthropic')
            ->assertJsonCount(2, 'models');
    }

    #[Test]
    public function it_lists_only_the_gemini_models_that_generate_content_and_orders_them_by_version(): void
    {
        $this->storeCredential();
        $this->fakeGemini();

        $response = $this->actingAs($this->admin())->getJson('/admin/ai/models?provider=gemini')->assertOk();
        $models = collect($response->json('models'))->keyBy('id');

        $this->assertFalse($models->has('text-embedding-9'));
        $this->assertSame(['gemini-3.5-flash'], $models->where('recommended', true)->keys()->all());
        $this->assertSame(
            ['gemini-3.1-pro', 'gemini-3.5-flash', 'gemini-3.5-flash-lite'],
            $models->where('latest', true)->keys()->sort()->values()->all(),
        );
        $this->assertSame('flash-lite', $models['gemini-3.5-flash-lite']['family']);

        Http::assertSent(fn ($request) => $request->hasHeader('x-goog-api-key', self::KEY)
            && ! str_contains($request->url(), self::KEY));
        $this->assertStringNotContainsString(self::KEY, (string) $response->getContent());
    }

    #[Test]
    public function the_environment_key_is_used_when_none_is_stored(): void
    {
        config(['lapis.ai.key' => self::KEY]);
        $this->anthropic->append($this->claudeCatalogue());

        $this->actingAs($this->admin())->getJson('/admin/ai/models?provider=anthropic')->assertJsonPath('status', 'ok');
    }

    #[Test]
    public function without_a_credential_nothing_is_asked_of_the_vendor(): void
    {
        $this->actingAs($this->admin())->getJson('/admin/ai/models?provider=gemini')
            ->assertOk()
            ->assertJsonPath('status', 'no_credential');

        $this->actingAs($this->admin())->getJson('/admin/ai/models?provider=anthropic')
            ->assertJsonPath('status', 'no_credential');

        Http::assertNothingSent();
        $this->assertNull($this->anthropic->getLastRequest());
    }

    #[Test]
    public function a_driver_without_a_list_says_so(): void
    {
        $this->storeCredential();

        $this->actingAs($this->admin())->getJson('/admin/ai/models?provider=chat-completions')
            ->assertOk()
            ->assertJsonPath('status', 'unsupported');

        Http::assertNothingSent();
    }

    #[Test]
    public function with_the_switch_off_the_vendor_is_not_asked_and_the_cached_list_stays(): void
    {
        $this->storeCredential();
        $this->anthropic->append($this->claudeCatalogue());
        $admin = $this->admin();

        $this->actingAs($admin)->getJson('/admin/ai/models?provider=anthropic')->assertJsonCount(5, 'models');

        PlatformSetting::current()->forceFill(['ai_enabled' => false])->save();
        $this->anthropic->append($this->claudePage([$this->claude('claude-sonnet-6', 'Claude Sonnet 6', '2026-12-01T00:00:00Z')]));

        $this->actingAs($admin)->getJson('/admin/ai/models?provider=anthropic&refresh=1')
            ->assertOk()
            ->assertJsonPath('suspended', true)
            ->assertJsonCount(5, 'models');

        $this->assertSame(1, $this->anthropic->count(), 'The queued answer must not have been used.');

        // Nothing cached and nothing to ask: an explained, empty answer.
        $this->actingAs($admin)->getJson('/admin/ai/models?provider=gemini&refresh=1')
            ->assertJsonPath('status', 'suspended')
            ->assertJsonPath('models', []);
        Http::assertNothingSent();
    }

    #[Test]
    public function the_list_is_cached_until_it_is_refreshed(): void
    {
        $this->storeCredential();
        $this->anthropic->append($this->claudeCatalogue(), $this->claudePage([
            $this->claude('claude-sonnet-6', 'Claude Sonnet 6', '2026-12-01T00:00:00Z'),
        ]));
        $admin = $this->admin();

        $this->actingAs($admin)->getJson('/admin/ai/models?provider=anthropic')->assertJsonCount(5, 'models');
        $this->actingAs($admin)->getJson('/admin/ai/models?provider=anthropic')->assertJsonCount(5, 'models');
        $this->actingAs($admin)->getJson('/admin/ai/models?provider=anthropic&refresh=1')->assertJsonCount(1, 'models');
    }

    // ---------------------------------------------------------------- failure

    #[Test]
    public function a_rejected_key_is_reported_without_quoting_the_vendor_or_the_key(): void
    {
        $this->storeCredential();
        $this->anthropic->append(new Psr7Response(401, ['content-type' => 'application/json'], '{"error":{"message":"invalid '.self::KEY.'"}}'));
        Http::fake(['*' => Http::response(['error' => ['message' => 'API key '.self::KEY.' not valid']], 400)]);

        foreach (['anthropic', 'gemini'] as $provider) {
            $response = $this->actingAs($this->admin())->getJson('/admin/ai/models?provider='.$provider)
                ->assertOk()
                ->assertJsonPath('status', 'failed');

            $this->assertStringContainsString('rejeitou a credencial', (string) $response->json('message'));
            $this->assertStringNotContainsString(self::KEY, (string) $response->getContent());
        }
    }

    #[Test]
    public function an_unreachable_vendor_is_an_answer_and_not_an_error_page(): void
    {
        $this->storeCredential();
        Http::fake(fn () => throw new ConnectionException('down'));

        $response = $this->actingAs($this->admin())->getJson('/admin/ai/models?provider=gemini')
            ->assertOk()
            ->assertJsonPath('status', 'failed');

        $this->assertStringContainsString('não será substituído sem confirmação', (string) $response->json('message'));
    }

    #[Test]
    public function rendering_the_page_never_calls_a_vendor(): void
    {
        $this->storeCredential();
        PlatformSetting::current()->update(['ai_provider' => 'anthropic', 'ai_model' => 'claude-sonnet-5-5']);

        $this->actingAs($this->admin())->get('/admin/ai')->assertOk();

        $this->assertNull($this->anthropic->getLastRequest());
        Http::assertNothingSent();
    }

    #[Test]
    public function only_a_platform_admin_may_read_the_list(): void
    {
        $this->getJson('/admin/ai/models?provider=anthropic')->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson('/admin/ai/models?provider=anthropic')->assertForbidden();

        $this->assertNull($this->anthropic->getLastRequest());
    }

    // ------------------------------------------------------------- validation

    #[Test]
    public function an_enabling_request_with_another_validation_error_does_not_consult_the_vendor(): void
    {
        $this->storeCredential();
        PlatformSetting::current()->forceFill(['ai_enabled' => false])->save();
        $this->anthropic->append($this->claudeCatalogue());

        $this->save(['ai_model' => 'claude-sonnet-5-5', 'ai_timeout_seconds' => 0])
            ->assertSessionHasErrors('ai_timeout_seconds')
            ->assertSessionDoesntHaveErrors('ai_model');

        $this->assertNull($this->anthropic->getLastRequest(), 'nada é perguntado ao fornecedor num pedido que vai ser recusado');
        $this->assertSame(1, $this->anthropic->count(), 'a resposta preparada ficou por consumir');
        $this->assertFalse((bool) PlatformSetting::current()->ai_enabled);
    }

    #[Test]
    public function a_name_that_is_not_listed_is_refused_with_the_likely_one(): void
    {
        $this->storeCredential();
        // Stored off, as a real first activation: the request itself turns it on,
        // and confirming the model is the one consultation the stored switch allows.
        PlatformSetting::current()->forceFill(['ai_enabled' => false])->save();
        $this->anthropic->append($this->claudeCatalogue());

        $this->save(['ai_model' => 'Sonnet'])->assertSessionHasErrors([
            'ai_model' => 'O modelo «Sonnet» não existe neste fornecedor. Quis dizer «claude-sonnet-5-5»?',
        ]);

        $this->assertNull(PlatformSetting::current()->ai_model);
        $this->assertFalse((bool) PlatformSetting::current()->ai_enabled);
    }

    #[Test]
    public function the_suggestion_follows_the_family_that_was_typed(): void
    {
        $this->storeCredential();
        $this->fakeGemini();

        $this->save(['ai_provider' => 'gemini', 'ai_model' => 'Gemini Flash Lite'])->assertSessionHasErrors([
            'ai_model' => 'O modelo «Gemini Flash Lite» não existe neste fornecedor. Quis dizer «gemini-3.5-flash-lite»?',
        ]);
    }

    #[Test]
    public function a_listed_id_and_the_alias_of_a_dated_one_are_saved(): void
    {
        $this->storeCredential();
        $this->anthropic->append($this->claudeCatalogue(), $this->claudeCatalogue());

        foreach (['claude-opus-5-5', 'claude-haiku-4-5'] as $model) {
            $this->save(['ai_model' => $model])->assertSessionHasNoErrors();
            $this->assertSame($model, PlatformSetting::current()->ai_model);
        }
    }

    #[Test]
    public function a_model_newer_than_the_cached_list_is_not_refused(): void
    {
        $this->storeCredential();
        $this->anthropic->append($this->claudeCatalogue(), $this->claudePage([
            $this->claude('claude-sonnet-6', 'Claude Sonnet 6', '2026-12-01T00:00:00Z'),
        ]));

        $this->actingAs($this->admin())->getJson('/admin/ai/models?provider=anthropic')->assertOk();

        $this->save(['ai_model' => 'claude-sonnet-6'])->assertSessionHasNoErrors();
    }

    #[Test]
    public function an_outage_preserves_the_saved_model_and_allows_only_unrelated_edits(): void
    {
        $this->storeCredential();
        PlatformSetting::current()->update(['ai_enabled' => true, 'ai_provider' => 'anthropic', 'ai_model' => 'claude-sonnet-5-5']);
        $this->anthropic->append(new Psr7Response(500, [], 'boom'), new Psr7Response(500, [], 'boom'));

        $this->save(['ai_model' => 'Sonnet'])->assertSessionHasErrors('ai_model');
        $this->save(['ai_model' => 'claude-sonnet-6'])->assertSessionHasErrors('ai_model');
        $this->save(['ai_model' => 'claude-sonnet-5-5', 'ai_timeout_seconds' => 42])->assertSessionHasNoErrors();

        $settings = PlatformSetting::current();
        $this->assertSame('claude-sonnet-5-5', $settings->ai_model);
        $this->assertSame(42, $settings->ai_timeout_seconds);
    }

    #[Test]
    public function a_legacy_label_cannot_be_activated_during_a_catalogue_outage(): void
    {
        $this->storeCredential();
        PlatformSetting::current()->update(['ai_enabled' => false, 'ai_provider' => 'anthropic', 'ai_model' => 'Sonnet']);
        $this->anthropic->append(new Psr7Response(503, [], 'busy'));

        $this->save(['ai_enabled' => true, 'ai_model' => 'Sonnet'])->assertSessionHasErrors('ai_model');

        $this->assertFalse(PlatformSetting::current()->ai_enabled);
        $this->assertSame('Sonnet', PlatformSetting::current()->ai_model);
    }

    #[Test]
    public function a_well_formed_but_unlisted_identifier_is_refused(): void
    {
        $this->storeCredential();
        $this->anthropic->append($this->claudeCatalogue());

        $this->save(['ai_model' => 'claude-sonnet-88'])->assertSessionHasErrors('ai_model');

        $this->assertNull(PlatformSetting::current()->ai_model);
    }

    #[Test]
    public function a_key_of_another_vendor_does_not_confirm_a_new_model(): void
    {
        $this->storeCredential();
        $this->anthropic->append(new Psr7Response(401, ['content-type' => 'application/json'], '{}'));

        $this->save(['ai_model' => 'claude-sonnet-5-5'])->assertSessionHasErrors('ai_model');

        $this->assertNull(PlatformSetting::current()->ai_model);
    }

    #[Test]
    public function an_invalid_stored_model_never_stands_in_the_way_of_switching_off(): void
    {
        $this->storeCredential();
        PlatformSetting::current()->update(['ai_enabled' => true, 'ai_provider' => 'anthropic', 'ai_model' => 'Sonnet']);

        $this->save(['ai_enabled' => false, 'ai_model' => 'Sonnet'])->assertSessionHasNoErrors();

        $this->assertFalse((bool) PlatformSetting::current()->ai_enabled);
        $this->assertSame('Sonnet', PlatformSetting::current()->ai_model);
    }

    #[Test]
    public function switching_off_while_changing_the_model_is_allowed_during_an_outage_and_switching_on_confirms_it(): void
    {
        $this->storeCredential();
        PlatformSetting::current()->update(['ai_enabled' => true, 'ai_provider' => 'anthropic', 'ai_model' => 'claude-sonnet-5-5']);
        $this->anthropic->append(new Psr7Response(503, [], 'busy'), new Psr7Response(503, [], 'busy'));

        $this->save(['ai_enabled' => false, 'ai_model' => 'claude-sonnet-6'])->assertSessionHasNoErrors();
        $this->assertFalse((bool) PlatformSetting::current()->ai_enabled);

        // Voltar a ligar com o catálogo em baixo exige a confirmação que falta.
        $this->save(['ai_enabled' => true, 'ai_model' => 'claude-sonnet-6'])->assertSessionHasErrors('ai_model');
        $this->assertFalse((bool) PlatformSetting::current()->ai_enabled);
    }

    // ------------------------------------------------------------------ price

    /** The suite prices any made-up model (`TestCase`); these tests want the real table. */
    private function useTheRealPriceBook(): void
    {
        $this->app->bind(AiBudgetPriceBook::class, AiBudgetPriceBook::class);
    }

    #[Test]
    public function the_price_is_required_of_any_vendor(): void
    {
        $this->useTheRealPriceBook();

        $this->save(['ai_enabled' => false, 'ai_provider' => 'chat-completions', 'ai_model' => 'modelo-sem-preco'])
            ->assertSessionHasErrors('ai_model');

        $this->assertNull(PlatformSetting::current()->ai_model);
    }

    #[Test]
    public function a_family_name_is_refused_on_save_even_with_the_engine_off(): void
    {
        $this->useTheRealPriceBook();
        PlatformSetting::current()->update(['ai_provider' => 'anthropic']);

        $this->save(['ai_enabled' => false, 'ai_model' => 'Sonnet'])->assertSessionHasErrors('ai_model');
        $this->assertNull(PlatformSetting::current()->ai_model);

        $this->save(['ai_enabled' => false, 'ai_model' => 'claude-sonnet-5-5'])->assertSessionHasNoErrors();
        $this->assertSame('claude-sonnet-5-5', PlatformSetting::current()->ai_model);
    }

    #[Test]
    public function a_listed_model_without_a_known_price_is_not_saved(): void
    {
        $this->useTheRealPriceBook();
        $this->storeCredential();
        $this->anthropic->append($this->claudeCatalogue());

        $this->save(['ai_model' => 'claude-haiku-4-5'])->assertSessionHasErrors('ai_model');

        $this->assertNull(PlatformSetting::current()->ai_model);
    }

    #[Test]
    public function a_listed_model_without_a_price_has_an_unknown_cost_and_not_a_free_one(): void
    {
        config(['lapis.ai.prices' => []]);

        $this->assertNull((new AiPriceTable)->estimate('claude-sonnet-6', 1000, 1000));
    }
}
