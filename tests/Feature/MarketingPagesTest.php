<?php

namespace Tests\Feature;

use App\Support\Seo\PublicPages;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The marketing site is a set of public pages declared in PublicPages. This
 * asserts that every page declared there actually answers, canonicalises to
 * itself, fits a search result, and is listed for crawlers — so adding a
 * page to the list without a route, or a route without the list, fails here.
 */
class MarketingPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['lapis.public_url' => 'https://lapispro.com']);
        $this->seed(EntitlementsSeeder::class);
    }

    /** @return array<string, array{string}> */
    public static function publicPaths(): array
    {
        $cases = [];

        foreach (PublicPages::all() as $page) {
            $cases[$page['path']] = [$page['path']];
        }

        return $cases;
    }

    #[DataProvider('publicPaths')]
    #[Test]
    public function every_declared_public_page_answers_without_an_account(string $path): void
    {
        $this->get($path)->assertOk();
    }

    #[DataProvider('publicPaths')]
    #[Test]
    public function every_public_page_is_indexable_and_canonical_to_itself(string $path): void
    {
        $response = $this->get($path)->assertOk();

        $response->assertSee('<link rel="canonical" href="'.PublicPages::url($path).'">', false);
        $response->assertSee('name="robots" content="index, follow', false);
        $response->assertSee('property="og:image"', false);
        $response->assertSee('data-theme-lock="light"', false);
    }

    #[Test]
    public function titles_and_descriptions_fit_a_search_result(): void
    {
        $suppliedGuideDescriptionLengths = [
            '/recursos/avaliacao-em-falta-nao-e-zero' => 162,
            '/recursos/grelha-de-avaliacao-por-dominios' => 164,
        ];

        foreach (PublicPages::all() as $page) {
            $this->assertLessThanOrEqual(60, mb_strlen($page['title']), $page['path'].' title');

            if (isset($suppliedGuideDescriptionLengths[$page['path']])) {
                // These two supplied descriptions exceed the requested SEO
                // ceiling. Keep the approved copy exact rather than silently
                // rewriting it; this assertion makes the exception visible.
                $this->assertSame($suppliedGuideDescriptionLengths[$page['path']], mb_strlen($page['description']), $page['path'].' supplied description');
            } else {
                $this->assertLessThanOrEqual(160, mb_strlen($page['description']), $page['path'].' description');
            }

            if (! str_starts_with($page['path'], '/recursos/') || str_contains($page['title'], 'Lapispro')) {
                $this->assertStringContainsString('Lapispro', $page['title'], $page['path'].' title names the brand');
            }
        }
    }

    #[Test]
    public function each_page_renders_its_own_title(): void
    {
        foreach (PublicPages::all() as $page) {
            $this->get($page['path'])->assertSee('<title>'.htmlspecialchars($page['title']).'</title>', false);
        }
    }

    /**
     * With SSR on, the Vue <Head> title replaces the blade <title> in the
     * served HTML, so the prop the page reads must be the declared title.
     */
    #[Test]
    public function the_marketing_pages_pass_the_declared_title_to_their_head(): void
    {
        foreach (PublicPages::all() as $page) {
            if (! str_starts_with($page['component'], 'marketing/')) {
                continue;
            }

            $this->get($page['path'])->assertInertia(fn ($inertia) => $inertia
                ->component($page['component'])
                ->where('seoTitle', $page['title']));
        }
    }

    #[DataProvider('publicPaths')]
    #[Test]
    public function every_public_page_carries_valid_structured_data(string $path): void
    {
        $html = $this->get($path)->assertOk()->getContent();

        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

        $this->assertNotEmpty($matches[1], $path.' has JSON-LD');

        foreach ($matches[1] as $json) {
            $decoded = json_decode(trim($json), true);
            $this->assertIsArray($decoded, $path.' JSON-LD parses');
            $this->assertArrayHasKey('@type', $decoded);
        }

        if ($path === '/sobre') {
            $this->assertStringContainsString('"@type":"Organization"', $html);
            $this->assertStringNotContainsString('aggregateRating', $html);
        }
    }

    #[Test]
    public function the_sitemap_and_robots_list_every_public_page(): void
    {
        $sitemap = $this->get('/sitemap.xml')->assertOk();
        $robots = $this->get('/robots.txt')->assertOk();

        foreach (PublicPages::all() as $page) {
            $sitemap->assertSee('<loc>'.PublicPages::url($page['path']).'</loc>', false);

            if ($page['path'] !== '/') {
                $robots->assertSee('Allow: '.$page['path'], false);
            }
        }
    }

    #[Test]
    public function the_sitemap_dates_only_the_pages_somebody_dated(): void
    {
        $paths = array_column(PublicPages::all(), 'path');

        foreach (PublicPages::UPDATED as $path => $date) {
            $this->assertContains($path, $paths);
            $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', $date);
        }

        $sitemap = simplexml_load_string((string) $this->get('/sitemap.xml')->assertOk()->getContent());
        $this->assertNotFalse($sitemap);
        $dated = [];

        foreach ($sitemap->url as $url) {
            if ((string) $url->lastmod !== '') {
                $dated[(string) $url->loc] = (string) $url->lastmod;
            }
        }

        $expected = [];

        foreach (PublicPages::UPDATED as $path => $date) {
            $expected[PublicPages::url($path)] = $date;
        }

        $this->assertEquals($expected, $dated);
    }

    #[Test]
    public function an_unknown_feature_is_a_404_not_a_page(): void
    {
        $this->get('/funcionalidades/inventada')->assertNotFound();
    }

    #[Test]
    public function resources_and_all_three_guides_are_public_and_use_their_declared_components(): void
    {
        $this->get('/recursos')->assertOk()->assertInertia(fn ($page) => $page
            ->component('marketing/Resources')
            ->where('seoTitle', 'Recursos e guias para professores | Lapispro'));

        foreach (PublicPages::GUIDE_SLUGS as $slug) {
            $this->get('/recursos/'.$slug)->assertOk()->assertInertia(fn ($page) => $page
                ->component('marketing/Guide')
                ->where('slug', $slug));
        }
    }

    #[Test]
    public function every_guide_has_article_and_three_level_breadcrumb_structured_data(): void
    {
        foreach (PublicPages::GUIDE_SLUGS as $slug) {
            $html = $this->get('/recursos/'.$slug)->assertOk()->getContent();

            $this->assertStringContainsString('"@type":"Article"', $html);
            $this->assertStringContainsString('"datePublished":"2026-12-16"', $html);
            $this->assertStringContainsString('"dateModified":"2026-12-16"', $html);
            $this->assertStringContainsString('"author":{"@type":"Organization","name":"Lapispro"', $html);
            $this->assertStringContainsString('"publisher":{"@type":"Organization","name":"Lapispro"', $html);
            $this->assertSame(3, substr_count($html, '"@type":"ListItem"'));
        }
    }

    #[Test]
    public function the_resources_index_lists_all_three_guides_in_structured_data(): void
    {
        $html = $this->get('/recursos')->assertOk()->getContent();

        $this->assertStringContainsString('"@type":"ItemList"', $html);
        // 3 in the ItemList, plus the two breadcrumb items.
        $this->assertSame(3 + 2, substr_count($html, '"@type":"ListItem"'));
        $this->assertSame(PublicPages::GUIDE_SLUGS, array_keys(PublicPages::GUIDE_NAMES));
    }

    #[Test]
    public function an_unknown_guide_is_a_404_not_a_page(): void
    {
        $this->get('/recursos/inventado')->assertNotFound();
    }

    #[Test]
    public function the_feature_index_lists_all_eight_features_in_structured_data(): void
    {
        $html = $this->get('/funcionalidades')->assertOk()->getContent();

        $this->assertStringContainsString('"@type":"ItemList"', $html);
        // 8 in the ItemList, plus the two crumbs of the breadcrumb (Lapispro › Funcionalidades).
        $this->assertSame(8 + 2, substr_count($html, '"@type":"ListItem"'));
        $this->assertSame(PublicPages::FEATURE_SLUGS, array_keys(PublicPages::FEATURE_NAMES));
    }

    #[Test]
    public function the_new_pages_use_their_declared_components_and_titles(): void
    {
        $this->get('/funcionalidades')->assertInertia(fn ($page) => $page
            ->component('marketing/Features')
            ->where('seoTitle', 'Funcionalidades para professores | Lapispro'));

        foreach (['educacao-especial-e-inclusao', 'colaboracao', 'importar-e-exportar'] as $slug) {
            $this->get('/funcionalidades/'.$slug)->assertInertia(fn ($page) => $page
                ->component('marketing/Feature')
                ->where('slug', $slug));
        }
    }

    #[Test]
    public function the_plans_page_carries_the_plan_cards(): void
    {
        $this->get('/planos')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('marketing/Plans')
                ->has('plans', 3));
    }

    /**
     * THE FIRST SCREEN MAY NOT OUTLIVE THE PROMOTION. The badge, the Fundador
     * band and the FAQ answer are gated on FounderAvailability::isOpen(); the
     * hero of /planos was not, so once the seats or the deadline ran out the
     * page still opened by offering 29,90 € to somebody who could no longer
     * have it. The server side of that gate is asserted here (the copy itself
     * is asserted in resources/js/components/landing/commercial.test.ts);
     * closed by the deadline, which needs no seats sold.
     */
    #[Test]
    public function the_plans_page_tells_the_client_when_the_founder_condition_has_closed(): void
    {
        $this->get('/planos')->assertOk()
            ->assertInertia(fn ($page) => $page->where('offer.founder.open', true));

        config(['billing.founder.deadline' => '2020-01-01']);

        $this->get('/planos')->assertOk()
            ->assertInertia(fn ($page) => $page->where('offer.founder.open', false));
    }

    #[Test]
    public function the_about_page_names_the_same_entity_as_the_legal_pages(): void
    {
        config([
            'lapis.legal.controller_name' => 'Entidade Exemplo, Lda.',
            'lapis.legal.controller_vat' => '999999990',
            'lapis.legal.controller_address' => 'Rua Exemplo 1, Leiria',
            'lapis.legal.privacy_email' => 'privacidade@exemplo.pt',
        ]);

        $this->get('/sobre')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('marketing/About')
                ->where('entity.name', 'Entidade Exemplo, Lda.')
                ->where('entity.privacyEmail', 'privacidade@exemplo.pt'));
    }
}
