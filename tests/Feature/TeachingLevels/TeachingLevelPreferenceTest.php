<?php

namespace Tests\Feature\TeachingLevels;

use App\Models\TeachingLevels;
use App\Models\User;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class TeachingLevelPreferenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EntitlementsSeeder::class);
    }

    private function teacher(): User
    {
        return User::factory()->create();
    }

    public function test_with_the_key_off_the_page_and_the_shared_props_are_as_before(): void
    {
        config(['lapis.higher_education.self_service_enabled' => false]);
        $teacher = $this->teacher();

        $this->actingAs($teacher)->get('/settings/education-levels')->assertForbidden();
        $this->actingAs($teacher)->put('/settings/education-levels', ['teaching_levels' => 'both'])->assertNotFound();
        $this->actingAs($teacher)->get('/settings/profile')
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('teachingLevels'));
        $this->assertNull($teacher->refresh()->teaching_levels);
    }

    public function test_with_the_key_on_everybody_reaches_the_page_and_may_change_the_choice(): void
    {
        config(['lapis.higher_education.self_service_enabled' => true]);
        $teacher = $this->teacher();

        $this->actingAs($teacher)->get('/settings/education-levels')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('settings/EducationLevels')
                ->where('teachingLevels.preference', null));

        foreach (TeachingLevels::cases() as $level) {
            $this->actingAs($teacher)->put('/settings/education-levels', ['teaching_levels' => $level->value])
                ->assertRedirect(route('settings.education-levels'));
            $this->assertSame($level, $teacher->refresh()->teaching_levels);
        }
    }

    public function test_only_the_three_values_are_accepted_and_nobody_elses_account_changes(): void
    {
        config(['lapis.higher_education.self_service_enabled' => true]);
        $teacher = $this->teacher();
        $other = $this->teacher();

        $this->actingAs($teacher)->put('/settings/education-levels', ['teaching_levels' => 'primary'])
            ->assertSessionHasErrors('teaching_levels');
        $this->actingAs($teacher)->put('/settings/education-levels', [])
            ->assertSessionHasErrors('teaching_levels');
        $this->actingAs($teacher)->put('/settings/education-levels', ['teaching_levels' => 'higher', 'user_id' => $other->id]);

        $this->assertNull($other->refresh()->teaching_levels);
    }
}
