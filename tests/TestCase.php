<?php

namespace Tests;

use App\Services\Ai\Budget\AiBudgetPriceBook;
use App\Support\Accompaniment\StartMoveGuard;
use App\Support\Release\BuildsSsrBundle;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Laravel\Fortify\Features;
use Tests\Support\PassthroughSsrBundleBuilder;
use Tests\Support\PermissiveAiBudgetPriceBook;

abstract class TestCase extends BaseTestCase
{
    /** A IA começa desligada funcionalidade a funcionalidade; ver `AllAiFeaturesOn`. */
    protected function refreshApplication()
    {
        parent::refreshApplication();

        Support\AllAiFeaturesOn::register($this->app);
    }

    /**
     * Reference data the app cannot function without — plans/modules and the
     * system scales — seeded for every test that refreshes the database, the
     * same baseline production has, minus the demo accounts.
     */
    protected bool $seed = true;

    protected string $seeder = ReferenceDataSeeder::class;

    protected function setUp(): void
    {
        parent::setUp();

        // lapis:build-package rebuilds bootstrap/ssr for real before reading it
        // (BuildsSsrBundle). Bound here, globally, so the ordinary suite never
        // shells out to npm — only SsrBundleFreshnessTest replaces this
        // per-test to exercise the rebuild-succeeds/fails/replaces-stale paths.
        $this->app->bind(BuildsSsrBundle::class, PassthroughSsrBundleBuilder::class);

        // O orçamento global da IA falha fechado. Os testes das funcionalidades
        // correm com um orçamento folgado e um preço fictício para qualquer
        // modelo simulado; os testes do orçamento repõem o livro de preços real.
        config([
            'lapis.ai.budget.monthly_cents' => '100000000',
            'lapis.ai.budget.user_daily_share_percent' => 100,
        ]);
        $this->app->bind(AiBudgetPriceBook::class, PermissiveAiBudgetPriceBook::class);
    }

    /**
     * O registo do guarda do início (estado estático) não passa de um teste para o seguinte:
     * cada aplicação arranca e volta a registar o seu.
     */
    protected function tearDown(): void
    {
        StartMoveGuard::flush();

        parent::tearDown();
    }

    /**
     * Compara um valor lido de uma coluna JSON com o que se esperava, sem
     * depender da ORDEM DAS CHAVES.
     *
     * O MySQL guarda JSON num formato binário próprio e devolve o objecto com
     * as chaves reordenadas (as mais curtas primeiro); o SQLite guarda o texto
     * tal e qual. Um `assertSame` sobre um array associativo compara a ordem,
     * pelo que a mesma asserção passava em local e falhava em CI — seis testes
     * assim, e nenhum deles sobre um comportamento que a ordem afecte. Ordenar
     * os dois lados antes de comparar mantém o rigor de tipos que o
     * `assertEqualsCanonicalizing` deitaria fora.
     *
     * @param  array<array-key, mixed>  $expected
     * @param  array<array-key, mixed>  $actual
     */
    protected function assertSameJsonPayload(array $expected, array $actual, string $message = ''): void
    {
        $sortByKey = function (array $value) use (&$sortByKey): array {
            foreach ($value as $key => $item) {
                if (is_array($item)) {
                    $value[$key] = $sortByKey($item);
                }
            }

            ksort($value);

            return $value;
        };

        $this->assertSame($sortByKey($expected), $sortByKey($actual), $message);
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }

    /**
     * O schema da ligação atual, para inspecionar só as tabelas desta base.
     *
     * Em MySQL, `Schema::getTables()` sem schema percorre TODAS as bases do
     * servidor (as scratch e, com testes em paralelo, as dos outros processos),
     * e essa leitura do dicionário fica à espera do DDL que os outros processos
     * estão a fazer. Em SQLite devolve null, o comportamento de sempre.
     */
    protected function currentSchema(): ?string
    {
        $connection = DB::connection();

        return $connection->getDriverName() === 'mysql' ? $connection->getDatabaseName() : null;
    }
}
