<?php

namespace Tests\Feature\Demo;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
 * partilhadas não trazem a chave `demoClass`, por isso o Painel não mostra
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
    public function off_every_demo_route_answers_404_even_to_a_teacher_who_could_use_it(): void
    {
        $teacher = User::factory()->create();

        foreach (self::READ_PAGES as $url) {
            $this->actingAs($teacher)->get($url)->assertNotFound();
        }

        $this->actingAs($teacher)->postJson('/demonstracao/recalcular', ['scenario' => 'portugues-7', 'cells' => [], 'weights' => []])->assertNotFound();
        $this->actingAs($teacher)->post('/demonstracao/perfil', ['confirmed' => '1'])->assertNotFound();
    }

    #[Test]
    public function off_the_shared_props_do_not_carry_the_key(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('demoClass'));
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
            ->assertInertia(fn (AssertableInertia $page) => $page->where('demoClass', true));
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertOkPage(TestResponse $response, string $url): void
    {
        $this->assertSame(200, $response->getStatusCode(), "{$url} devia abrir com a chave ligada.");
    }
}
