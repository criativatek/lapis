<?php

namespace Tests\Feature\HigherEducation;

use App\Actions\Entitlements\GrantCapabilitiesDirectly;
use App\Models\Organization;
use App\Models\User;
use App\Support\Entitlements\Entitlements;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\Feature\HigherEducation\Concerns\AcceptsHigherEducationConditions;
use Tests\TestCase;

/**
 * «Novo ano letivo» abre com valores sugeridos: o ano em curso (o mesmo corte do ano da escola) e a
 * instituição do ano mais recente. Só sugestões: nada se cria sem a docente confirmar.
 */
class HigherEducationYearSuggestionTest extends TestCase
{
    use AcceptsHigherEducationConditions;
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private User $teacher;

    private Organization $organization;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(EntitlementsSeeder::class);
        $this->withoutVite();
    }

    /** Entra no superior numa data: a concessão e a aceitação nascem nesse dia. */
    private function enterOn(string $moment): void
    {
        $this->travelTo($moment);
        [$this->teacher, $this->organization] = $this->personalAccount('Docente Fictícia Sugestão');
        $admin = User::factory()->create();
        $admin->forceFill(['is_platform_admin' => true])->save();
        app(GrantCapabilitiesDirectly::class)->handle($this->organization, $admin, ['higher_education'], 90, 'Piloto fictício');
        app(Entitlements::class)->flush();
        $this->acceptHigherEducationConditions($this->organization);
        $this->actAs($this->teacher, $this->organization);
    }

    #[Test]
    public function in_december_the_first_year_suggested_is_the_one_in_course(): void
    {
        $this->enterOn('2026-12-30 10:00:00');

        $this->get('/superior')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('higher-education/Index')
            ->where('years', [])
            ->where('yearSuggestion', ['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31', 'institution_name' => null]));
    }

    #[Test]
    public function from_july_on_the_suggestion_is_the_year_that_starts_in_september(): void
    {
        $this->enterOn('2027-07-01 10:00:00');

        $this->get('/superior')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('yearSuggestion.label', '2027/2028')
            ->where('yearSuggestion.starts_on', '2027-09-01'));
    }

    #[Test]
    public function once_the_year_in_course_exists_for_that_institution_there_is_no_suggestion(): void
    {
        $this->enterOn('2026-12-30 10:00:00');
        $this->post('/superior/anos', ['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31', 'institution_name' => 'Instituição Fictícia'])
            ->assertSessionHasNoErrors();

        // Nunca um ano que não é o em curso.
        $this->get('/superior')->assertInertia(fn (AssertableInertia $page) => $page->where('yearSuggestion', null));
    }

    #[Test]
    public function after_an_earlier_year_the_suggestion_is_the_year_in_course_at_the_same_institution(): void
    {
        $this->enterOn('2026-12-30 10:00:00');
        $this->post('/superior/anos', ['label' => '2025/2026', 'starts_on' => '2025-09-01', 'ends_on' => '2026-08-31', 'institution_name' => 'Instituição Fictícia'])
            ->assertSessionHasNoErrors();

        $this->get('/superior')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('yearSuggestion', ['label' => '2026/2027', 'starts_on' => '2026-09-01', 'ends_on' => '2027-08-31', 'institution_name' => 'Instituição Fictícia']));
    }

    #[Test]
    public function the_year_in_course_at_another_institution_does_not_block_the_suggestion(): void
    {
        $this->enterOn('2026-12-30 10:00:00');
        // A mesma designação noutra instituição, mais antiga na lista (início anterior).
        $this->post('/superior/anos', ['label' => '2026/2027', 'starts_on' => '2026-08-01', 'ends_on' => '2027-07-31', 'institution_name' => 'Outra Instituição Fictícia'])
            ->assertSessionHasNoErrors();
        $this->post('/superior/anos', ['label' => '2025/2026 B', 'starts_on' => '2026-08-15', 'ends_on' => '2026-08-31', 'institution_name' => 'Instituição Fictícia'])
            ->assertSessionHasNoErrors();

        // O ano mais recente é da «Instituição Fictícia»: lá, o ano em curso ainda não existe.
        $this->get('/superior')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('yearSuggestion.label', '2026/2027')
            ->where('yearSuggestion.institution_name', 'Instituição Fictícia'));
    }
}
