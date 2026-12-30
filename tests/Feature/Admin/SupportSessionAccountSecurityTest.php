<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Numa sessão de suporte técnico, a segurança da conta do professor não se
 * altera nem se consulta: email, palavra-passe, 2FA, passkeys, confirmação da
 * palavra-passe e eliminação/encerramento da conta. Fora da sessão de suporte,
 * nada muda para o professor.
 */
class SupportSessionAccountSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function technician(): User
    {
        $technician = User::factory()->create();
        $technician->forceFill([
            'is_platform_admin' => true,
            'is_support_technician' => true,
        ])->save();

        return $technician;
    }

    private function passkeyFor(User $user): int
    {
        return (int) DB::table('passkeys')->insertGetId([
            'user_id' => $user->id,
            'name' => 'Chave de teste',
            'credential_id' => 'credencial-ficticia-'.$user->id,
            'credential' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function snapshot(User $user): array
    {
        return [
            'user' => User::query()->whereKey($user->id)->first()?->getAttributes(),
            'passkeys' => DB::table('passkeys')->where('user_id', $user->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        ];
    }

    /**
     * Cada rota de segurança da conta, com a confirmação da palavra-passe
     * presente na sessão: a recusa não depende dela.
     *
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function accountSecurityRoutes(): iterable
    {
        yield 'perfil (nome e email)' => ['patch', '/settings/profile', ['name' => 'Outro nome', 'email' => 'outro@example.test']];
        yield 'ativar 2FA' => ['post', '/user/two-factor-authentication', []];
        yield 'confirmar 2FA' => ['post', '/user/confirmed-two-factor-authentication', ['code' => '123456']];
        yield 'desativar 2FA' => ['delete', '/user/two-factor-authentication', []];
        yield 'QR do 2FA' => ['get', '/user/two-factor-qr-code', []];
        yield 'chave do 2FA' => ['get', '/user/two-factor-secret-key', []];
        yield 'códigos de recuperação' => ['get', '/user/two-factor-recovery-codes', []];
        yield 'regenerar códigos de recuperação' => ['post', '/user/two-factor-recovery-codes', []];
        yield 'opções de registo de passkey' => ['get', '/user/passkeys/options', []];
        yield 'registar passkey' => ['post', '/user/passkeys', ['name' => 'Outra', 'credential' => []]];
        yield 'remover passkey' => ['delete', '/user/passkeys/{passkey}', []];
        yield 'opções de confirmação por passkey' => ['get', '/passkeys/confirm/options', []];
        yield 'confirmar por passkey' => ['post', '/passkeys/confirm', ['credential' => []]];
        yield 'página de confirmação da palavra-passe' => ['get', '/user/confirm-password', []];
        yield 'confirmar a palavra-passe' => ['post', '/user/confirm-password', ['password' => 'password']];
        yield 'página de segurança' => ['get', '/settings/security', []];
        yield 'mudar a palavra-passe' => ['put', '/settings/password', ['current_password' => 'password', 'password' => 'NovaPalavra-Passe-2026!', 'password_confirmation' => 'NovaPalavra-Passe-2026!']];
        yield 'eliminar a conta' => ['delete', '/settings/profile', ['password' => 'password']];
        yield 'pedir o encerramento da conta' => ['post', '/settings/account-closure', []];
        yield 'cancelar o encerramento da conta' => ['delete', '/settings/account-closure', []];
        yield 'reenviar a verificação do email' => ['post', '/email/verification-notification', []];
        yield 'criar a exportação pessoal' => ['post', '/data-exports', []];
        yield 'descarregar a exportação pessoal' => ['get', '/data-exports/01JZZZZZZZZZZZZZZZZZZZZZZZ', []];
        yield 'carregar uma cópia de segurança' => ['post', '/data-imports', []];
        yield 'ler a pré-visualização de uma cópia de segurança' => ['get', '/data-imports/01JZZZZZZZZZZZZZZZZZZZZZZZ', []];
        yield 'confirmar o restauro de uma cópia' => ['post', '/data-imports/01JZZZZZZZZZZZZZZZZZZZZZZZ/confirm', []];
        yield 'eliminar uma cópia carregada' => ['delete', '/data-imports/01JZZZZZZZZZZZZZZZZZZZZZZZ', []];
    }

    /** @param  array<string, mixed>  $data */
    #[Test]
    #[DataProvider('accountSecurityRoutes')]
    public function every_account_security_route_is_refused_in_a_support_session(string $method, string $uri, array $data): void
    {
        $technician = $this->technician();
        $teacher = User::factory()->withTwoFactor()->create();
        $uri = str_replace('{passkey}', (string) $this->passkeyFor($teacher), $uri);
        $before = $this->snapshot($teacher);

        $this->actingAs($teacher)->withSession([
            'impersonator_id' => $technician->id,
            'support_access_id' => 'acesso-de-teste',
            'auth.password_confirmed_at' => time(),
        ]);

        $this->json($method, $uri, $data)->assertForbidden();

        $this->assertSame($before, $this->snapshot($teacher));
        $this->assertSame($technician->id, session('impersonator_id'));
        $this->assertAuthenticatedAs($teacher);
    }

    #[Test]
    public function starting_a_support_session_does_not_carry_the_administrators_password_confirmation(): void
    {
        $technician = $this->technician();
        $teacher = User::factory()->withTwoFactor()->create();
        $organization = $teacher->personalOrganization();

        $this->actingAs($technician)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post("/admin/accounts/{$organization->ulid}/impersonate", ['category' => 'diagnosis'])
            ->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($teacher);
        $this->assertFalse(session()->has('auth.password_confirmed_at'));

        $this->getJson('/user/two-factor-secret-key')->assertForbidden();
        $this->getJson('/user/two-factor-recovery-codes')->assertForbidden();
    }

    #[Test]
    public function ending_a_support_session_clears_the_password_confirmation(): void
    {
        $technician = $this->technician();
        $teacher = User::factory()->create();

        $this->actingAs($teacher)->withSession([
            'impersonator_id' => $technician->id,
            'support_access_id' => 'acesso-de-teste',
            'auth.password_confirmed_at' => time(),
        ]);

        $this->post('/impersonate/stop')->assertRedirect('/admin');

        $this->assertAuthenticatedAs($technician);
        $this->assertFalse(session()->has('auth.password_confirmed_at'));
    }

    #[Test]
    public function signing_out_inside_a_support_session_ends_it_and_audits_the_end(): void
    {
        $technician = $this->technician();
        $teacher = User::factory()->create();
        $organization = $teacher->personalOrganization();

        $this->actingAs($technician)
            ->post("/admin/accounts/{$organization->ulid}/impersonate", ['category' => 'diagnosis'])
            ->assertRedirect('/dashboard');
        $started = $this->trail($organization, 'admin.impersonation_started');

        $this->post('/logout')->assertRedirect();

        $this->assertGuest();
        $this->assertFalse(session()->has('impersonator_id'));
        $stopped = $this->trail($organization, 'admin.impersonation_stopped');
        $this->assertSame($technician->id, $stopped->causer_id);
        $this->assertSame($started->properties['support_access_id'], $stopped->properties['support_access_id']);
        $this->assertSame('logout', $stopped->properties['ended_by']);
        $this->assertArrayNotHasKey('acting_as_user_id', $stopped->properties);
    }

    #[Test]
    public function an_ordinary_sign_out_records_no_support_event(): void
    {
        $teacher = User::factory()->create();
        $organization = $teacher->personalOrganization();

        $this->actingAs($teacher)->post('/logout')->assertRedirect();

        $this->assertGuest();
        $this->assertFalse(app(CurrentOrganization::class)->runFor(
            $organization,
            fn (): bool => AuditEvent::query()->where('event', 'admin.impersonation_stopped')->exists(),
        ));
    }

    #[Test]
    public function outside_a_support_session_the_teacher_keeps_every_account_security_action(): void
    {
        $teacher = User::factory()->withTwoFactor()->create();
        $this->actingAs($teacher)->withSession(['auth.password_confirmed_at' => time()]);

        $this->getJson('/user/two-factor-secret-key')->assertOk();
        $this->getJson('/user/two-factor-recovery-codes')->assertOk();
        $this->get('/settings/security')->assertOk();

        $this->patch('/settings/profile', ['name' => 'Novo nome', 'email' => 'novo@example.test'])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/settings/profile');
        $this->assertSame('novo@example.test', $teacher->refresh()->email);

        $passkey = $this->passkeyFor($teacher);
        $this->deleteJson("/user/passkeys/{$passkey}")->assertSuccessful();
        $this->assertFalse(DB::table('passkeys')->where('id', $passkey)->exists());

        $this->deleteJson('/user/two-factor-authentication')->assertSuccessful();
        $this->assertNull($teacher->refresh()->two_factor_secret);
    }

    #[Test]
    public function outside_a_support_session_the_teacher_still_confirms_the_password_and_changes_it(): void
    {
        $teacher = User::factory()->create();
        $this->actingAs($teacher);

        $this->post('/user/confirm-password', ['password' => 'password'])->assertSessionHasNoErrors();
        $this->assertTrue(session()->has('auth.password_confirmed_at'));

        $this->put('/settings/password', [
            'current_password' => 'password',
            'password' => 'NovaPalavra-Passe-2026!',
            'password_confirmation' => 'NovaPalavra-Passe-2026!',
        ])->assertSessionHasNoErrors();
        $this->assertTrue(password_verify('NovaPalavra-Passe-2026!', (string) $teacher->refresh()->password));
    }

    /** @return iterable<string, array{string}> */
    public static function waysToEnd(): iterable
    {
        yield 'Terminar acesso' => ['/impersonate/stop'];
        yield 'Terminar sessão' => ['/logout'];
    }

    #[Test]
    #[DataProvider('waysToEnd')]
    public function when_the_end_cannot_be_audited_the_support_session_stays_marked(string $uri): void
    {
        $technician = $this->technician();
        $teacher = User::factory()->create(['email' => 'professor@example.test']);
        $organization = $teacher->personalOrganization();

        $this->actingAs($technician)
            ->post("/admin/accounts/{$organization->ulid}/impersonate", ['category' => 'diagnosis'])
            ->assertRedirect('/dashboard');

        $this->app->instance(AuditLog::class, new class extends AuditLog
        {
            public function record(string $event, ?Model $subject = null, ?User $causer = null, ?string $summary = null, array $properties = []): AuditEvent
            {
                throw new RuntimeException('Gravação indisponível.');
            }
        });

        $this->post($uri)->assertServerError();

        $this->assertAuthenticatedAs($teacher);
        $this->assertSame($technician->id, session('impersonator_id'));
        $this->patch('/settings/profile', ['name' => 'Outro nome', 'email' => 'outro@example.test'])->assertForbidden();
        $this->assertSame('professor@example.test', $teacher->refresh()->email);
    }

    #[Test]
    public function when_signing_out_fails_after_the_audit_the_support_session_stays_marked(): void
    {
        $technician = $this->technician();
        $teacher = User::factory()->create(['email' => 'professor@example.test']);
        $organization = $teacher->personalOrganization();

        $this->actingAs($technician)
            ->post("/admin/accounts/{$organization->ulid}/impersonate", ['category' => 'diagnosis'])
            ->assertRedirect('/dashboard');

        // Um middleware que corre depois da fronteira da sessão de suporte falha no logout.
        $this->app->instance(HandleInertiaRequests::class, new class extends HandleInertiaRequests
        {
            public function handle(Request $request, Closure $next): Response
            {
                if ($request->routeIs('logout')) {
                    throw new RuntimeException('Falha posterior.');
                }

                return parent::handle($request, $next);
            }
        });

        $this->post('/logout')->assertServerError();

        $this->assertTrue($this->trailHas($organization, 'admin.impersonation_stopped'));
        $this->assertAuthenticatedAs($teacher);
        $this->assertSame($technician->id, session('impersonator_id'));
        $this->patch('/settings/profile', ['name' => 'Outro nome', 'email' => 'outro@example.test'])->assertForbidden();
        $this->assertSame('professor@example.test', $teacher->refresh()->email);
    }

    #[Test]
    public function the_end_is_audited_where_the_start_was_even_without_a_personal_organization(): void
    {
        $technician = $this->technician();
        $owner = User::factory()->withoutOrganization()->create();
        $institution = Organization::factory()->institutional()->withMember($owner)->create(['owner_id' => $owner->id]);
        $this->assertNull($owner->personalOrganization());

        $this->actingAs($technician)
            ->post("/admin/accounts/{$institution->ulid}/impersonate", ['category' => 'diagnosis'])
            ->assertRedirect('/dashboard');
        $this->assertSame($institution->id, session('support_organization_id'));
        $started = $this->trail($institution, 'admin.impersonation_started');

        $this->post('/impersonate/stop')->assertRedirect('/admin');

        $stopped = $this->trail($institution, 'admin.impersonation_stopped');
        $this->assertSame($technician->id, $stopped->causer_id);
        $this->assertSame($started->properties['support_access_id'], $stopped->properties['support_access_id']);
        $this->assertFalse(session()->has('support_organization_id'));
    }

    #[Test]
    public function a_long_address_still_fits_the_audit_summary(): void
    {
        $technician = $this->technician();
        $teacher = User::factory()->create(['email' => str_repeat('a', 240).'@example.test']);
        $organization = $teacher->personalOrganization();

        $this->actingAs($technician)
            ->post("/admin/accounts/{$organization->ulid}/impersonate", ['category' => 'diagnosis'])
            ->assertRedirect('/dashboard');
        $this->post('/impersonate/stop')->assertRedirect('/admin');

        foreach (['admin.impersonation_started', 'admin.impersonation_stopped'] as $event) {
            $this->assertLessThanOrEqual(255, mb_strlen((string) $this->trail($organization, $event)->summary), $event);
        }
    }

    #[Test]
    public function without_the_technician_ending_the_support_session_signs_out(): void
    {
        $teacher = User::factory()->create();

        $this->actingAs($teacher)->withSession([
            'impersonator_id' => 999_999,
            'support_access_id' => 'acesso-de-teste',
        ]);

        $this->post('/impersonate/stop')->assertRedirect('/');

        $this->assertGuest();
        $this->assertFalse(session()->has('impersonator_id'));
        $this->assertFalse(session()->has('support_access_id'));
    }

    private function trailHas(Organization $organization, string $event): bool
    {
        return app(CurrentOrganization::class)->runFor(
            $organization,
            fn (): bool => AuditEvent::query()->where('event', $event)->exists(),
        );
    }

    private function trail(Organization $organization, string $event): AuditEvent
    {
        return app(CurrentOrganization::class)->runFor(
            $organization,
            fn (): AuditEvent => AuditEvent::query()->where('event', $event)->sole(),
        );
    }
}
