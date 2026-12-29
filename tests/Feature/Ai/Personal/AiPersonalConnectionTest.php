<?php

namespace Tests\Feature\Ai\Personal;

use App\Actions\Accounts\AnonymiseClosedAccount;
use App\Models\AiPersonalConnection;
use App\Models\AuditEvent;
use App\Models\DataExport;
use App\Models\Module;
use App\Models\Plan;
use App\Models\User;
use App\Services\Ai\Personal\PersonalAi;
use App\Services\Ai\Personal\PersonalConnections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\UsesPersonalAi;
use Tests\TestCase;
use Throwable;
use ZipArchive;

/** O fluxo PKCE, o segredo e o ciclo de vida da ligação (ADR-0024). */
class AiPersonalConnectionTest extends TestCase
{
    use RefreshDatabase;
    use UsesPersonalAi;

    /** @var list<string> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->enablePersonalAi();
        $this->withoutVite();
        Event::listen(MessageLogged::class, function (MessageLogged $message): void {
            $context = array_map(
                fn (mixed $value): string => $value instanceof Throwable ? (string) $value : (string) json_encode($value),
                $message->context,
            );
            $this->logged[] = $message->message.' '.implode(' ', $context);
        });
    }

    private function teacher(): User
    {
        $user = $this->entitledTeacher();
        $this->actingAs($user);

        return $user;
    }

    /** @return array<string, string> os parâmetros do endereço de autorização */
    private function startConnection(): array
    {
        $location = (string) $this->post('/settings/ai/openrouter/connect')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://openrouter.ai/auth?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }

    private function fakeExchange(string $key = self::FAKE_KEY): void
    {
        Http::fake([
            'openrouter.ai/api/v1/auth/keys' => Http::response(['key' => $key, 'user_id' => 'or-user-1']),
            'openrouter.ai/api/v1/key' => Http::response(['data' => ['limit' => 5, 'limit_remaining' => 4.5, 'usage' => 0.5]]),
            'openrouter.ai/api/v1/models' => Http::response(['data' => [['id' => 'anthropic/claude-haiku-5.5']]]),
        ]);
    }

    private function connect(): void
    {
        $this->fakeExchange();
        $query = $this->startConnection();
        $this->get('/settings/ai/openrouter/callback?code=abc&state='.$query['state'])->assertRedirect('/settings/ai');
    }

    #[Test]
    public function every_route_is_404_while_switched_off_for_who_has_no_connection(): void
    {
        $this->enablePersonalAi(false);
        $this->teacher();

        $this->get('/settings/ai')->assertNotFound();
        $this->post('/settings/ai/openrouter/connect')->assertNotFound();
        $this->get('/settings/ai/openrouter/callback?code=a&state=b')->assertNotFound();
        $this->post('/settings/ai/openrouter/verify')->assertNotFound();
        $this->put('/settings/ai/openrouter/preferences')->assertNotFound();
        $this->delete('/settings/ai/openrouter')->assertNotFound();
    }

    #[Test]
    public function the_settings_menu_entry_shows_only_where_and_to_whom_it_belongs(): void
    {
        $menu = fn (string $uri): mixed => $this->get($uri)->assertOk()->viewData('page')['props']['personalAiSettings'] ?? null;

        // Quem a pode iniciar, nas Configurações: sim.
        $this->teacher();
        $this->assertTrue($menu('/settings/profile'));

        // Fora das Configurações a chave nem existe: as props partilhadas das outras páginas não mudam.
        $this->assertArrayNotHasKey('personalAiSettings', $this->get('/dashboard')->assertOk()->viewData('page')['props']);

        // Numa sessão de suporte técnico: nunca.
        $this->withSession(['impersonator_id' => 999]);
        $this->assertFalse($menu('/settings/profile'));
    }

    #[Test]
    public function the_settings_menu_entry_is_hidden_without_the_entitlement_or_the_switch_and_with_nothing_to_manage(): void
    {
        $menu = fn (): mixed => $this->get('/settings/profile')->assertOk()->viewData('page')['props']['personalAiSettings'] ?? null;

        // Sem o direito e sem ligação.
        $this->actingAs(User::factory()->create());
        $this->assertFalse($menu());

        // Com o direito, mas desligada, sem nada para gerir.
        $this->enablePersonalAi(false);
        $this->teacher();
        $this->assertFalse($menu());
    }

    #[Test]
    public function the_provider_switch_alone_also_closes_the_routes(): void
    {
        config(['lapis.ai.personal.providers.openrouter.enabled' => false]);
        $this->teacher();

        $this->post('/settings/ai/openrouter/connect')->assertNotFound();
    }

    #[Test]
    public function a_base_plan_cannot_connect(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/settings/ai/openrouter/connect')->assertForbidden();
        $this->get('/settings/ai')->assertForbidden();
    }

    #[Test]
    public function the_authorization_address_uses_s256_and_never_carries_the_verifier(): void
    {
        $this->teacher();

        $query = $this->startConnection();
        $pending = session('ai.personal.openrouter.pkce');

        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $pending['verifier'], true)), '+/', '-_'), '='), $query['code_challenge']);
        $this->assertSame($pending['state'], $query['state']);
        $this->assertStringEndsWith('/settings/ai/openrouter/callback', $query['callback_url']);
        $this->assertStringNotContainsString($pending['verifier'], http_build_query($query));
    }

    #[Test]
    public function a_wrong_expired_reused_or_foreign_state_stores_nothing(): void
    {
        $this->fakeExchange();
        $this->teacher();

        $this->startConnection();
        $this->get('/settings/ai/openrouter/callback?code=abc&state=errado')->assertRedirect('/settings/ai');

        $query = $this->startConnection();
        $this->travel(11)->minutes();
        $this->get('/settings/ai/openrouter/callback?code=abc&state='.$query['state']);
        $this->travelBack();

        $query = $this->startConnection();
        $other = $this->entitledTeacher();
        $this->actingAs($other)->get('/settings/ai/openrouter/callback?code=abc&state='.$query['state']);

        // Consumido à primeira: a repetição já não vale.
        $this->get('/settings/ai/openrouter/callback?code=abc&state='.$query['state']);

        $this->assertSame(0, AiPersonalConnection::query()->count());
        Http::assertNothingSent();
    }

    #[Test]
    public function a_cancelled_return_stores_nothing(): void
    {
        $this->teacher();
        $query = $this->startConnection();

        $this->get('/settings/ai/openrouter/callback?state='.$query['state'])->assertRedirect('/settings/ai');

        $this->assertSame(0, AiPersonalConnection::query()->count());
    }

    #[Test]
    public function a_failed_exchange_stores_nothing(): void
    {
        $this->teacher();
        Http::fake(['openrouter.ai/api/v1/auth/keys' => Http::response(['error' => 'invalid'], 403)]);
        $query = $this->startConnection();

        $this->get('/settings/ai/openrouter/callback?code=abc&state='.$query['state'])->assertRedirect('/settings/ai');

        $this->assertSame(0, AiPersonalConnection::query()->count());
    }

    #[Test]
    public function the_key_is_stored_encrypted_and_appears_nowhere(): void
    {
        Storage::fake('local');
        $user = $this->teacher();
        $this->connect();

        $connection = AiPersonalConnection::query()->sole();
        $raw = DB::table('ai_personal_connections')->value('credential');
        $this->assertNotSame(self::FAKE_KEY, $raw);
        $this->assertStringNotContainsString(self::FAKE_KEY, (string) $raw);
        $this->assertSame(self::FAKE_KEY, $connection->credential);
        $this->assertSame(hash('sha256', self::FAKE_KEY), $connection->credential_fingerprint);
        $this->assertSame('9f3a', $connection->credential_hint);
        $this->assertFalse($connection->is_default_funding, 'Pagar com a conta própria é uma escolha explícita.');
        $this->assertArrayNotHasKey('credential', $connection->toArray());

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://openrouter.ai/api/v1/auth/keys'
            && $request['code'] === 'abc' && $request['code_challenge_method'] === 'S256' && $request['code_verifier'] !== '');

        $page = $this->get('/settings/ai')->assertOk();
        $page->assertInertia(fn ($inertia) => $inertia->component('settings/Ai')->where('personalAiSettings', true)->where('connection.hint', '9f3a'));
        $this->assertStringNotContainsString(self::FAKE_KEY, (string) $page->getContent());
        $this->assertStringNotContainsString(self::FAKE_KEY, print_r(session()->all(), true));
        $this->assertStringNotContainsString(self::FAKE_KEY, implode("\n", $this->logged));
        $this->assertStringNotContainsString(self::FAKE_KEY, AuditEvent::withoutGlobalScope('organization')->get()->toJson());
        $this->assertSame(1, AuditEvent::withoutGlobalScope('organization')->where('event', 'ai_connection.connected')->count());

        $this->withSession(['organization_id' => $user->personalOrganization()->id])->post('/data-exports')->assertRedirect();
        $export = DataExport::withoutGlobalScope('organization')->firstOrFail();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($export->disk_path)) === true);

        // A cópia de segurança vai dentro do mesmo ficheiro: também não a leva.
        $backup = (string) $zip->getFromName('backup-lapis.json');
        $this->assertNotSame('', $backup);
        $this->assertStringNotContainsString('ai_personal', $backup);
        $this->assertStringNotContainsString('openrouter', $backup);

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $content = (string) $zip->getFromIndex($index);
            $this->assertStringNotContainsString(self::FAKE_KEY, $content);
            $this->assertStringNotContainsString((string) $raw, $content);
            $this->assertStringNotContainsString($connection->credential_fingerprint, $content);
        }
    }

    #[Test]
    public function replacing_revokes_the_previous_connection_and_erases_its_secret(): void
    {
        $user = $this->teacher();
        $old = $this->connectionFor($user);
        $this->connect();

        $old->refresh();
        $this->assertSame(AiPersonalConnection::REVOKED, $old->status);
        $this->assertNull($old->credential);
        $this->assertTrue(AiPersonalConnection::currentFor($user)->is_default_funding);
    }

    #[Test]
    public function verifying_costs_nothing_and_a_401_invalidates(): void
    {
        $user = $this->teacher();
        $connection = $this->connectionFor($user);
        $this->fakeExchange();

        $this->post('/settings/ai/openrouter/verify')->assertRedirect('/settings/ai');
        $this->assertSame(4.5, session('ai.personal.verification')['limitRemaining']);
        $this->assertContains('openai/gpt-5-mini', session('ai.personal.verification')['missingModels']);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'chat/completions'));

        $this->app->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
        Http::preventStrayRequests();
        Http::fake(['openrouter.ai/api/v1/key' => Http::response([], 401)]);

        $this->post('/settings/ai/openrouter/verify')->assertRedirect('/settings/ai');
        $this->assertSame(AiPersonalConnection::INVALID, $connection->refresh()->status);
    }

    #[Test]
    public function disconnecting_is_definitive_and_still_possible_without_the_plan(): void
    {
        $user = $this->teacher();
        $connection = $this->connectionFor($user);
        $this->override($user->personalOrganization(), PersonalAi::MODULE, false);

        $this->get('/settings/ai')->assertOk();
        $this->delete('/settings/ai/openrouter')->assertRedirect('/settings/ai');

        $connection->refresh();
        $this->assertSame(AiPersonalConnection::REVOKED, $connection->status);
        $this->assertNull(DB::table('ai_personal_connections')->value('credential'));
        $this->assertFalse($connection->is_default_funding);
        $this->assertNotNull($connection->credential_fingerprint);
        $this->assertDatabaseHas('audit_events', ['event' => 'ai_connection.revoked']);
    }

    #[Test]
    public function preferences_accept_only_approved_models(): void
    {
        $user = $this->teacher();
        $connection = $this->connectionFor($user, ['is_default_funding' => false]);

        $this->put('/settings/ai/openrouter/preferences', ['is_default_funding' => true, 'default_model' => 'outro/modelo'])
            ->assertSessionHasErrors('default_model');
        $this->put('/settings/ai/openrouter/preferences', ['is_default_funding' => true, 'default_model' => 'openai/gpt-5-mini', 'monthly_cap_usd' => 2])
            ->assertRedirect('/settings/ai');

        $connection->refresh();
        $this->assertTrue($connection->is_default_funding);
        $this->assertSame('openai/gpt-5-mini', $connection->default_model);
        $this->assertSame(2_000_000, $connection->personal_monthly_cap_micros);
    }

    #[Test]
    public function a_support_session_cannot_connect_or_disconnect(): void
    {
        $user = $this->teacher();
        $connection = $this->connectionFor($user);

        $this->withSession(['impersonator_id' => 999])->post('/settings/ai/openrouter/connect')->assertForbidden();
        $this->withSession(['impersonator_id' => 999])->delete('/settings/ai/openrouter')->assertForbidden();

        $this->assertSame(AiPersonalConnection::ACTIVE, $connection->refresh()->status);
    }

    #[Test]
    public function only_the_owner_is_authorized(): void
    {
        $owner = $this->entitledTeacher();
        $connection = $this->connectionFor($owner);

        $this->assertTrue(Gate::forUser($owner)->allows('view', $connection));
        $this->assertFalse(Gate::forUser(User::factory()->create())->allows('view', $connection));
        $this->assertFalse(Gate::forUser(User::factory()->create())->allows('delete', $connection));
    }

    #[Test]
    public function closing_the_account_deletes_the_connections(): void
    {
        $user = $this->entitledTeacher();
        $this->connectionFor($user);
        $keeper = $this->connectionFor(User::factory()->create());

        $removed = app(AnonymiseClosedAccount::class)->execute($user);

        $this->assertSame(1, $removed['ai_personal_connections']);
        $this->assertSame([$keeper->id], AiPersonalConnection::query()->pluck('id')->all());
    }

    #[Test]
    public function after_disconnecting_the_way_to_delete_the_key_is_still_shown_even_without_the_plan(): void
    {
        $user = $this->teacher();
        $connection = $this->connectionFor($user);
        $this->override($user->personalOrganization(), PersonalAi::MODULE, false);

        $this->followingRedirects()->delete('/settings/ai/openrouter')->assertOk()
            ->assertInertia(fn ($inertia) => $inertia->component('settings/Ai')
                ->where('connection', null)
                ->where('previousKeys.0.keyPageUrl', 'https://openrouter.ai/keys/'.$connection->credential_fingerprint));
    }

    #[Test]
    public function replacing_shows_the_old_key_to_delete(): void
    {
        $user = $this->teacher();
        $old = $this->connectionFor($user, ['credential' => 'sk-or-v1-antiga-falsa', 'credential_fingerprint' => hash('sha256', 'sk-or-v1-antiga-falsa')]);
        $this->connect();

        $this->get('/settings/ai')->assertInertia(fn ($inertia) => $inertia
            ->where('previousKeys.0.keyPageUrl', 'https://openrouter.ai/keys/'.$old->credential_fingerprint));
    }

    #[Test]
    public function a_key_created_but_not_confirmed_is_reported_with_its_page(): void
    {
        $this->teacher();
        Http::fake([
            'openrouter.ai/api/v1/auth/keys' => Http::response(['key' => self::FAKE_KEY]),
            'openrouter.ai/api/v1/key' => Http::response([], 500),
        ]);
        $query = $this->startConnection();

        $this->followingRedirects()->get('/settings/ai/openrouter/callback?code=abc&state='.$query['state'])->assertOk()
            ->assertInertia(fn ($inertia) => $inertia->where('orphanKeyUrl', 'https://openrouter.ai/keys/'.hash('sha256', self::FAKE_KEY)));

        $this->assertSame(0, AiPersonalConnection::query()->count());
    }

    #[Test]
    public function an_account_in_closure_can_still_delete_its_key(): void
    {
        $user = $this->teacher();
        $connection = $this->connectionFor($user);
        $user->forceFill(['closure_requested_at' => now(), 'scheduled_deletion_at' => now()->addDays(60)])->save();

        $this->delete('/settings/ai/openrouter')->assertRedirect('/settings/ai');

        $this->assertSame(AiPersonalConnection::REVOKED, $connection->refresh()->status);
    }

    #[Test]
    public function without_the_right_the_default_can_only_be_unticked(): void
    {
        $user = $this->teacher();
        $connection = $this->connectionFor($user);
        $this->override($user->personalOrganization(), PersonalAi::MODULE, false);

        $this->put('/settings/ai/openrouter/preferences', ['is_default_funding' => true])->assertForbidden();
        $this->put('/settings/ai/openrouter/preferences', ['is_default_funding' => false])->assertRedirect('/settings/ai');

        $this->assertFalse($connection->refresh()->is_default_funding);
    }

    #[Test]
    public function a_verification_racing_a_disconnect_revives_nothing(): void
    {
        $user = $this->teacher();
        $connection = $this->connectionFor($user, ['status' => AiPersonalConnection::INVALID]);
        Http::fake([
            'openrouter.ai/api/v1/key' => function () use ($user) {
                app(PersonalConnections::class)->disconnect($user);

                return Http::response(['data' => ['limit' => null]]);
            },
            'openrouter.ai/api/v1/models' => Http::response(['data' => []]),
        ]);

        app(PersonalConnections::class)->verify($user, $connection);

        $connection->refresh();
        $this->assertSame(AiPersonalConnection::REVOKED, $connection->status);
        $this->assertNull($connection->credential);
        $this->assertFalse($connection->isUsable());

        app(PersonalConnections::class)->markInvalid($connection, $user);
        $this->assertSame(AiPersonalConnection::REVOKED, $connection->refresh()->status);
    }

    #[Test]
    public function a_support_session_sees_neither_the_history_nor_the_key_fingerprint(): void
    {
        $user = $this->teacher();
        $connection = $this->connectionFor($user);

        $page = $this->withSession(['impersonator_id' => 999])->get('/settings/ai')->assertOk();

        $page->assertInertia(fn ($inertia) => $inertia->where('connection.keyPageUrl', null)->where('history', []));
        $this->assertStringNotContainsString($connection->credential_fingerprint, (string) $page->getContent());
    }

    #[Test]
    public function while_switched_off_nothing_about_it_is_published(): void
    {
        $this->enablePersonalAi(false);
        $user = User::factory()->create();

        $this->assertNull(Module::where('key', PersonalAi::MODULE)->first());

        foreach (Plan::all() as $plan) {
            $this->assertNotContains(PersonalAi::MODULE, $plan->versions()->orderByDesc('version')->firstOrFail()->modules->pluck('key')->all());
        }

        foreach (['/planos', '/dashboard'] as $url) {
            $content = (string) $this->actingAs($user)->get($url)->getContent();
            $this->assertStringNotContainsString(PersonalAi::MODULE, $content, $url);
            $this->assertStringNotContainsString('OpenRouter', $content, $url);
        }
    }

    #[Test]
    public function while_switched_off_who_has_a_connection_can_untick_and_delete_it_but_not_connect(): void
    {
        $user = $this->teacher();
        $connection = $this->connectionFor($user);
        $this->enablePersonalAi(false);

        $this->get('/settings/ai')->assertOk()->assertInertia(fn ($inertia) => $inertia->where('entitled', false));
        $this->post('/settings/ai/openrouter/connect')->assertNotFound();
        $this->post('/settings/ai/openrouter/verify')->assertNotFound();
        $this->get('/settings/ai/openrouter/callback?code=a&state=b')->assertNotFound();
        $this->put('/settings/ai/openrouter/preferences', ['is_default_funding' => true])->assertForbidden();
        $this->put('/settings/ai/openrouter/preferences', ['is_default_funding' => false])->assertRedirect('/settings/ai');
        $this->assertFalse($connection->refresh()->is_default_funding);

        $this->followingRedirects()->delete('/settings/ai/openrouter')->assertOk()
            ->assertInertia(fn ($inertia) => $inertia->where('previousKeys.0.keyPageUrl', 'https://openrouter.ai/keys/'.$connection->credential_fingerprint));
        $this->assertNull($connection->refresh()->credential);
    }

    #[Test]
    public function every_recently_replaced_key_is_listed(): void
    {
        $user = $this->teacher();

        foreach (['primeira', 'segunda'] as $name) {
            $this->connectionFor($user, [
                'status' => AiPersonalConnection::REVOKED, 'credential' => null, 'is_default_funding' => false,
                'credential_fingerprint' => hash('sha256', $name), 'revoked_at' => now(),
            ]);
        }

        $this->connectionFor($user);

        $this->get('/settings/ai')->assertInertia(fn ($inertia) => $inertia->has('previousKeys', 2));
    }
}
