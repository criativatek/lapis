<?php

namespace Tests\Feature\TeachingLevels;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Organizations\CreatePersonalOrganization;
use App\Actions\Organizations\LeaveOrganization;
use App\Models\OrganizationType;
use App\Models\TeachingLevels;
use App\Models\User;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class FirstAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EntitlementsSeeder::class);
        $this->withoutVite();
    }

    private function selfService(bool $enabled): void
    {
        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => $enabled]);
    }

    private function register(string $email = 'nova@example.test'): User
    {
        $user = app(CreateNewUser::class)->create([
            'name' => 'Docente Fictícia',
            'email' => $email,
            'password' => 'Palavra-passe-Ficticia-2026',
            'password_confirmation' => 'Palavra-passe-Ficticia-2026',
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user->refresh();
    }

    public function test_with_the_key_off_a_new_account_goes_to_the_dashboard(): void
    {
        $this->selfService(false);
        $user = $this->register();

        $this->assertFalse($user->teaching_levels_prompt);
        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->actingAs($user)->get('/primeiro-acesso/niveis')->assertRedirect(route('dashboard'));

        // Ligar a chave depois não transforma uma conta antiga numa conta nova.
        $this->selfService(true);
        $this->actingAs($user)->get('/dashboard')->assertOk();
    }

    public function test_existing_users_never_see_the_question(): void
    {
        $this->selfService(true);
        $user = User::factory()->create();

        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->actingAs($user)->post('/primeiro-acesso/niveis', ['teaching_levels' => 'both'])->assertForbidden();
        $this->assertNull($user->refresh()->teaching_levels);
    }

    public function test_a_new_account_is_asked_once_with_nothing_chosen(): void
    {
        $this->selfService(true);
        $user = $this->register();

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('first-access.teaching-levels'));
        $this->actingAs($user)->get('/primeiro-acesso/niveis')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('auth/TeachingLevels')
                ->where('teachingLevels.preference', null));
        $this->actingAs($user)->post('/primeiro-acesso/niveis', [])->assertSessionHasErrors('teaching_levels');

        $this->actingAs($user)->post('/primeiro-acesso/niveis', ['teaching_levels' => 'school'])
            ->assertRedirect(route('dashboard'));
        $this->assertSame(TeachingLevels::School, $user->refresh()->teaching_levels);
        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->actingAs($user)->get('/primeiro-acesso/niveis')->assertRedirect(route('dashboard'));
    }

    public function test_decide_later_leads_to_school_and_leaves_the_preference_undefined(): void
    {
        $this->selfService(true);
        $user = $this->register();

        $this->actingAs($user)->post('/primeiro-acesso/niveis/depois')->assertRedirect(route('dashboard'));

        $this->assertNull($user->refresh()->teaching_levels);
        $this->actingAs($user)->get('/dashboard')->assertOk();
    }

    public function test_a_member_of_an_institution_is_not_asked(): void
    {
        $this->selfService(true);
        $owner = User::factory()->create();
        $institution = app(CreatePersonalOrganization::class)->create(User::factory()->create());
        $institution->forceFill(['type' => OrganizationType::Institutional, 'owner_id' => $owner->id])->save();
        $user = $this->register();
        $institution->members()->attach($user->id, ['joined_at' => now()]);

        $this->actingAs($user)->get('/dashboard')->assertOk();
    }

    public function test_leaving_an_institution_clears_the_pending_question(): void
    {
        $this->selfService(true);
        $owner = User::factory()->create();
        $institution = app(CreatePersonalOrganization::class)->create(User::factory()->create());
        $institution->forceFill(['type' => OrganizationType::Institutional, 'owner_id' => $owner->id])->save();
        $institution->members()->attach($owner->id, ['joined_at' => now()]);
        $user = $this->register();
        $institution->members()->attach($user->id, ['joined_at' => now()]);

        app(LeaveOrganization::class)->leave($institution, $user);

        $this->assertFalse($user->refresh()->teaching_levels_prompt);
        $this->actingAs($user)->get('/dashboard')->assertOk();
    }
}
