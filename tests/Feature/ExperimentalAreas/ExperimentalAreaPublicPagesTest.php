<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Models\User;
use App\Support\ExperimentalAreas\PublicExperimentalAreas;
use App\Support\Help\HelpCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A Educação Especial e Inclusão no site público (página inicial, /funcionalidades, /planos), o
 * botão que leva à área e o artigo do Centro de Ajuda — TUDO DEPENDENTE do estado da área.
 *
 * DESLIGADA, NADA MUDA: as páginas não recebem nenhuma chave nova, o botão não existe (404) e o
 * artigo não se lista nem se abre. As datas destes testes são FICTÍCIAS (2031): a data real vem
 * sempre da configuração, e um texto que a tivesse escrita falharia aqui.
 *
 * O ECRÃ DO PEDIDO DE ACESSO é de outra frente e é condição para a área abrir: aqui regista-se só o
 * nome da rota (`registerRequestScreen`). Sem ela, a área conta como fechada — ver
 * `ExperimentalAreaNeedsRequestScreenTest`.
 */
class ExperimentalAreaPublicPagesTest extends TestCase
{
    use RefreshDatabase;

    private const ARTICLE = 'accompaniment.experimentation';

    /** O último parágrafo de «Planos, Membro Fundador e renovação» com as duas áreas fechadas. */
    private const CLOSED_PLANS_PARAGRAPH = 'Educação Especial e Inclusão e Ensino Superior estão em fase experimental: não vêm incluídos automaticamente em nenhum plano e o acesso é ativado caso a caso. Para saber como ter acesso, fale connosco através do Suporte.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2030-11-20 10:00:00', 'Europe/Lisbon'));
        self::registerRequestScreen();
        $this->configureArea('off', null);
        config([
            'lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => false,
            'lapis.higher_education.experimental_until' => null,
            // A versão da Política que descreve a área, já em vigor: sem ela a área está fechada em
            // todas as superfícies (ver `ExperimentalAreaLegalDateTest`).
            'lapis.legal.special_education_effective_from' => '2027-01-04',
        ]);
    }

    /**
     * O ecrã do pedido de acesso, simulado só pelo nome e pelo endereço da rota. Retira primeiro
     * qualquer rota com esse nome (a real, quando estiver na árvore): com duas, a pesquisa pelo nome
     * ficaria com a primeira e o teste dependeria da `main`.
     */
    public static function registerRequestScreen(): void
    {
        self::withoutRequestScreen();
        Route::middleware('web')->get('pedido-de-acesso/{area}', fn () => 'pedido')->name(PublicExperimentalAreas::REQUEST_SCREEN_ROUTE);
        Route::getRoutes()->refreshNameLookups();
    }

    /** A coleção de rotas da aplicação, menos a do ecrã do pedido de acesso. */
    public static function withoutRequestScreen(): void
    {
        $routes = new RouteCollection;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ($route->getName() !== PublicExperimentalAreas::REQUEST_SCREEN_ROUTE) {
                $routes->add($route);
            }
        }

        Route::setRoutes($routes);
        Route::getRoutes()->refreshNameLookups();
        Route::getRoutes()->refreshActionLookups();
    }

    private function configureArea(string $activation, ?string $until): void
    {
        config([
            'lapis.experimental_areas.accompaniment.activation' => $activation,
            'lapis.experimental_areas.accompaniment.until' => $until,
        ]);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function publicPages(): array
    {
        return [
            'página inicial' => ['/', 'Welcome'],
            'funcionalidades' => ['/funcionalidades', 'marketing/Features'],
            'planos' => ['/planos', 'marketing/Plans'],
            'página da área' => ['/funcionalidades/educacao-especial-e-inclusao', 'marketing/Feature'],
        ];
    }

    #[Test]
    #[DataProvider('publicPages')]
    public function with_the_area_off_the_public_pages_get_no_new_prop(string $path, string $component): void
    {
        $this->get($path)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component($component)->missing('experimentalAreas'));
    }

    #[Test]
    #[DataProvider('publicPages')]
    public function an_activation_without_a_date_or_with_a_past_date_shows_nothing(string $path, string $component): void
    {
        foreach ([null, '2030-11-19', 'amanhã'] as $until) {
            $this->configureArea('request', $until);

            $this->get($path)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component($component)->missing('experimentalAreas'));
        }
    }

    #[Test]
    #[DataProvider('publicPages')]
    public function in_request_mode_the_pages_carry_the_area_with_its_date_as_dd_mm_yyyy(string $path, string $component): void
    {
        $this->configureArea('request', '2031-03-07');

        $this->get($path)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component($component)
                ->where('experimentalAreas.accompaniment.activation', 'request')
                ->where('experimentalAreas.accompaniment.until', '07/03/2031')
                ->where('experimentalAreas.accompaniment.href', '/experimentar/educacao-especial-e-inclusao')
                ->where('experimentalAreas.higherEducation', null)
                ->where('experimentalAreas.jointUntil', null));
    }

    /**
     * Em `self_service` a área está aberta ao público como em `request`, com o modo na prop: o botão
     * diz «Ativar o acesso experimental», o artigo da Ajuda explica a ativação (sem «o acesso é ativado
     * pela plataforma depois do pedido») e o botão do site leva ao mesmo ecrã.
     */
    #[Test]
    #[DataProvider('publicPages')]
    public function self_service_opens_the_area_to_the_public_with_its_mode(string $path, string $component): void
    {
        $this->configureArea('self_service', '2031-08-31');

        $this->get($path)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component($component)
                ->where('experimentalAreas.accompaniment.activation', 'self_service')
                ->where('experimentalAreas.accompaniment.until', '31/08/2031'));
        $this->get('/experimentar/educacao-especial-e-inclusao')->assertRedirect(route('register'));

        $article = (new HelpCenter)->find(self::ARTICLE);
        $this->assertNotNull($article);
        $text = implode("\n", $article->content);
        $this->assertStringContainsString('COMO ATIVAR. Escolha «Ativar o acesso experimental»', $text);
        $this->assertStringContainsString('a área fica disponível de imediato', $text);
        $this->assertStringNotContainsString('O acesso é ativado pela plataforma depois do pedido', $text);
        $this->assertSame('Ativar o acesso experimental', $article->action['label'] ?? null);
        $this->assertStringContainsString('escolha «Ativar o acesso experimental»', implode("\n", (new HelpCenter)->find('account.plans')->content ?? []));
    }

    #[Test]
    public function only_the_area_feature_page_carries_it(): void
    {
        $this->configureArea('request', '2031-03-07');

        $this->get('/funcionalidades/avaliacao')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->missing('experimentalAreas'));
    }

    #[Test]
    public function the_last_day_counts_until_the_end_of_the_day_in_lisbon(): void
    {
        $this->configureArea('request', '2031-03-07');

        $this->travelTo(Carbon::parse('2031-03-07 23:59:00', 'Europe/Lisbon'));
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('experimentalAreas.accompaniment.until', '07/03/2031'));

        $this->travelTo(Carbon::parse('2031-03-08 00:00:01', 'Europe/Lisbon'));
        $this->get('/')->assertInertia(fn (Assert $page) => $page->missing('experimentalAreas'));
        $this->get('/experimentar/educacao-especial-e-inclusao')->assertNotFound();
    }

    #[Test]
    public function the_special_education_date_is_dd_mm_yyyy_in_lisbon(): void
    {
        $this->assertSame('01/01/2032', PublicExperimentalAreas::date(Carbon::parse('2032-01-01 23:59:59', 'Europe/Lisbon')->toImmutable()));
        // Um instante em UTC que já é o dia seguinte em Lisboa (verão: UTC+1).
        $this->assertSame('01/07/2031', PublicExperimentalAreas::date(Carbon::parse('2031-06-30 23:30:00', 'UTC')->toImmutable()));
    }

    #[Test]
    public function the_higher_education_date_is_still_written_in_full_in_portuguese(): void
    {
        $this->assertSame('1 de janeiro de 2032', PublicExperimentalAreas::longDate(Carbon::parse('2032-01-01 23:59:59', 'Europe/Lisbon')->toImmutable()));
        // Um instante em UTC que já é o dia seguinte em Lisboa (verão: UTC+1).
        $this->assertSame('1 de julho de 2031', PublicExperimentalAreas::longDate(Carbon::parse('2031-06-30 23:30:00', 'UTC')->toImmutable()));
    }

    #[Test]
    public function the_joint_block_needs_both_areas_open_to_the_public_with_the_same_date(): void
    {
        $this->configureArea('request', '2031-08-31');

        // O Superior só por concessão (sem ativação autónoma) não se anuncia como aberto.
        config(['lapis.higher_education.experimental_until' => '2031-08-31']);
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('experimentalAreas.higherEducation', null)
            ->where('experimentalAreas.jointUntil', null));

        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => true]);
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('experimentalAreas.higherEducation.until', '31/08/2031')
            ->where('experimentalAreas.higherEducation.href', '/ensino-superior/ativar')
            ->where('experimentalAreas.jointUntil', '31/08/2031'));

        // Datas diferentes: uma frase com uma só data não fala das duas.
        config(['lapis.higher_education.experimental_until' => '2031-07-31']);
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('experimentalAreas.higherEducation.until', '31/07/2031')
            ->where('experimentalAreas.jointUntil', null));

        // O Superior aberto não faz aparecer nada com a Educação Especial desligada.
        $this->configureArea('off', '2031-08-31');
        config(['lapis.higher_education.experimental_until' => '2031-08-31']);
        $this->get('/')->assertInertia(fn (Assert $page) => $page->missing('experimentalAreas'));
    }

    #[Test]
    public function the_button_does_not_exist_with_the_area_off(): void
    {
        $this->get('/experimentar/educacao-especial-e-inclusao')->assertNotFound();

        $this->configureArea('request', null);
        $this->get('/experimentar/educacao-especial-e-inclusao')->assertNotFound();
    }

    #[Test]
    public function a_guest_goes_to_create_an_account_and_comes_back_to_the_area(): void
    {
        $this->configureArea('request', '2031-03-07');

        $this->get('/experimentar/educacao-especial-e-inclusao')
            ->assertRedirect(route('register'))
            ->assertSessionHas('url.intended', url('/experimentar/educacao-especial-e-inclusao'));
    }

    #[Test]
    public function a_signed_in_teacher_goes_to_the_request_screen(): void
    {
        $this->configureArea('request', '2031-03-07');

        $this->actingAs(User::factory()->create())
            ->get('/experimentar/educacao-especial-e-inclusao')
            ->assertRedirect(route(PublicExperimentalAreas::REQUEST_SCREEN_ROUTE, ['area' => 'educacao-especial'], false))
            ->assertRedirect('/pedido-de-acesso/educacao-especial');
    }

    /**
     * Com as DUAS áreas fechadas — o Superior sem ativação autónoma, mesmo com uma data configurada —
     * nenhuma chave nova chega às páginas públicas, e a ajuda não lista, não encontra nem abre o
     * artigo da área; a pergunta dos planos fica a de sempre.
     */
    #[Test]
    public function with_both_areas_closed_no_new_key_reaches_the_public_pages_or_the_help(): void
    {
        config(['lapis.higher_education.experimental_until' => '2031-08-31']);

        foreach (self::publicPages() as [$path, $component]) {
            $this->get($path)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component($component)
                    ->missing('experimentalAreas')
                    ->missing('higherEducation'));
        }

        $this->actingAs(User::factory()->create());

        $this->get('/help')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('help/Index')
                ->missing('experimentalAreas')
                ->missing('higherEducation')
                ->where('categories', fn (Collection $categories): bool => $categories
                    ->flatMap(fn (array $category): array => $category['articles'])
                    ->pluck('id')
                    ->doesntContain(self::ARTICLE)));

        $this->get('/help/search?q='.rawurlencode('experimentar educação especial'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('help/Search')
                ->where('results', fn (Collection $results): bool => $results->pluck('id')->doesntContain(self::ARTICLE)));

        $this->get('/help/'.self::ARTICLE)->assertNotFound();

        $this->assertSame([], PublicExperimentalAreas::props());
        $this->assertNull(PublicExperimentalAreas::requestScreenUrl());

        $this->get('/help/account.plans')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->missing('article.action')
                ->where('article.content', fn (Collection $content): bool => $content->contains(self::CLOSED_PLANS_PARAGRAPH))
                ->where('related', fn (Collection $related): bool => $related->pluck('id')->doesntContain(self::ARTICLE)));
    }

    #[Test]
    public function the_help_article_exists_only_while_the_area_is_open(): void
    {
        $user = User::factory()->create();

        $this->assertNull((new HelpCenter)->find(self::ARTICLE));
        $this->assertTrue((new HelpCenter)->search('experimentar educação especial')->every(fn ($article) => $article->id !== self::ARTICLE));
        $this->actingAs($user)->get('/help/'.self::ARTICLE)->assertNotFound();

        $this->configureArea('request', '2031-03-07');

        $article = (new HelpCenter)->find(self::ARTICLE);
        $this->assertNotNull($article);
        $this->assertSame('Experimentar a Educação Especial e Inclusão', $article->title);
        $text = implode("\n", $article->content);
        $this->assertStringContainsString('até 07/03/2031, inclusive', $text);
        $this->assertStringContainsString('«Pedir acesso experimental»', $text);
        $this->assertStringContainsString('Sem cartão de crédito. Sem compromisso de subscrição. Sem cobrança automática.', $text);
        $this->assertStringContainsString('consultar e exportar', $text);
        $this->assertStringNotContainsStringIgnoringCase('comunicação aumentativa', $text);
        $this->assertContains(self::ARTICLE, (new HelpCenter)->search('experimentar educação especial')->map(fn ($found) => $found->id)->all());

        $this->actingAs($user)->get('/help/'.self::ARTICLE)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('article.id', self::ARTICLE)
                // Lido dentro da aplicação: a ligação direta ao ecrã do pedido, sem prazos inventados.
                ->where('article.action', ['label' => 'Pedir acesso experimental', 'href' => '/pedido-de-acesso/educacao-especial']));
        $this->assertStringContainsString('no topo deste artigo', $text);
        $this->assertDoesNotMatchRegularExpression('/\b(dias?|horas?|semanas?) úte(is|l)|\bem \d+ (dias|horas)/u', $text);
    }

    #[Test]
    public function the_help_article_follows_the_same_opening_rule_as_the_site(): void
    {
        foreach ([['request', null], ['request', '2030-11-19'], ['self_service', null], ['off', '2031-03-07']] as [$activation, $until]) {
            $this->configureArea($activation, $until);

            $this->assertNull((new HelpCenter)->find(self::ARTICLE), "{$activation} / ".($until ?? 'sem data'));
        }
    }

    #[Test]
    public function the_plans_article_says_the_current_way_in_only_with_the_area_open(): void
    {
        $closed = self::CLOSED_PLANS_PARAGRAPH;

        $this->assertContains($closed, (new HelpCenter)->find('account.plans')->content ?? []);

        $this->configureArea('request', '2031-03-07');
        $text = implode("\n", (new HelpCenter)->find('account.plans')->content ?? []);

        $this->assertStringNotContainsString($closed, $text);
        $this->assertStringContainsString('escolha «Pedir acesso experimental»', $text);
        $this->assertStringContainsString('No Ensino Superior o acesso é ativado caso a caso', $text);
        $this->assertDoesNotMatchRegularExpression('/\d{4}/', $text);

        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => true, 'lapis.higher_education.experimental_until' => '2031-03-07']);
        $this->assertStringContainsString('Configurações › Níveis de ensino', implode("\n", (new HelpCenter)->find('account.plans')->content ?? []));
    }

    /**
     * Fechado, o Superior não acrescenta nenhuma chave a /planos — haja ou não data configurada — e a
     * pergunta frequente fica palavra por palavra a de sempre. Só aberto à ativação autónoma se manda
     * a data da configuração.
     */
    #[Test]
    public function the_plans_page_carries_higher_education_only_when_it_is_open(): void
    {
        $this->get('/planos')->assertInertia(fn (Assert $page) => $page->missing('higherEducation'));

        config(['lapis.higher_education.experimental_until' => '2031-08-31']);
        $this->get('/planos')->assertInertia(fn (Assert $page) => $page->missing('higherEducation'));

        // Ativação autónoma ligada mas sem data de fim: fechado, a pergunta fica a de sempre.
        config(['lapis.legal.higher_education_effective_from' => '2020-01-01', 'lapis.higher_education.self_service_enabled' => true, 'lapis.higher_education.experimental_until' => null]);
        $this->get('/planos')->assertInertia(fn (Assert $page) => $page->missing('higherEducation'));

        config(['lapis.higher_education.experimental_until' => '2031-08-31']);
        $this->get('/planos')->assertInertia(fn (Assert $page) => $page
            ->where('higherEducation', ['open' => true, 'until' => '31 de agosto de 2031']));

        // Com a Educação Especial e Inclusão também aberta, /planos não mistura formatos.
        $this->configureArea('request', '2031-03-07');
        $this->get('/planos')->assertInertia(fn (Assert $page) => $page
            ->where('higherEducation', ['open' => true, 'until' => '31/08/2031'])
            ->where('experimentalAreas.higherEducation.until', '31/08/2031')
            ->where('experimentalAreas.accompaniment.until', '07/03/2031'));
    }
}
