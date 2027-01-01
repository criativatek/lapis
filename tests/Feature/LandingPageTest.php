<?php

namespace Tests\Feature;

use App\Models\PlatformSetting;
use App\Models\User;
use App\Support\Seo\LandingSeo;
use App\Support\Seo\PublicPages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LandingPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_plans_page_shows_the_plans_that_actually_exist(): void
    {
        $this->get(route('marketing.plans'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('marketing/Plans')
                ->has('plans', 3)
                ->where('plans.0.key', 'base')
                ->where('plans.1.key', 'pro')
                ->where('plans.2.key', 'institutional')
            );
    }

    /**
     * Every ✓ in the comparison table is derived from these keys, so they are
     * the payload's whole job. A plan that sent display names instead would
     * render as missing capabilities it has the moment somebody renames a
     * module in the seeder.
     */
    public function test_each_plan_carries_the_entitlement_keys_the_comparison_reads(): void
    {
        $plans = $this->get(route('marketing.plans'))->viewData('page')['props']['plans'];

        $keys = array_column($plans, 'moduleKeys', 'key');

        // The three rows the table's Base / Pro / Institucional split hangs on.
        $this->assertContains('assessment_profiles', $keys['base']);
        $this->assertNotContains('advanced_analytics', $keys['base']);
        $this->assertContains('advanced_analytics', $keys['pro']);
        $this->assertNotContains('institution_admin', $keys['pro']);
        $this->assertContains('institution_admin', $keys['institutional']);

        // Each plan still contains everything the one below it does: the cards
        // say «tudo do Base, mais…», and that has to be true.
        $this->assertEmpty(array_diff($keys['base'], $keys['pro']));
        $this->assertEmpty(array_diff($keys['pro'], $keys['institutional']));
    }

    /**
     * The Base/Pro realignment, as the visitor's browser receives it.
     *
     * `commercial.test.ts` checks the copy against the seeder's source; this
     * checks that the seeder's source is what actually leaves the server for
     * the page that copy renders. Between the two there is the database and
     * the `plan_module` rows, which is exactly where a composition can drift
     * from the file that seeded it — a plan edited by hand in production, a
     * seeder never re-run after a deploy.
     *
     * Three cells of the Matriz Mestre, and the ones the realignment moved:
     * §2 gives the calendar to every plan and keeps only «Importação avançada
     * de calendário» in the paid ones, and §7 keeps «Restauro self-service»
     * paid while «Exportação dos próprios dados» — which has no key at all —
     * belongs to every plan.
     */
    public function test_the_payload_places_the_calendar_in_base_and_its_import_in_pro(): void
    {
        $plans = $this->get(route('marketing.plans'))->viewData('page')['props']['plans'];

        $keys = array_column($plans, 'moduleKeys', 'key');

        // A Base organization can open the year it defined…
        $this->assertContains('calendar', $keys['base']);

        // …and cannot read the school's .xlsx into it. Putting a backup back is
        // every plan's; the list of past exports stays Pro.
        $this->assertNotContains('calendar_import', $keys['base']);
        $this->assertContains('data_backup_restore', $keys['base']);
        $this->assertNotContains('data_backup_history', $keys['base']);
        $this->assertContains('calendar_import', $keys['pro']);
        $this->assertContains('data_backup_restore', $keys['pro']);
        $this->assertContains('data_backup_history', $keys['pro']);

        // Exporting is nobody's entitlement, in any plan: §20 makes
        // portability a property of the platform. A key appearing here would
        // mean the comparison table could start gating it.
        foreach ($keys as $planKeys) {
            $this->assertNotContains('data_export', $planKeys);
            $this->assertNotContains('gdpr_export', $planKeys);
        }
    }

    /**
     * «Falar connosco» must have somewhere to go. With no address configured
     * the page is told so and drops the button, rather than inventing one or
     * falling back to the system no-reply sender.
     */
    public function test_the_contact_address_comes_from_the_platform_settings(): void
    {
        $this->get(route('marketing.plans'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('contactEmail', null));

        PlatformSetting::current()->update(['contact_email' => 'geral@exemplo.pt']);

        $this->get(route('marketing.plans'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('contactEmail', 'geral@exemplo.pt'));
    }

    /**
     * Inertia SSR is off, so a crawler only ever sees what the Blade layout
     * writes. If these move back into the Vue <Head>, the page silently stops
     * being indexable and nothing else fails.
     */
    public function test_the_seo_tags_are_rendered_by_the_server(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('<meta name="description"', false)
            ->assertSee('<link rel="canonical" href="'.url('/').'"', false)
            ->assertSee('og:title', false)
            ->assertSee('application/ld+json', false);
    }

    /**
     * A ANÁLISE DA AVALIAÇÃO É PRO NO SERVIDOR, não só no texto. A secção «Pro
     * em destaque» e as cinco linhas da tabela dizem que a Análise é do Pro; o
     * que o garante é o middleware das rotas e a composição do plano.
     * `commercial.test.ts` prova que a tabela segue o seeder; isto prova que o
     * seeder é o que as rotas aplicam.
     */
    public function test_the_analysis_the_plans_page_sells_is_gated_by_the_pro_module(): void
    {
        foreach (['assessment-analysis.show', 'assessment-analysis.document', 'assessment-analysis.document.pdf'] as $name) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertContains('module:advanced_analytics', $route->gatherMiddleware(), $name);
        }

        $keys = array_column(
            $this->get(route('marketing.plans'))->viewData('page')['props']['plans'],
            'moduleKeys',
            'key',
        );

        $this->assertNotContains('advanced_analytics', $keys['base']);
        $this->assertContains('advanced_analytics', $keys['pro']);
        $this->assertContains('advanced_analytics', $keys['institutional']);
    }

    /**
     * What a crawler reads on /planos says the Pro compares and analyses, keeps
     * the price, and stays inside a snippet; the landing's machine-readable
     * feature list names the Análise. Neither says «IA» about it.
     */
    public function test_the_plans_page_and_the_landing_describe_the_analysis_to_crawlers(): void
    {
        $page = PublicPages::current('marketing/Plans', '/planos');

        $this->assertNotNull($page);
        $this->assertLessThanOrEqual(160, mb_strlen($page['description']));
        $this->assertStringContainsString('49,90 €', $page['description']);
        $this->assertStringContainsString('analisar a evolução', $page['description']);
        $this->assertStringNotContainsString('IA', $page['description']);

        $this->get('/planos')
            ->assertOk()
            ->assertSee('<meta name="description" content="'.htmlspecialchars($page['description']).'">', false)
            ->assertSee('<link rel="canonical" href="'.PublicPages::url('/planos').'">', false);

        $analysis = collect(LandingSeo::featureList())->first(fn (string $line): bool => str_starts_with($line, 'Análise da Avaliação'));

        $this->assertNotNull($analysis);
        $this->assertDoesNotMatchRegularExpression('/\bIA\b|diagnóstic|previs/iu', $analysis);

        // O preço do JSON-LD não mexeu.
        $this->assertSame('49.90', LandingSeo::offers()[1]['price']);
        $this->assertSame('0', LandingSeo::offers()[0]['price']);
    }

    /**
     * Nenhuma página pública declara hoje um FAQPage em JSON-LD. Se um dia
     * declarar, tem de conter a pergunta nova — uma lista estruturada que
     * ficasse atrás da lista visível era o desencontro que este teste evita.
     */
    public function test_any_faq_structured_data_carries_the_pro_assessment_question(): void
    {
        foreach (['/', '/planos'] as $path) {
            $html = $this->get($path)->assertOk()->getContent();

            if (str_contains($html, 'FAQPage')) {
                $this->assertStringContainsString('O que acrescenta o Pro na avaliação?', $html, $path);
            } else {
                $this->assertStringNotContainsString('"@type":"Question"', $html, $path);
            }
        }
    }

    /**
     * §32: a signed-in visitor sees the landing page, not a redirect. The page
     * swaps its buttons instead — a redirect here is how you get a loop with a
     * dashboard that redirects guests back to the landing.
     */
    public function test_a_signed_in_visitor_still_gets_the_landing_page(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Welcome'));
    }
}
