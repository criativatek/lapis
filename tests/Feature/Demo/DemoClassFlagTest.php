<?php

namespace Tests\Feature\Demo;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * A chave da turma de demonstração (`lapis.demo_class_enabled`).
 *
 * DESLIGADA POR DEFEITO: integrada, mas sem existir para ninguém até à
 * validação funcional. Desligada, todas as rotas `/demonstracao/*` respondem
 * 404 (a escrita do perfil e o recálculo livre incluídos), e as props
 * partilhadas não trazem a chave `demoClassEnabled`, por isso o Painel não mostra
 * os percursos de entrada nem a ligação (Dashboard.test.ts).
 */
class DemoClassFlagTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private const READ_PAGES = [
        '/demonstracao',
        '/demonstracao/pauta',
        '/demonstracao/dominios',
        '/demonstracao/avaliacao',
        '/demonstracao/evolucao',
        '/demonstracao/reuniao',
    ];

    #[Test]
    public function it_is_off_by_default(): void
    {
        $this->assertFalse(config('lapis.demo_class_enabled'));
        $this->assertStringNotContainsString('LAPIS_DEMO_CLASS_ENABLED=true', (string) file_get_contents(base_path('.env.example')));
    }

    #[Test]
    public function every_demo_route_in_the_router_goes_through_the_flag(): void
    {
        $routes = $this->demoRoutes();

        // Hoje: índice, pauta, domínios, três experiências, recálculo e perfil.
        $this->assertGreaterThanOrEqual(8, count($routes), 'O router devia ter as rotas da demonstração.');

        foreach ($routes as $route) {
            $this->assertContains('demo-class', $route->gatherMiddleware(), "/{$route->uri()} não passa pela chave da demonstração.");
        }
    }

    #[Test]
    public function off_every_demo_route_answers_404_even_to_a_teacher_who_could_use_it(): void
    {
        $teacher = User::factory()->create();

        foreach ($this->demoRoutes() as $route) {
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->actingAs($teacher)->json($method, '/'.$route->uri())->assertNotFound();
            }
        }
    }

    /**
     * TODAS as rotas cujo caminho começa por `demonstracao`, lidas do router: uma
     * rota nova da demonstração que esqueça a chave faz falhar os testes acima.
     *
     * @return list<Route>
     */
    private function demoRoutes(): array
    {
        return array_values(array_filter(
            app('router')->getRoutes()->getRoutes(),
            fn (Route $route): bool => str_starts_with($route->uri(), 'demonstracao'),
        ));
    }

    #[Test]
    public function off_the_shared_props_do_not_carry_the_key(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('demoClassEnabled'));
    }

    #[Test]
    public function on_the_pages_open_and_the_shared_props_say_so(): void
    {
        config(['lapis.demo_class_enabled' => true]);
        $teacher = User::factory()->create();

        $this->actingAs($teacher)->get('/demonstracao')->assertRedirect('/demonstracao/pauta');

        foreach (array_slice(self::READ_PAGES, 1) as $url) {
            $this->assertOkPage($this->actingAs($teacher)->get($url), $url);
        }

        $this->actingAs($teacher)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('demoClassEnabled', true));

        // Nas páginas da demonstração, a chave partilhada e a turma fictícia (`demoClass`) não colidem.
        $this->actingAs($teacher)
            ->get('/demonstracao/pauta')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('demoClassEnabled', true)->where('demoClass.label', '7.º X (turma fictícia)'));
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertOkPage(TestResponse $response, string $url): void
    {
        $this->assertSame(200, $response->getStatusCode(), "{$url} devia abrir com a chave ligada.");
    }
}
