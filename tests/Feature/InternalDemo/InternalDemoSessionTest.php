<?php

namespace Tests\Feature\InternalDemo;

use App\Actions\InternalDemo\ProvisionInternalDemoAccount;
use App\Http\Middleware\EnforceInternalDemoSession;
use App\Http\Middleware\EnforceSupportSessionAccountBoundaries;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\StudentIdentity;
use App\Models\User;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Gateway\AiAsk;
use App\Services\Ai\Gateway\AiGateway;
use App\Services\Ai\Gateway\AiUseCase;
use App\Services\Ai\Providers\FakeAiTextProvider;
use App\Services\Audit\AuditLog;
use App\Services\StudentEnrollmentService;
use App\Support\InternalDemo\InternalDemo;
use App\Support\InternalDemo\InternalDemoSession;
use App\Support\Legal\TransversalAcceptance;
use App\Support\Privacy\AiPayloadSanitizer;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Support\SessionKey;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\SubscribesOrganizations;
use Tests\TestCase;
use Throwable;

/**
 * A sessão de demonstração: um administrador entra na conta de demonstração interna e usa a
 * aplicação como um professor, IA incluída. Nas sessões de suporte técnico nada muda, nem nesta
 * conta. Nenhum motor real é chamado; só dados fictícios.
 */
class InternalDemoSessionTest extends TestCase
{
    use RefreshDatabase, SubscribesOrganizations;

    private User $admin;

    private User $teacher;

    private Organization $demo;

    private User $demoUser;

    private FakeAiTextProvider $engine;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-12-31 10:00:00', 'Europe/Lisbon'));
        config([
            'lapis.ai.driver' => 'fake',
            'lapis.ai.model' => 'fake-model',
            'lapis.ai.key' => 'fictitious-production-key-000000',
            'lapis.ai.max_output_tokens' => 1000,
            'lapis.ai.per_minute' => 1000,
            'lapis.ai.organization_per_minute' => 1000,
            'lapis.ai.user_monthly_tokens' => null,
            'lapis.ai.budget.monthly_cents' => '100000',
            'lapis.ai.budget.usd_to_eur' => '1',
            'lapis.ai.budget.surcharge_percent' => '0',
            'lapis.ai.budget.user_daily_share_percent' => 100,
            'lapis.ai.budget.exempt_user_ids' => '',
            'lapis.ai.prices' => ['fake-model' => ['input' => 0, 'output' => 1000]],
        ]);
        $this->engine = app(FakeAiTextProvider::class);

        $this->admin = User::factory()->create(['email' => 'administradora-ficticia@example.test']);
        $this->admin->forceFill(['is_platform_admin' => true, 'is_support_technician' => true])->save();
        $this->teacher = User::factory()->create(['email' => 'professora-ficticia@example.test']);
        $this->subscribeOrganizationTo($this->teacher->personalOrganization() ?? $this->fail('Sem organização.'), 'pro');

        app(ProvisionInternalDemoAccount::class)->apply($this->admin);
        $this->demo = Organization::query()->where('is_internal_demo', true)->sole();
        $this->demoUser = $this->demo->owner ?? $this->fail('Sem conta.');
    }

    private function start(?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->post("/admin/accounts/{$this->demo->ulid}/demo-session");
    }

    private function demoClass(): SchoolClass
    {
        return app(CurrentOrganization::class)->runFor($this->demo, fn (): SchoolClass => SchoolClass::query()->where('label', '7.º A')->sole());
    }

    /**
     * O resultado de cada caso de uso do professor, pedido à porta da IA: «ok» ou o motivo da recusa.
     *
     * @return array<string, string>
     */
    private function outcomes(User $user, Organization $organization, ?SchoolClass $class): array
    {
        $outcomes = [];
        app(CurrentOrganization::class)->set($organization);

        foreach (AiUseCase::cases() as $useCase) {
            if ($useCase->capability() === null) {
                continue;
            }

            try {
                app(AiGateway::class)->ask(new AiAsk(
                    useCase: $useCase,
                    instruction: 'Responde OK.',
                    content: app(AiPayloadSanitizer::class)->sanitise('Teste.'),
                    promptVersion: 'teste/1',
                    class: $class,
                ), $user);
                $outcomes[$useCase->value] = 'ok';
            } catch (AiUnavailable $exception) {
                $outcomes[$useCase->value] = $exception->reason();
            } catch (Throwable $exception) {
                $outcomes[$useCase->value] = $exception::class;
            }
        }

        return $outcomes;
    }

    private function auditCount(string $event): int
    {
        return AuditEvent::query()->withoutGlobalScopes()->where('event', $event)->count();
    }

    // ------------------------------------------------------------ a matriz

    #[Test]
    public function the_ai_matrix_support_sessions_refuse_everywhere_and_the_demo_session_behaves_like_a_teacher(): void
    {
        $class = $this->demoClass();

        // Como um professor, fora de qualquer sessão especial: é a referência.
        $this->actingAs($this->demoUser);
        $baseline = $this->outcomes($this->demoUser, $this->demo, $class);
        $this->assertContains('ok', $baseline, 'A conta de demonstração tem de chegar à IA como um professor.');

        // Acesso técnico numa conta normal: tudo recusado, como sempre.
        $this->actingAs($this->teacher)->withSession(['impersonator_id' => $this->admin->id, 'support_organization_id' => $this->teacher->personalOrganization()?->id]);
        foreach ($this->outcomes($this->teacher, $this->teacher->personalOrganization() ?? $this->fail(), null) as $useCase => $outcome) {
            $this->assertSame(AiUnavailable::SUPPORT_SESSION, $outcome, $useCase);
        }

        // Acesso técnico NA conta de demonstração: também recusado.
        $this->actingAs($this->demoUser)->withSession(['impersonator_id' => $this->admin->id, 'support_organization_id' => $this->demo->id]);
        foreach ($this->outcomes($this->demoUser, $this->demo, $class) as $useCase => $outcome) {
            $this->assertSame(AiUnavailable::SUPPORT_SESSION, $outcome, $useCase);
        }
        session()->forget(['impersonator_id', 'support_organization_id']);

        // Sessão de demonstração: exatamente o mesmo que o professor, e cada pedido no rasto.
        $this->start()->assertRedirect('/dashboard');
        $this->assertTrue(InternalDemoSession::isActive());
        app()->forgetScopedInstances();
        $before = $this->auditCount('admin.demo_session_ai_request');
        $this->assertSame($baseline, $this->outcomes($this->demoUser, $this->demo, $class));
        $this->assertSame(count($baseline), $this->auditCount('admin.demo_session_ai_request') - $before);

        $event = AuditEvent::query()->withoutGlobalScopes()->where('event', 'admin.demo_session_ai_request')->latest('id')->firstOrFail();
        $this->assertSame($this->admin->id, (int) $event->causer_id);
        // O MySQL reordena as chaves do JSON: compara-se o conjunto.
        $this->assertEqualsCanonicalizing(['organization_id', 'user_id', 'demo_session_id', 'use_case', 'capability'], array_keys((array) $event->properties));
        $this->assertStringNotContainsString('Teste.', json_encode($event->properties) ?: '');
    }

    #[Test]
    public function the_exclusions_still_hold_in_the_demo_session(): void
    {
        $this->start();
        $support = app(CurrentOrganization::class)->runFor($this->demo, fn (): SchoolClass => SchoolClass::query()->where('is_support_class', true)->firstOrFail());

        foreach ($this->outcomes($this->demoUser, $this->demo, $support) as $useCase => $outcome) {
            $this->assertSame('excluded', $outcome, $useCase);
        }
    }

    // ------------------------------------------------------------ quem abre e onde chega

    #[Test]
    public function only_a_platform_administrator_opens_it_and_only_on_the_marked_organization(): void
    {
        $this->start($this->teacher)->assertForbidden();

        $technician = User::factory()->create();
        $technician->forceFill(['is_support_technician' => true])->save();
        $this->start($technician)->assertForbidden();

        $this->actingAs($this->admin)
            ->post('/admin/accounts/'.($this->teacher->personalOrganization()?->ulid).'/demo-session')
            ->assertSessionHasErrors('account');

        $this->assertSame(0, $this->auditCount('admin.demo_session_started'));
        $this->assertFalse(InternalDemoSession::isActive());
    }

    #[Test]
    public function it_opens_as_the_demo_account_with_a_banner_audited_and_without_a_support_marker(): void
    {
        $this->start()->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($this->demoUser);
        $this->assertFalse(session()->has('impersonator_id'));
        $this->assertTrue((bool) session(SessionKey::CLEAR_HISTORY));
        $this->assertSame(1, $this->auditCount('admin.demo_session_started'));

        $this->get('/dashboard')->assertOk()
            ->assertInertia(fn ($page) => $page->where('demoSession.expires_at', '11:00')->where('impersonating', null));
    }

    #[Test]
    public function only_leaving_the_demonstration_returns_to_the_administrator_and_logging_out_really_logs_out(): void
    {
        $this->start();

        $this->post('/demo-session/stop')->assertRedirect("/admin/accounts/{$this->demo->ulid}")->assertStatus(303);

        $this->assertAuthenticatedAs($this->admin);
        $this->assertFalse(InternalDemoSession::isActive());
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'admin.demo_session_ended')->where('properties->reason', 'saida')->count());
        $this->assertTrue((bool) session(SessionKey::CLEAR_HISTORY));

        // «Terminar sessão» termina mesmo: não devolve o Backoffice.
        $this->start();
        $this->post('/logout')->assertRedirect('/');
        $this->assertGuest();
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'admin.demo_session_ended')->where('properties->reason', 'terminar_sessao')->count());
    }

    #[Test]
    public function an_ended_session_replayed_by_a_parallel_request_is_closed(): void
    {
        $this->start();
        $keys = collect(session()->all())->only([InternalDemoSession::BY, InternalDemoSession::ID, InternalDemoSession::ORGANIZATION, InternalDemoSession::EXPIRES_AT])->all();
        $this->post('/demo-session/stop');

        $this->actingAs($this->demoUser)->withSession($keys)->get('/dashboard')->assertRedirect('/login');

        $this->assertGuest();
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'admin.demo_session_ended')->where('properties->reason', 'terminada')->count());
    }

    #[Test]
    public function it_closes_by_itself_when_time_is_up_and_nobody_stays_signed_in(): void
    {
        $this->start();
        $this->travel(61)->minutes();

        // Uma gravação depois do fim: 303, para o navegador não repetir o PUT.
        $this->put('/settings/lapis-presence', ['presence' => 'normal'])->assertStatus(303)->assertRedirect('/login');

        $this->assertGuest();
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'admin.demo_session_ended')->where('properties->reason', 'expirada')->count());
    }

    #[Test]
    public function a_json_request_after_the_end_gets_a_401(): void
    {
        $this->start();
        $this->travel(61)->minutes();

        $this->getJson('/dashboard')->assertUnauthorized();
        $this->assertGuest();
    }

    #[Test]
    public function it_closes_by_itself_when_an_invariant_breaks(): void
    {
        $this->start();
        // Por fora da aplicação (a escrita pela aplicação é recusada antes, ver abaixo).
        $identityId = app(CurrentOrganization::class)->runFor($this->demo, fn (): int => (int) StudentIdentity::query()->value('id'));
        DB::table('student_identities')->where('id', $identityId)->update(['display_name' => encrypt('Aluno Sem Marca', false)]);

        $this->get('/dashboard')->assertRedirect('/login');

        $this->assertGuest();
        $this->assertSame(1, AuditEvent::query()->withoutGlobalScopes()->where('event', 'admin.demo_session_ended')->where('properties->reason', 'invariantes')->count());
    }

    #[Test]
    public function the_demo_organization_never_stores_a_student_that_is_not_fictitious(): void
    {
        $class = $this->demoClass();
        $before = app(CurrentOrganization::class)->runFor($this->demo, fn (): int => StudentIdentity::query()->count());

        foreach (['name' => ['name' => 'Maria Real'], 'birth_date' => ['name' => 'Fictícia 99', 'birth_date' => '2013-05-01']] as $field => $data) {
            try {
                app(CurrentOrganization::class)->runFor($this->demo, fn () => app(StudentEnrollmentService::class)->enrollNew($class, $data));
                $this->fail('O aluno devia ter sido recusado.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }

        $this->assertSame($before, app(CurrentOrganization::class)->runFor($this->demo, fn (): int => StudentIdentity::query()->count()));

        // Numa conta real nada muda.
        $real = new StudentIdentity;
        $real->forceFill(['organization_id' => $this->teacher->personalOrganization()?->id, 'display_name' => 'Maria Real', 'birth_date' => '2013-05-01']);
        InternalDemo::assertFictitiousStudent($real);
        $this->addToAssertionCount(1);
    }

    #[Test]
    public function it_closes_when_another_member_appears_or_the_administrator_loses_the_role(): void
    {
        $this->start();
        DB::table('organization_memberships')->insert(['organization_id' => $this->demo->id, 'user_id' => $this->teacher->id, 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
        DB::table('organization_memberships')->where('organization_id', $this->demo->id)->where('user_id', $this->teacher->id)->delete();

        $this->start();
        $this->admin->forceFill(['is_platform_admin' => false])->save();
        $this->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();
    }

    #[Test]
    public function it_never_reaches_another_organization(): void
    {
        $other = $this->teacher->personalOrganization() ?? $this->fail();
        $class = app(CurrentOrganization::class)->runFor($other, fn (): SchoolClass => SchoolClass::factory()->create());

        $this->start();
        $this->withSession(['organization_id' => $other->id])->get('/dashboard')->assertOk();
        $this->assertSame($this->demo->id, app(CurrentOrganization::class)->id());
        $this->get("/classes/{$class->ulid}")->assertNotFound();
        $this->get('/admin')->assertForbidden();
        $this->post("/admin/accounts/{$other->ulid}/impersonate", ['category' => 'other'])->assertForbidden();
    }

    #[Test]
    public function it_cannot_give_the_account_credentials_a_new_identity_a_closure_or_reach_the_team(): void
    {
        $this->start();

        $this->put('/settings/password', ['current_password' => 'x', 'password' => 'Nova-palavra-1', 'password_confirmation' => 'Nova-palavra-1'])->assertForbidden();
        $this->patch('/settings/profile', ['name' => 'Outro Nome', 'email' => 'outro@example.test'])->assertForbidden();
        $this->post('/user/two-factor-authentication')->assertForbidden();
        $this->post(route('legal-acceptance.store'), ['conditions_text_hash' => 'x'])->assertForbidden();
        $this->post(route('support.store'), ['subject' => 'x', 'description' => 'x'])->assertForbidden();
        $this->post(route('settings.checkout.store'), [])->assertForbidden();

        $this->assertSame(ProvisionInternalDemoAccount::EMAIL, $this->demoUser->fresh()?->email);
        $this->assertSame(0, DB::table('legal_acceptances')->count());
        $this->assertTrue(InternalDemoSession::isActive());
    }

    #[Test]
    public function the_refused_routes_cover_everything_a_support_session_refuses_except_export_and_restore(): void
    {
        $names = collect(Route::getRoutes()->getRoutes())->map(fn ($route): string => (string) $route->getName())->filter()->values();

        foreach ($names as $name) {
            $allowed = in_array($name, EnforceInternalDemoSession::ALLOWED_DESPITE_SUPPORT_RULES, true)
                || str_starts_with($name, 'data-imports.');

            if (EnforceSupportSessionAccountBoundaries::refuses($name) && ! $allowed) {
                $this->assertTrue(EnforceInternalDemoSession::refuses($name), $name);
            }
        }

        foreach (EnforceInternalDemoSession::REFUSED_ROUTE_NAMES as $name) {
            $this->assertContains($name, $names->all(), 'Rota inexistente na lista: '.$name);
        }

        $this->assertFalse(EnforceInternalDemoSession::refuses('data-exports.store'));
        $this->assertTrue(EnforceInternalDemoSession::refuses('legal-acceptance.store'));
    }

    #[Test]
    public function the_updated_conditions_do_not_block_it_and_nothing_is_accepted_for_the_account(): void
    {
        config(['lapis.legal.terms_responsibility_effective_from' => '2027-01-01']);
        $this->travelTo(Carbon::parse('2027-01-04 10:00:00', 'Europe/Lisbon'));
        $this->assertTrue(TransversalAcceptance::required());

        // Fora da sessão de demonstração, a conta é travada como qualquer outra.
        $this->actingAs($this->demoUser)->putJson('/settings/lapis-presence', ['presence' => 'normal'])
            ->assertForbidden()->assertJsonPath('reason', 'legal_acceptance');

        // A sessão aberta pelo administrador (o próprio Backoffice pede-lhe as condições dele; aqui
        // interessa a conta de demonstração).
        $this->actingAs($this->demoUser)->withSession([
            InternalDemoSession::BY => $this->admin->id,
            InternalDemoSession::ID => 'sessao-de-ensaio',
            InternalDemoSession::ORGANIZATION => $this->demo->id,
            InternalDemoSession::EXPIRES_AT => now()->addMinutes(30)->getTimestamp(),
            'organization_id' => $this->demo->id,
        ]);
        $response = $this->putJson('/settings/lapis-presence', ['presence' => 'normal']);
        $this->assertNotSame('legal_acceptance', $response->json('reason'));
        $this->assertNotContains($response->status(), [401, 403]);
        // E a sessão continua: não foi um fecho por outro motivo.
        $this->assertTrue(InternalDemoSession::isActive());
        $this->assertAuthenticatedAs($this->demoUser);

        $this->assertSame(0, DB::table('legal_acceptances')->count());
        $this->assertNull($this->demoUser->fresh()?->terms_accepted_at);
    }

    #[Test]
    public function without_its_audit_trail_an_ai_request_is_not_sent(): void
    {
        $this->start();
        $this->mock(AuditLog::class, function ($mock): void {
            $mock->shouldReceive('recordPlatform')->andThrow(new \RuntimeException('rasto indisponível'));
            $mock->shouldReceive('record')->andReturnUsing(fn () => new AuditEvent);
        });
        app()->forgetScopedInstances();

        $outcomes = $this->outcomes($this->demoUser, $this->demo, $this->demoClass());

        $this->assertNull($this->engine->lastRequest());
        $this->assertNotContains('ok', $outcomes);
    }

    #[Test]
    public function only_the_provisioning_action_ever_writes_the_mark_and_only_on_a_new_organization(): void
    {
        $writers = [];

        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            $source = $file->getContents();

            // Qualquer escrita da coluna: atribuição num array (fora do cast e das leituras para o
            // Backoffice), atribuição de propriedade, `update`/`insert` ou SQL cru.
            $patterns = [
                '/[\'"]is_internal_demo[\'"]\s*=>\s*+(?!\'boolean\'|\$organization->isInternalDemo\(\))/',
                '/->is_internal_demo\s*=(?!=)/',
                '/(update|insert|upsert|updateOrInsert)\([^;]*is_internal_demo/',
                '/setAttribute\(\s*[\'"]is_internal_demo/',
                '/set\s+[`"]?is_internal_demo/i',
            ];

            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $source) === 1) {
                    $writers[] = str_replace('\\', '/', substr($file->getRealPath(), strlen(base_path()) + 1));

                    break;
                }
            }
        }

        $this->assertSame(['app/Actions/InternalDemo/ProvisionInternalDemoAccount.php'], $writers);

        // E esse escritor nunca marca uma organização que já exista: só a que acabou de criar.
        $source = (string) file_get_contents(app_path('Actions/InternalDemo/ProvisionInternalDemoAccount.php'));
        $this->assertSame(1, substr_count($source, "'is_internal_demo' => true"));
        $this->assertMatchesRegularExpression('/createPersonalOrganization->create\(\$teacher[\s\S]{0,400}\'is_internal_demo\' => true/', $source);
    }

    #[Test]
    public function entering_forgets_the_administrators_remember_me(): void
    {
        $recaller = auth()->guard('web')->getRecallerName();

        $response = $this->actingAs($this->admin)
            ->withCookie($recaller, $this->admin->id.'|token-ficticio|hash')
            ->post("/admin/accounts/{$this->demo->ulid}/demo-session");

        $response->assertRedirect('/dashboard')->assertCookieExpired($recaller);
        $this->assertAuthenticatedAs($this->demoUser);
    }

    #[Test]
    public function a_refused_photo_or_process_number_says_so_on_its_own_field(): void
    {
        foreach (['photo' => ['photo_path' => 'x.jpg'], 'school_number' => ['school_number' => '1234']] as $field => $attributes) {
            $identity = new StudentIdentity;
            $identity->forceFill(['organization_id' => $this->demo->id, 'display_name' => 'Fictícia 1', ...$attributes]);

            try {
                InternalDemo::assertFictitiousStudent($identity);
                $this->fail($field.' devia ter sido recusado.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }
    }
}
