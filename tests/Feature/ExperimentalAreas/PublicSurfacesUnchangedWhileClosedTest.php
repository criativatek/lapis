<?php

namespace Tests\Feature\ExperimentalAreas;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * COM A CONFIGURAÇÃO DE PRODUÇÃO, O SITE PÚBLICO E A AJUDA FICAM COMO NA `main`.
 *
 * Produção tem hoje a Educação Especial e Inclusão desligada, o Ensino Superior sem ativação autónoma e
 * sem `LAPIS_HIGHER_EDUCATION_EXPERIMENTAL_UNTIL`. Nessa configuração, o que esta frente acrescentou não
 * pode mudar nada: nem o HTML da página inicial, de /funcionalidades, da página da área e de /planos,
 * nem as props próprias do Centro de Ajuda e dos dois artigos que tocou.
 *
 * COMO SE LÊ. `tests/Fixtures/ExperimentalAreas/public-surfaces-main.json` guarda um sha256 por
 * superfície. Foi CAPTURADO com a árvore de código da `main` (9fdf754a0, 0.335.14, e igual na 9134f6946, 0.335.15), com este mesmo
 * ficheiro de teste copiado para lá e `PUBLIC_SURFACES_CAPTURE=<ficheiro>`. Falhar aqui diz QUAL
 * superfície mudou.
 *
 * NORMALIZADO apenas o que muda sem o conteúdo mudar: o número de versão da aplicação, o token CSRF, as
 * etiquetas do Vite e as fontes de `@fonts`, e a `version` de ativos do Inertia (o hash do
 * `public/build/manifest.json`, que só existe depois de um build — na CI existe, localmente nem sempre).
 * Nas páginas da ajuda compara-se o componente e as props da PÁGINA (sem as partilhadas, que trazem a
 * conta de teste e mudam com outras frentes).
 */
class PublicSurfacesUnchangedWhileClosedTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = __DIR__.'/../../Fixtures/ExperimentalAreas/public-surfaces-main.json';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-29 12:00:00', 'Europe/Lisbon'));
        // As etiquetas do Vite dependem do ambiente (servidor de desenvolvimento, build, fontes) e não
        // do código desta frente: ficam fora da comparação.
        $this->withoutVite();

        // A configuração de produção (verificada só em leitura).
        config([
            'lapis.experimental_areas.accompaniment.activation' => 'off',
            'lapis.experimental_areas.accompaniment.until' => null,
            'lapis.higher_education.self_service_enabled' => false,
            'lapis.higher_education.experimental_until' => null,
            'app.version' => '0.0.0-test',
        ]);
    }

    #[Test]
    public function the_public_pages_and_the_help_match_main_with_the_production_configuration(): void
    {
        $surfaces = [];

        foreach (['/', '/funcionalidades', '/funcionalidades/educacao-especial-e-inclusao', '/planos'] as $path) {
            $surfaces["html {$path}"] = $this->html($this->get($path)->assertOk());
        }

        $this->actingAs(User::factory()->create(['name' => 'Professora Fictícia', 'email' => 'prof.ficticia@lapis.test']));

        foreach (['/help', '/help/account.plans', '/help/accompaniment.experimentation', '/help/search?q=educa%C3%A7%C3%A3o%20especial'] as $path) {
            $surfaces["props {$path}"] = $this->pageProps($this->get($path));
        }

        $hashes = array_map(fn (string $content): string => hash('sha256', $content), $surfaces);

        if (is_string($capture = getenv('PUBLIC_SURFACES_CAPTURE')) && $capture !== '') {
            file_put_contents($capture, json_encode($hashes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
            $this->markTestSkipped("Capturado em {$capture}.");
        }

        /** @var array<string, string> $expected */
        $expected = json_decode((string) file_get_contents(self::FIXTURE), true, flags: JSON_THROW_ON_ERROR);

        // Todas as que mudaram de uma vez, não só a primeira.
        $changed = array_keys(array_filter($expected, fn (string $hash, string $surface): bool => ($hashes[$surface] ?? null) !== $hash, ARRAY_FILTER_USE_BOTH));

        $this->assertSame([], $changed, 'Mudou em relação à main: '.implode(', ', $changed));
        $this->assertSame(array_keys($expected), array_keys($hashes));
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function html(TestResponse $response): string
    {
        $content = (string) $response->getContent();
        $content = (string) preg_replace('/<meta name="csrf-token" content="[^"]*"/', '<meta name="csrf-token" content=":csrf"', $content);
        // A `version` de ativos do Inertia é o hash do manifesto do build (nula sem build): só a de topo
        // da página, nunca uma chave `version` dentro das props.
        $content = (string) preg_replace_callback('/(<script data-page="[^"]*" type="application\/json">)(.*?)(<\/script>)/s', function (array $match): string {
            // Como objetos, para `{}` e `[]` continuarem distintos; codificado como o Inertia o codifica.
            $page = json_decode($match[2], flags: JSON_THROW_ON_ERROR);
            assert($page instanceof \stdClass);
            $page->version = ':asset-version';

            return $match[1].json_encode($page, JSON_THROW_ON_ERROR).$match[3];
        }, $content, -1, $pages);
        $this->assertSame(1, $pages, 'A página Inertia não apareceu no HTML.');
        // `@fonts` escreve as fontes do servidor de desenvolvimento do Vite quando ele está a correr.
        $content = (string) preg_replace(['/<link rel="preload" as="font"[^>]*>\s*/', '/<style>\s*@font-face.*?<\/style>\s*/s'], '', $content);
        // O espaço que essas etiquetas deixam entre outras (só espaço em branco entre etiquetas).
        $content = (string) preg_replace('/>\s+</', '> <', $content);

        return str_replace((string) config('app.version'), ':version', $content);
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function pageProps(TestResponse $response): string
    {
        if ($response->status() !== 200) {
            return 'status '.$response->status();
        }

        /** @var array{component: string, props: array<string, mixed>, sharedProps?: list<string>} $page */
        $page = $response->viewData('page');
        $props = array_diff_key($page['props'], array_flip($page['sharedProps'] ?? []));
        ksort($props);

        return $page['component']."\n".json_encode($props, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
