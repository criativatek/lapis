<?php

namespace Tests\Feature\Settings;

use App\Mail\AccountEmailChangedMail;
use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Mudar o email da conta pede a palavra-passe atual (ou uma confirmação dos
 * últimos 15 minutos, que também se faz com uma chave de acesso) e avisa o
 * endereço anterior, se estava verificado. Mudar só o nome não pede nada.
 */
class ProfileEmailChangeTest extends TestCase
{
    use RefreshDatabase;

    private function teacher(): User
    {
        return User::factory()->create(['name' => 'Professora', 'email' => 'antigo@example.test']);
    }

    #[Test]
    public function changing_the_email_without_the_current_password_is_refused(): void
    {
        Mail::fake();
        $teacher = $this->teacher();

        $this->actingAs($teacher)
            ->patch('/settings/profile', ['name' => 'Professora', 'email' => 'novo@example.test'])
            ->assertSessionHasErrors(['current_password' => 'Para mudar o email, indique a palavra-passe atual.']);

        $this->assertSame('antigo@example.test', $teacher->refresh()->email);
        $this->assertNotNull($teacher->email_verified_at);
        Mail::assertNothingSent();
    }

    #[Test]
    public function a_wrong_current_password_is_refused(): void
    {
        Mail::fake();
        $teacher = $this->teacher();

        $this->actingAs($teacher)
            ->patch('/settings/profile', ['name' => 'Professora', 'email' => 'novo@example.test', 'current_password' => 'errada'])
            ->assertSessionHasErrors('current_password');

        $this->assertSame('antigo@example.test', $teacher->refresh()->email);
        Mail::assertNothingSent();
    }

    #[Test]
    public function with_the_current_password_the_email_changes_and_the_previous_address_is_told(): void
    {
        Mail::fake();
        $teacher = $this->teacher();

        $this->actingAs($teacher)
            ->patch('/settings/profile', ['name' => 'Professora', 'email' => 'novo@example.test', 'current_password' => 'password'])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/settings/profile');

        $this->assertSame('novo@example.test', $teacher->refresh()->email);
        $this->assertNull($teacher->email_verified_at);
        Mail::assertSent(AccountEmailChangedMail::class, fn (AccountEmailChangedMail $mail): bool => $mail->hasTo('antigo@example.test') && ! $mail->hasTo('novo@example.test'));
        Mail::assertSentCount(1);
    }

    #[Test]
    public function the_notice_carries_neither_the_new_address_nor_the_password(): void
    {
        $mail = new AccountEmailChangedMail(now());
        $html = $mail->render();

        $this->assertStringContainsString('foi alterado em', $html);
        $this->assertStringContainsString(route('support.public.create'), $html);
        $this->assertStringNotContainsString('@', strip_tags(str_replace(route('support.public.create'), '', $html)));
    }

    #[Test]
    public function a_failed_notice_does_not_undo_the_change(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('Envio indisponível.'));
        $teacher = $this->teacher();

        $this->actingAs($teacher)
            ->patch('/settings/profile', ['name' => 'Professora', 'email' => 'novo@example.test', 'current_password' => 'password'])
            ->assertSessionHasNoErrors();

        $this->assertSame('novo@example.test', $teacher->refresh()->email);
    }

    #[Test]
    public function the_new_address_receives_the_verification_link(): void
    {
        Mail::fake();
        Notification::fake();
        $teacher = $this->teacher();

        $this->actingAs($teacher)
            ->patch('/settings/profile', ['name' => 'Professora', 'email' => 'novo@example.test', 'current_password' => 'password'])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/settings/profile')
            ->assertSessionHas('inertia.flash_data', fn (array $flash): bool => $flash['toast']['message'] === 'Perfil atualizado. Enviámos uma ligação para confirmar o novo endereço.');

        Notification::assertSentTo(
            $teacher,
            VerifyEmail::class,
            fn (VerifyEmail $notification, array $channels, User $notifiable): bool => $notifiable->email === 'novo@example.test',
        );
        Notification::assertCount(1);

        // Sem a verificação, a aplicação manda para a página de verificação; o perfil continua aberto.
        $this->get('/dashboard')->assertRedirect('/email/verify');
        $this->get('/settings/profile')->assertOk();
    }

    #[Test]
    public function when_the_mail_server_fails_the_message_says_the_link_was_not_sent(): void
    {
        // Um servidor SMTP que recusa a ligação: nenhum email sai.
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.port' => 1,
            'mail.mailers.smtp.timeout' => 2,
        ]);
        $teacher = $this->teacher();

        $this->actingAs($teacher)
            ->withSession(['verification_send_failed' => false])
            ->patch('/settings/profile', ['name' => 'Professora', 'email' => 'novo@example.test', 'current_password' => 'password'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('inertia.flash_data', fn (array $flash): bool => $flash['toast']['type'] === 'warning'
                && $flash['toast']['message'] === 'Perfil atualizado. Não foi possível enviar a ligação de confirmação agora; use «Enviar novamente».');

        // A alteração fica feita, e a página de verificação diz o mesmo.
        $this->assertSame('novo@example.test', $teacher->refresh()->email);
        $this->assertTrue(session('verification_send_failed'));
    }

    #[Test]
    public function an_earlier_failure_does_not_colour_a_later_successful_send(): void
    {
        Notification::fake();
        $teacher = $this->teacher();

        $this->actingAs($teacher)
            ->withSession(['verification_send_failed' => true])
            ->patch('/settings/profile', ['name' => 'Professora', 'email' => 'novo@example.test', 'current_password' => 'password'])
            ->assertSessionHas('inertia.flash_data', fn (array $flash): bool => $flash['toast']['message'] === 'Perfil atualizado. Enviámos uma ligação para confirmar o novo endereço.');
    }

    #[Test]
    public function changing_only_the_name_sends_no_verification_link(): void
    {
        Notification::fake();
        $teacher = $this->teacher();

        $this->actingAs($teacher)
            ->patch('/settings/profile', ['name' => 'Outro nome', 'email' => 'antigo@example.test'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('inertia.flash_data', fn (array $flash): bool => $flash['toast']['message'] === 'Perfil atualizado.');

        Notification::assertNothingSent();
        $this->assertNotNull($teacher->refresh()->email_verified_at);
    }

    #[Test]
    public function changing_only_the_name_asks_for_nothing_and_sends_nothing(): void
    {
        Mail::fake();
        $teacher = $this->teacher();

        $this->actingAs($teacher)
            ->patch('/settings/profile', ['name' => 'Outro nome', 'email' => 'antigo@example.test'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Outro nome', $teacher->refresh()->name);
        Mail::assertNothingSent();
    }

    #[Test]
    public function a_confirmation_from_fourteen_minutes_ago_is_enough(): void
    {
        Mail::fake();
        $teacher = $this->teacher();

        $this->actingAs($teacher)
            ->withSession(['auth.password_confirmed_at' => now()->subMinutes(14)->getTimestamp()])
            ->patch('/settings/profile', ['name' => 'Professora', 'email' => 'novo@example.test'])
            ->assertSessionHasNoErrors();

        $this->assertSame('novo@example.test', $teacher->refresh()->email);
        Mail::assertSent(AccountEmailChangedMail::class);
    }

    #[Test]
    public function a_confirmation_from_sixteen_minutes_ago_is_not_enough(): void
    {
        $teacher = $this->teacher();

        // Ainda dentro do prazo geral de `auth.password_timeout`, mas fora do prazo próprio da mudança de email.
        $this->assertGreaterThan(16 * 60, (int) config('auth.password_timeout'));

        $this->actingAs($teacher)
            ->withSession(['auth.password_confirmed_at' => now()->subMinutes(16)->getTimestamp()])
            ->patch('/settings/profile', ['name' => 'Professora', 'email' => 'novo@example.test'])
            ->assertSessionHasErrors('current_password');

        $this->assertSame('antigo@example.test', $teacher->refresh()->email);
    }

    #[Test]
    public function an_email_that_is_not_text_is_a_validation_error_not_a_failure(): void
    {
        $teacher = $this->teacher();

        $this->actingAs($teacher)
            ->patch('/settings/profile', ['name' => 'Professora', 'email' => ['novo@example.test']])
            ->assertSessionHasErrors('email');

        $this->assertSame('antigo@example.test', $teacher->refresh()->email);
    }

    #[Test]
    public function an_unverified_previous_address_is_not_written_to(): void
    {
        Mail::fake();
        $teacher = $this->teacher();
        $teacher->forceFill(['email_verified_at' => null])->save();

        $this->actingAs($teacher)
            ->patch('/settings/profile', ['name' => 'Professora', 'email' => 'novo@example.test', 'current_password' => 'password'])
            ->assertSessionHasNoErrors();

        $this->assertSame('novo@example.test', $teacher->refresh()->email);
        Mail::assertNothingSent();
    }

    #[Test]
    public function the_notice_link_comes_from_the_configured_address_not_from_the_request(): void
    {
        Mail::fake();
        config(['app.url' => 'https://lapispro.example']);
        $teacher = $this->teacher();

        $this->actingAs($teacher)
            ->withHeader('Host', 'anfitriao-falso.example')
            ->patch('http://anfitriao-falso.example/settings/profile', ['name' => 'Professora', 'email' => 'novo@example.test', 'current_password' => 'password'])
            ->assertSessionHasNoErrors();

        Mail::assertSent(AccountEmailChangedMail::class, function (AccountEmailChangedMail $mail): bool {
            $this->assertSame('https://lapispro.example/contacto', $mail->supportUrl);
            $this->assertStringNotContainsString('anfitriao-falso', $mail->render());

            return true;
        });
    }

    #[Test]
    public function confirming_the_password_has_its_own_limit(): void
    {
        $teacher = $this->teacher();
        $this->actingAs($teacher);

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $this->post('/user/confirm-password', ['password' => 'errada'])->assertSessionHasErrors('password');
        }

        $this->post('/user/confirm-password', ['password' => 'password'])->assertTooManyRequests();
        $this->assertFalse(session()->has('auth.password_confirmed_at'));

        // A confirmação por chave de acesso tem o limitador próprio do Fortify.
        $this->assertContains('throttle:passkeys', app('router')->getRoutes()->getByName('passkey.confirm')?->gatherMiddleware() ?? []);
    }

    #[Test]
    public function the_profile_page_says_when_a_password_is_needed_and_whether_there_is_a_passkey(): void
    {
        $teacher = $this->teacher();

        $this->actingAs($teacher)->get('/settings/profile')
            ->assertInertia(fn (Assert $page) => $page
                ->where('emailChangeNeedsPassword', true)
                ->where('hasPasskeys', false));

        DB::table('passkeys')->insert([
            'user_id' => $teacher->id,
            'name' => 'Chave de teste',
            'credential_id' => 'credencial-ficticia',
            'credential' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->withSession(['auth.password_confirmed_at' => now()->subMinutes(14)->getTimestamp()])->get('/settings/profile')
            ->assertInertia(fn (Assert $page) => $page
                ->where('emailChangeNeedsPassword', false)
                ->where('hasPasskeys', true));
    }

    #[Test]
    public function profile_updates_have_their_own_limit(): void
    {
        $teacher = $this->teacher();
        $this->actingAs($teacher);

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $this->patch('/settings/profile', ['name' => "Nome {$attempt}", 'email' => 'antigo@example.test'])
                ->assertRedirect('/settings/profile');
        }

        $this->patch('/settings/profile', ['name' => 'Nome 7', 'email' => 'antigo@example.test'])->assertTooManyRequests();

        // Outra rota com o mesmo limite de 6 por minuto não partilha o contador.
        $this->put('/settings/password', [
            'current_password' => 'password',
            'password' => 'NovaPalavra-Passe-2026!',
            'password_confirmation' => 'NovaPalavra-Passe-2026!',
        ])->assertSessionHasNoErrors();
    }
}
