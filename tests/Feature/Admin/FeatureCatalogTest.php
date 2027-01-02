<?php

namespace Tests\Feature\Admin;

use App\Models\Module;
use App\Services\Ai\Gateway\AiUseCase;
use App\Support\ExperimentalAreas\ExperimentalAreas;
use App\Support\FeatureCatalog\FeatureCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O catálogo descreve o código: o que ele cita tem de existir. E vive num repositório público.
 */
class FeatureCatalogTest extends TestCase
{
    use RefreshDatabase;

    private const KEYS = ['id', 'name', 'area', 'description', 'purpose', 'development', 'version', 'prs', 'docs', 'depends_on', 'gates', 'route', 'teacher', 'manage', 'experimental', 'audience'];

    #[Test]
    public function ids_are_unique_and_every_entry_has_every_field(): void
    {
        $raw = json_decode((string) file_get_contents(app(FeatureCatalog::class)->path()), true);
        $ids = array_column($raw['features'], 'id');

        $this->assertSame($ids, array_values(array_unique($ids)));

        foreach ($raw['features'] as $feature) {
            $this->assertSame([], array_diff(self::KEYS, array_keys($feature)), $feature['id']);
            $this->assertMatchesRegularExpression('/^[a-z0-9-]{1,80}$/', $feature['id']);
            // Repositório público: só entra o que existe no código. O resto fica no acompanhamento.
            $this->assertContains($feature['development'], ['integrated', 'partial'], $feature['id']);
            $this->assertContains($feature['audience'], ['all', 'platform'], $feature['id']);
            $this->assertContains($feature['teacher']['discovery'], [null, ...array_keys(FeatureCatalog::DISCOVERY)], $feature['id']);
        }
    }

    #[Test]
    public function everything_the_catalogue_points_at_exists(): void
    {
        $catalog = app(FeatureCatalog::class);
        $modules = Module::query()->pluck('key')->all();

        foreach ($catalog->all() as $id => $feature) {
            foreach ($feature['depends_on'] as $dependency) {
                $this->assertNotNull($catalog->find($dependency), "{$id}: dependência {$dependency}");
            }

            foreach ($feature['docs'] as $doc) {
                $this->assertFileExists(base_path($doc), $id);
            }

            if ($feature['route'] !== null) {
                $this->assertTrue(Route::has($feature['route']), "{$id}: rota {$feature['route']}");
            }

            if ($feature['teacher']['help_article'] !== null) {
                // Há artigos que só se mostram com a funcionalidade ligada: vale o ficheiro.
                $this->assertFileExists(resource_path("help/articles/{$feature['teacher']['help_article']}.php"), $id);
            }

            if ($feature['manage'] !== null) {
                $this->assertStringStartsWith('/admin', $feature['manage']['href'], $id);
            }

            foreach ($feature['gates'] as $gate) {
                foreach (['config', 'list'] as $field) {
                    if (isset($gate[$field])) {
                        $this->assertTrue(config()->has($gate[$field]), "{$id}: configuração {$gate[$field]}");
                    }
                }

                if (isset($gate['use_case'])) {
                    $this->assertNotNull(AiUseCase::tryFrom($gate['use_case']), $id);
                }

                if (isset($gate['module'])) {
                    // O módulo da ligação pessoal à IA ainda não é semeado: fechado é o estado certo.
                    $this->assertContains($gate['module'], [...$modules, 'ai_personal_connection'], "{$id}: módulo {$gate['module']}");
                }

                if (isset($gate['area'])) {
                    $this->assertNotNull(ExperimentalAreas::find($gate['area']), $id);
                }
            }
        }
    }

    #[Test]
    public function dependencies_do_not_form_a_cycle(): void
    {
        $catalog = app(FeatureCatalog::class)->all();
        $visit = function (string $id, array $seen) use (&$visit, $catalog): void {
            $this->assertNotContains($id, $seen, "Ciclo em {$id}");

            foreach ($catalog[$id]['depends_on'] as $dependency) {
                $visit($dependency, [...$seen, $id]);
            }
        };

        foreach (array_keys($catalog) as $id) {
            $visit($id, []);
        }
    }

    #[Test]
    public function the_public_file_carries_no_internal_decisions_or_contacts(): void
    {
        $text = (string) file_get_contents(app(FeatureCatalog::class)->path());

        $this->assertDoesNotMatchRegularExpression('/DEC-|[\w.+-]+@[\w-]+\.\w+|€/iu', $text);
    }

    #[Test]
    public function the_guide_describes_only_what_exists(): void
    {
        $guide = (string) file_get_contents(base_path('docs/gestao-de-funcionalidades.md'));

        // Repositório público: nada sobre o que está por vir.
        $this->assertDoesNotMatchRegularExpression('/por fazer|em breve|no futuro/iu', $guide);
        // O catálogo só admite o que existe no código.
        $this->assertStringContainsString('`development` (`integrated` ou `partial`)', $guide);
    }
}
