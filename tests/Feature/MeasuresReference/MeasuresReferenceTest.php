<?php

namespace Tests\Feature\MeasuresReference;

use App\Models\EvaluationAdaptationCode;
use App\Models\Organization;
use App\Models\SupportMeasureCode;
use App\Models\User;
use App\Support\Interventions\InterventionLegalFramework;
use App\Support\Interventions\LegalFrameworkResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * «Consultar medidas e adaptações» (0.299.0): o referencial das medidas e das adaptações, só para
 * ler, ao alcance do Plano Base — a rota vive fora de `module:accompaniment` e atrás de
 * `module:interventions`, que está em todos os planos. Sem aluno, sem formulários, sem catálogo
 * próprio: as listas são as que os formulários de medidas recebem.
 *
 * `travelTo` ANTES de criar dados: o referencial em vigor depende do dia.
 */
class MeasuresReferenceTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private const URL = '/medidas-e-adaptacoes';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function frameworkOf(Organization $organization): InterventionLegalFramework
    {
        return app(LegalFrameworkResolver::class)->for($organization, $organization->today());
    }

    #[Test]
    public function a_base_plan_teacher_without_the_accompaniment_module_reads_the_three_levels_and_the_adaptations(): void
    {
        $this->freezeToday('2026-12-17');
        $user = User::factory()->create();
        $organization = $user->personalOrganization();

        $this->actAs($user, $organization)->get('/acompanhamento')->assertForbidden();

        $framework = $this->frameworkOf($organization);

        $this->actAs($user, $organization)->get(self::URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('measures-reference/Index')
                ->has('levels', 3)
                ->where('levels.0.group', 'universal')
                ->where('levels.1.group', 'selective')
                ->where('levels.2.group', 'additional')
                ->has('levels.0.measures')
                ->has('levels.1.measures')
                ->has('levels.2.measures')
                ->has('adaptations')
                ->where('adaptations', fn ($adaptations) => collect($adaptations)->contains(fn ($row) => $row['group'] === 'assessment' && $row['short_citation'] !== null))
                ->where('legalFramework.code', $framework->code()));
    }

    #[Test]
    public function a_teacher_with_the_accompaniment_module_reads_it_too(): void
    {
        $this->freezeToday('2026-12-17');
        [$user, $organization] = $this->personalAccount();

        $this->actAs($user, $organization)->get(self::URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('measures-reference/Index')->has('levels', 3));
    }

    #[Test]
    public function an_anonymous_visitor_is_sent_to_login(): void
    {
        $this->get(self::URL)->assertRedirect('/login');
    }

    #[Test]
    public function it_is_read_only_and_carries_nothing_about_students(): void
    {
        $this->freezeToday('2026-12-17');
        $user = User::factory()->create();
        $organization = $user->personalOrganization();

        $this->actAs($user, $organization)->post(self::URL, [])->assertStatus(405);
        $this->actAs($user, $organization)->put(self::URL, [])->assertStatus(405);
        $this->actAs($user, $organization)->delete(self::URL)->assertStatus(405);

        $response = $this->actAs($user, $organization)->get(self::URL)->assertOk();
        $props = $response->viewData('page')['props'];

        foreach (['students', 'student', 'accompaniments', 'classes', 'interventions', 'enrollments'] as $key) {
            $this->assertArrayNotHasKey($key, $props);
        }

        $this->assertEqualsCanonicalizing(
            ['legalFramework', 'upcomingFramework', 'levels', 'adaptations'],
            array_values(array_intersect(array_keys($props), ['legalFramework', 'upcomingFramework', 'levels', 'adaptations', 'students', 'student', 'accompaniments', 'classes', 'interventions', 'enrollments'])),
        );
    }

    #[Test]
    public function the_items_are_the_ones_of_the_canonical_catalogue_not_a_copy(): void
    {
        $this->freezeToday('2026-12-17');
        $user = User::factory()->create();
        $organization = $user->personalOrganization();
        $framework = $this->frameworkOf($organization);

        $this->actAs($user, $organization)->get(self::URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('levels', fn ($levels) => json_decode(json_encode($levels), true) === $framework->supportMeasureLevels())
                ->where('adaptations', fn ($adaptations) => collect($adaptations)->pluck('value')->all()
                    === collect($framework->evaluationAdaptations())->pluck('value')->all())
                ->where('levels', fn ($levels) => collect($levels)->flatMap(fn ($level) => collect($level['measures'])->pluck('label'))
                    ->contains($framework->measureLabel(SupportMeasureCode::TutorialSupport)))
                ->where('adaptations', fn ($adaptations) => collect($adaptations)->pluck('label')
                    ->contains($framework->adaptationLabel(EvaluationAdaptationCode::ExtraTime))));
    }

    #[Test]
    public function it_shows_the_regime_in_force_today_and_announces_the_next_one(): void
    {
        $this->freezeToday('2026-12-17');
        $user = User::factory()->create();

        $this->actAs($user, $user->personalOrganization())->get(self::URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('legalFramework.valid_from', '2018-07-11')
                ->where('legalFramework.valid_until', '2026-12-31')
                ->where('legalFramework.sources.0.url', 'https://diariodarepublica.pt/dr/legislacao-consolidada/decreto-lei/2018-115654476')
                ->where('upcomingFramework.valid_from', '2027-01-01')
                ->where('upcomingFramework.sources.1.url', 'https://diariodarepublica.pt/dr/detalhe/decreto-lei/208-2026-1190370815'));
    }

    #[Test]
    public function it_links_to_the_official_practice_guide_and_its_institutional_page_without_a_copy(): void
    {
        foreach (['2026-12-17', '2027-01-05'] as $today) {
            $this->freezeToday($today);
            $user = User::factory()->create();

            $this->actAs($user, $user->personalOrganization())->get(self::URL)->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page
                    ->where('practiceGuide.publisher', 'EduQA, I. P.')
                    ->where('practiceGuide.document_url', 'https://eduqa.pt/wp-content/uploads/2026/12/Guia-de-Apoio-a-Pratica.pdf')
                    ->where('practiceGuide.page_url', 'https://eduqa.pt/revisao-do-regime-juridico-da-educacao-inclusiva-guia-de-apoio-a-pratica/'));
        }

        $this->assertFileDoesNotExist(public_path('Guia-de-Apoio-a-Pratica.pdf'), 'só ligações: nenhuma cópia do guia no Lapispro');
    }

    #[Test]
    public function from_2027_it_shows_the_new_regime_and_announces_nothing(): void
    {
        $this->freezeToday('2027-01-05');
        $user = User::factory()->create();

        $this->actAs($user, $user->personalOrganization())->get(self::URL)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('legalFramework.valid_from', '2027-01-01')
                ->where('legalFramework.valid_until', null)
                ->where('upcomingFramework', null));
    }

    #[Test]
    public function the_overview_of_the_area_links_to_the_consultation(): void
    {
        $this->freezeToday('2026-12-17');
        [$user, $organization] = $this->personalAccount();

        $this->actAs($user, $organization)->get('/acompanhamento')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('accompaniment/Overview')
                ->where('measuresReferenceHref', self::URL));
    }
}
