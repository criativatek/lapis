<?php

namespace Tests\Feature\Settings;

use App\Models\ClassTeachingPeriod;
use App\Models\Organization;
use App\Models\SchoolClass;
use App\Models\User;
use App\Services\Audit\AuditLog;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileUpdateTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_page_is_displayed()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get(route('profile.edit'));

        $response->assertOk();
    }

    public function test_profile_information_can_be_updated()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => 'test@example.com',
                'current_password' => 'password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $user->refresh();

        $this->assertSame('Test User', $user->name);
        $this->assertSame('test@example.com', $user->email);
        $this->assertNull($user->email_verified_at);
    }

    public function test_email_verification_status_is_unchanged_when_the_email_address_is_unchanged()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Test User',
                'email' => $user->email,
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('profile.edit'));

        $this->assertNotNull($user->refresh()->email_verified_at);
    }

    public function test_user_can_delete_their_account()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->delete(route('profile.destroy'), [
                'password' => 'password',
            ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('home'));

        $this->assertGuest();
        $this->assertNull($user->fresh());
    }

    public function test_an_account_that_taught_in_an_institution_is_not_deleted_and_the_reason_is_clear()
    {
        $user = User::factory()->create();
        $institution = Organization::factory()->institutional()->withMember($user)->create();

        app(CurrentOrganization::class)->runFor($institution, function () use ($institution, $user): void {
            $class = SchoolClass::factory()->recycle($institution)->create(['status' => 'active']);
            $class->teachers()->attach($user, ['role' => 'co_teacher']);
            // Já saiu da turma: fica só o histórico, que é da instituição.
            $class->teachers()->detach($user);
        });

        $this->assertRefusesDeletion($user, 'Lecionou turmas de uma instituição');
        $this->assertSame(1, ClassTeachingPeriod::query()->where('user_id', $user->id)->count());
    }

    public function test_an_account_with_kept_records_is_refused_instead_of_failing()
    {
        $user = User::factory()->create();

        // O caso comum: qualquer ação registada na auditoria (RESTRICT) já impede a eliminação.
        app(CurrentOrganization::class)->runFor($user->personalOrganization(), fn () => app(AuditLog::class)
            ->record('class.created', $user->personalOrganization(), causer: $user));

        $this->assertRefusesDeletion($user, 'Esta conta tem registos que se conservam');
    }

    private function assertRefusesDeletion(User $user, string $reason): void
    {
        $this
            ->actingAs($user)
            ->from(route('profile.edit'))
            ->delete(route('profile.destroy'), ['password' => 'password'])
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasErrors('account');

        $this->assertStringContainsString($reason, session('errors')->first('account'));
        $this->assertStringContainsString('encerramento da conta', session('errors')->first('account'));
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->fresh());
        $this->assertNotNull($user->personalOrganization());
    }

    public function test_correct_password_must_be_provided_to_delete_account()
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->from(route('profile.edit'))
            ->delete(route('profile.destroy'), [
                'password' => 'wrong-password',
            ]);

        $response
            ->assertSessionHasErrors('password')
            ->assertRedirect(route('profile.edit'));

        $this->assertNotNull($user->fresh());
    }
}
