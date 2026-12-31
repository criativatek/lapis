<?php

namespace Tests\Feature\TeachingLevels;

use App\Models\DataExport;
use App\Models\TeachingLevels;
use App\Models\User;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;
use ZipArchive;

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
        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => false]);
        $teacher = $this->teacher();

        $this->actingAs($teacher)->get('/settings/education-levels')->assertForbidden();
        $this->actingAs($teacher)->put('/settings/education-levels', ['teaching_levels' => 'both'])->assertNotFound();
        $this->actingAs($teacher)->get('/settings/profile')
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('teachingLevels'));
        $this->assertNull($teacher->refresh()->teaching_levels);
    }

    public function test_with_the_key_on_everybody_reaches_the_page_and_may_change_the_choice(): void
    {
        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => true]);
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
        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => true]);
        $teacher = $this->teacher();
        $other = $this->teacher();

        $this->actingAs($teacher)->put('/settings/education-levels', ['teaching_levels' => 'primary'])
            ->assertSessionHasErrors('teaching_levels');
        $this->actingAs($teacher)->put('/settings/education-levels', [])
            ->assertSessionHasErrors('teaching_levels');
        $this->actingAs($teacher)->put('/settings/education-levels', ['teaching_levels' => 'higher', 'user_id' => $other->id]);

        $this->assertNull($other->refresh()->teaching_levels);
    }

    public function test_the_preference_does_not_travel_with_the_authenticated_user(): void
    {
        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => false]);
        $teacher = $this->teacher();
        $teacher->forceFill(['teaching_levels' => TeachingLevels::Both])->save();

        $this->actingAs($teacher)->get('/settings/profile')
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('auth.user.teaching_levels'));
    }

    public function test_during_technical_access_the_page_is_read_only(): void
    {
        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => true]);
        $teacher = $this->teacher();
        $session = ['impersonator_id' => $this->teacher()->id];

        $this->actingAs($teacher)->withSession($session)->get('/settings/education-levels')
            ->assertInertia(fn (AssertableInertia $page) => $page->where('readOnly', true));
        $this->actingAs($teacher)->withSession($session)->put('/settings/education-levels', ['teaching_levels' => 'both'])
            ->assertForbidden();
        $this->assertNull($teacher->refresh()->teaching_levels);
    }

    public function test_the_personal_data_export_says_the_preference(): void
    {
        Storage::fake('local');
        $teacher = $this->teacher();
        $teacher->forceFill(['teaching_levels' => TeachingLevels::Both])->save();

        $this->actingAs($teacher)->withSession(['organization_id' => $teacher->personalOrganization()->id])
            ->post('/data-exports')->assertSessionHasNoErrors();

        $export = DataExport::query()->withoutGlobalScope('organization')->sole();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path((string) $export->disk_path)) === true);
        $workbook = tempnam(sys_get_temp_dir(), 'levels');
        file_put_contents($workbook, (string) $zip->getFromName('Exportacao-Lapispro.xlsx'));
        $rows = IOFactory::createReader('Xlsx')->load($workbook)->getSheetByName('Resumo')?->toArray() ?? [];
        @unlink($workbook);

        $this->assertContains(['Níveis em que leciono', 'Ambos'], array_map(fn (array $row): array => array_slice($row, 0, 2), $rows));
    }
}
