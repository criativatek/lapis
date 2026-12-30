<?php

namespace Tests\Feature\Settings;

use App\Mail\AccountEmailChangedMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Mudar o email da conta pede a palavra-passe atual (ou uma confirmação
 * recente, que também se faz com uma chave de acesso) e avisa o endereço
 * anterior. Mudar só o nome não pede nada.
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
    public function a_recent_confirmation_with_a_passkey_or_the_password_is_enough(): void
    {
        Mail::fake();
        $teacher = $this->teacher();

        $this->actingAs($teacher)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->patch('/settings/profile', ['name' => 'Professora', 'email' => 'novo@example.test'])
            ->assertSessionHasNoErrors();

        $this->assertSame('novo@example.test', $teacher->refresh()->email);
        Mail::assertSent(AccountEmailChangedMail::class);
    }

    #[Test]
    public function an_expired_confirmation_is_not_enough(): void
    {
        $teacher = $this->teacher();

        $this->actingAs($teacher)
            ->withSession(['auth.password_confirmed_at' => time() - (int) config('auth.password_timeout') - 1])
            ->patch('/settings/profile', ['name' => 'Professora', 'email' => 'novo@example.test'])
            ->assertSessionHasErrors('current_password');

        $this->assertSame('antigo@example.test', $teacher->refresh()->email);
    }

    #[Test]
    public function the_confirmation_route_asks_for_the_identity_and_returns_to_the_profile(): void
    {
        $teacher = $this->teacher();

        $this->actingAs($teacher)->get('/settings/profile/confirm')->assertRedirect('/user/confirm-password');

        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get('/settings/profile/confirm')
            ->assertRedirect('/settings/profile');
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

        $this->withSession(['auth.password_confirmed_at' => time()])->get('/settings/profile')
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
