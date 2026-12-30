<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Models\User;
use App\Support\ExperimentalAreas\PublicExperimentalAreas;
use App\Support\Help\HelpCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * SEM O ECRÃ DO PEDIDO DE ACESSO, A EDUCAÇÃO ESPECIAL E INCLUSÃO CONTA COMO FECHADA.
 *
 * O modo `request` e uma data de fim no futuro não chegam: sem a rota
 * `experimental-areas.request.show`, o botão «Pedir acesso experimental» não teria onde levar quem
 * já tem sessão. Nenhuma chave nova nas páginas públicas, o botão responde 404 e a ajuda fica a de
 * sempre. Numa classe à parte porque a outra regista essa rota em todos os casos. Datas fictícias.
 *
 * NÃO DEPENDE DE A ROTA EXISTIR OU NÃO NA ÁRVORE: o `setUp` reconstrói a coleção de rotas sem ela,
 * para o teste continuar a provar o mesmo depois de o ecrã do pedido ser integrado.
 */
class ExperimentalAreaNeedsRequestScreenTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2030-11-20 10:00:00', 'Europe/Lisbon'));
        self::withoutRequestScreen();
        config([
            'lapis.experimental_areas.accompaniment.activation' => 'request',
            'lapis.experimental_areas.accompaniment.until' => '2031-03-07',
            'lapis.higher_education.self_service_enabled' => false,
            'lapis.higher_education.experimental_until' => null,
        ]);
    }

    /** A coleção de rotas da aplicação, menos a do ecrã do pedido de acesso. */
    private static function withoutRequestScreen(): void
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

    #[Test]
    public function without_the_request_route_the_area_is_closed(): void
    {
        $this->assertFalse(Route::has(PublicExperimentalAreas::REQUEST_SCREEN_ROUTE));
        $this->assertFalse(PublicExperimentalAreas::accompanimentIsOpen());
        $this->assertSame([], PublicExperimentalAreas::props());

        foreach (ExperimentalAreaPublicPagesTest::publicPages() as [$path, $component]) {
            $this->get($path)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component($component)->missing('experimentalAreas'));
        }

        $this->get('/experimentar/educacao-especial-e-inclusao')->assertNotFound();
        $this->actingAs(User::factory()->create())
            ->get('/experimentar/educacao-especial-e-inclusao')
            ->assertNotFound();

        $this->assertNull((new HelpCenter)->find('accompaniment.experimentation'));
        $this->assertContains(
            'Educação Especial e Inclusão e Ensino Superior estão em fase experimental: não vêm incluídos automaticamente em nenhum plano e o acesso é ativado caso a caso. Para saber como ter acesso, fale connosco através do Suporte.',
            (new HelpCenter)->find('account.plans')->content ?? [],
        );
    }

    #[Test]
    public function with_the_request_route_the_same_configuration_opens_it(): void
    {
        ExperimentalAreaPublicPagesTest::registerRequestScreen();

        $this->assertTrue(PublicExperimentalAreas::accompanimentIsOpen());
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('experimentalAreas.accompaniment.until', '7 de março de 2031'));
    }
}
