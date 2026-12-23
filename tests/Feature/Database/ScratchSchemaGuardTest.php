<?php

namespace Tests\Feature\Database;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Concerns\KeepsScratchSchemaCurrent;
use Tests\TestCase;

/**
 * A guarda do `migrate:fresh` das bases de rascunho dos testes MySQL: só com o teste ativado pela
 * sua variável `*_MYSQL_SCRATCH=1`, nunca numa ligação da aplicação nem na base de trabalho, e só
 * numa base cujo nome acaba em `_scratch`. Corre sem MySQL: a guarda lança antes de qualquer comando.
 */
class ScratchSchemaGuardTest extends TestCase
{
    use KeepsScratchSchemaCurrent;

    private const FLAG = 'GUARD_PROBE_MYSQL_SCRATCH';

    protected function setUp(): void
    {
        parent::setUp();

        Config::set('database.connections.probe_scratch', ['driver' => 'mysql', 'database' => 'lapis_probe_scratch']);
    }

    protected function tearDown(): void
    {
        putenv(self::FLAG);
        unset($_ENV[self::FLAG], $_SERVER[self::FLAG]);

        parent::tearDown();
    }

    private function enable(): void
    {
        putenv(self::FLAG.'=1');
        $_ENV[self::FLAG] = $_SERVER[self::FLAG] = '1';
    }

    /** @return array<string, array{0: callable(self): void, 1: string, 2: string}> */
    public static function refusals(): array
    {
        return [
            'sem a variável de ativação' => [fn (self $test) => null, 'probe_scratch', self::FLAG],
            'variável que não é de rascunho' => [fn (self $test) => null, 'probe_scratch', 'APP_DEBUG'],
            'ligação da aplicação (mysql)' => [fn (self $test) => $test->enable(), 'mysql', self::FLAG],
            'ligação da aplicação (sqlite)' => [fn (self $test) => $test->enable(), 'sqlite', self::FLAG],
            'base sem o sufixo _scratch' => [function (self $test): void {
                $test->enable();
                Config::set('database.connections.probe_scratch.database', 'lapis');
            }, 'probe_scratch', self::FLAG],
            'a base de trabalho do ambiente' => [function (self $test): void {
                $test->enable();
                Config::set('database.connections.probe_scratch.database', (string) env('DB_DATABASE'));
            }, 'probe_scratch', self::FLAG],
            'ligação inexistente' => [fn (self $test) => $test->enable(), 'nao_existe_scratch', self::FLAG],
        ];
    }

    #[Test]
    public function every_unsafe_case_is_refused_before_any_command_runs(): void
    {
        foreach (self::refusals() as $case => [$arrange, $connection, $flag]) {
            $this->tearDownFlag();
            Config::set('database.connections.probe_scratch.database', 'lapis_probe_scratch');
            $arrange($this);

            Artisan::spy();

            try {
                $this->freshenScratchSchema($connection, $flag);
                $this->fail("Devia ter recusado: {$case}.");
            } catch (RuntimeException $refused) {
                $this->assertStringContainsString('migrate:fresh recusado', $refused->getMessage(), $case);
            }

            Artisan::shouldNotHaveReceived('call');
        }
    }

    #[Test]
    public function an_enabled_scratch_database_passes_the_guard(): void
    {
        $this->enable();

        $this->assertScratchMayBeFreshened('probe_scratch', self::FLAG);
        $this->addToAssertionCount(1);
    }

    private function tearDownFlag(): void
    {
        putenv(self::FLAG);
        unset($_ENV[self::FLAG], $_SERVER[self::FLAG]);
    }
}
