<?php

namespace Tests\Feature\Demo;

use App\Support\Demo\DemoGeneratorConnection;
use App\Support\Demo\DemoGeneratorRefused;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A guarda do gerador da demonstração: só escreve na SQLite em memória que ele
 * próprio cria, e recusa todas as outras — a ligação por omissão da aplicação,
 * a `mysql`, ou a sua própria ligação reconfigurada para outro sítio.
 */
class DemoGeneratorGuardTest extends TestCase
{
    private ?string $forgedFile = null;

    protected function tearDown(): void
    {
        DemoGeneratorConnection::close();

        if ($this->forgedFile !== null && is_file($this->forgedFile)) {
            @unlink($this->forgedFile);
        }

        parent::tearDown();
    }

    #[Test]
    public function it_refuses_the_mysql_connection(): void
    {
        $this->expectException(DemoGeneratorRefused::class);

        DemoGeneratorConnection::assertIsolated('mysql');
    }

    #[Test]
    public function it_refuses_the_application_default_connection(): void
    {
        $default = config('database.default');
        $this->assertIsString($default);
        $this->assertNotSame(DemoGeneratorConnection::NAME, $default);

        $this->expectException(DemoGeneratorRefused::class);

        DemoGeneratorConnection::assertIsolated($default);
    }

    #[Test]
    public function it_refuses_no_connection_at_all(): void
    {
        $this->expectException(DemoGeneratorRefused::class);

        DemoGeneratorConnection::assertIsolated(null);
    }

    #[Test]
    public function it_refuses_its_own_name_when_it_points_at_mysql(): void
    {
        config(['database.connections.'.DemoGeneratorConnection::NAME => config('database.connections.mysql')]);

        $this->expectException(DemoGeneratorRefused::class);

        DemoGeneratorConnection::assertIsolated(DemoGeneratorConnection::NAME);
    }

    #[Test]
    public function it_refuses_its_own_name_when_it_points_at_a_file(): void
    {
        config(['database.connections.'.DemoGeneratorConnection::NAME => [
            'driver' => 'sqlite',
            'database' => database_path('database.sqlite'),
            'prefix' => '',
        ]]);

        $this->expectException(DemoGeneratorRefused::class);

        DemoGeneratorConnection::assertIsolated(DemoGeneratorConnection::NAME);
    }

    #[Test]
    public function it_accepts_only_the_in_memory_connection_it_opens(): void
    {
        $name = DemoGeneratorConnection::open();

        DemoGeneratorConnection::assertIsolated($name);

        $this->assertSame(DemoGeneratorConnection::NAME, $name);
        $this->assertSame(':memory:', config("database.connections.{$name}.database"));
        $this->assertSame('sqlite', config("database.connections.{$name}.driver"));
    }

    #[Test]
    public function closing_it_leaves_nothing_configured(): void
    {
        DemoGeneratorConnection::open();
        DemoGeneratorConnection::close();

        $this->expectException(DemoGeneratorRefused::class);

        DemoGeneratorConnection::assertIsolated(DemoGeneratorConnection::NAME);
    }

    // ---- Camada 1, sozinha: a configuração (não abre ligação nenhuma) ----

    #[Test]
    public function layer_1_alone_refuses_another_name(): void
    {
        $this->expectException(DemoGeneratorRefused::class);

        DemoGeneratorConnection::assertConfiguredInMemory('mysql');
    }

    #[Test]
    public function layer_1_alone_refuses_the_right_name_configured_as_mysql(): void
    {
        config(['database.connections.'.DemoGeneratorConnection::NAME => config('database.connections.mysql')]);

        $this->expectException(DemoGeneratorRefused::class);

        DemoGeneratorConnection::assertConfiguredInMemory(DemoGeneratorConnection::NAME);
    }

    #[Test]
    public function layer_1_alone_refuses_the_right_driver_with_a_file(): void
    {
        config(['database.connections.'.DemoGeneratorConnection::NAME => ['driver' => 'sqlite', 'database' => $this->forgedSqliteFile(), 'prefix' => '']]);

        $this->expectException(DemoGeneratorRefused::class);

        DemoGeneratorConnection::assertConfiguredInMemory(DemoGeneratorConnection::NAME);
    }

    #[Test]
    public function layer_1_accepts_the_in_memory_configuration_without_opening_it(): void
    {
        config(['database.connections.'.DemoGeneratorConnection::NAME => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

        DemoGeneratorConnection::assertConfiguredInMemory(DemoGeneratorConnection::NAME);

        $this->assertArrayNotHasKey(DemoGeneratorConnection::NAME, DB::getConnections());
    }

    // ---- Camada 2, sozinha: a ligação realmente aberta ----

    #[Test]
    public function layer_2_alone_refuses_an_in_memory_connection_with_another_name(): void
    {
        $other = DB::connection(config('database.default'));
        $this->assertInstanceOf(Connection::class, $other);

        $this->expectException(DemoGeneratorRefused::class);

        DemoGeneratorConnection::assertOpenedInMemory($other);
    }

    #[Test]
    public function layer_2_alone_refuses_the_right_name_opened_on_a_file(): void
    {
        config(['database.connections.'.DemoGeneratorConnection::NAME => ['driver' => 'sqlite', 'database' => $this->forgedSqliteFile(), 'prefix' => '']]);
        $opened = DB::connection(DemoGeneratorConnection::NAME);
        $this->assertInstanceOf(Connection::class, $opened);

        $this->expectException(DemoGeneratorRefused::class);

        DemoGeneratorConnection::assertOpenedInMemory($opened);
    }

    #[Test]
    public function layer_2_accepts_the_connection_open_creates(): void
    {
        DemoGeneratorConnection::open();
        $opened = DB::connection(DemoGeneratorConnection::NAME);
        $this->assertInstanceOf(Connection::class, $opened);

        DemoGeneratorConnection::assertOpenedInMemory($opened);

        $this->assertSame(':memory:', $opened->getDatabaseName());
    }

    // ---- Cada camada é a ÚNICA que apanha um caso (o mutante que a retire falha aqui) ----

    #[Test]
    public function only_layer_2_catches_a_file_connection_whose_configuration_was_put_back_to_memory(): void
    {
        // Aberta sobre um ficheiro; depois a configuração volta a dizer «:memory:» sem fechar a ligação.
        config(['database.connections.'.DemoGeneratorConnection::NAME => ['driver' => 'sqlite', 'database' => $this->forgedSqliteFile(), 'prefix' => '']]);
        DB::connection(DemoGeneratorConnection::NAME)->getPdo();
        config(['database.connections.'.DemoGeneratorConnection::NAME => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);

        DemoGeneratorConnection::assertConfiguredInMemory(DemoGeneratorConnection::NAME); // a camada 1 deixa passar

        $this->expectException(DemoGeneratorRefused::class);

        DemoGeneratorConnection::assertIsolated(DemoGeneratorConnection::NAME);
    }

    #[Test]
    public function only_layer_1_catches_a_memory_connection_whose_configuration_now_points_at_mysql(): void
    {
        // Aberta em memória; depois a configuração passa a apontar ao MySQL sem fechar a ligação.
        DemoGeneratorConnection::open();
        $opened = DB::connection(DemoGeneratorConnection::NAME);
        $this->assertInstanceOf(Connection::class, $opened);
        config(['database.connections.'.DemoGeneratorConnection::NAME => config('database.connections.mysql')]);

        DemoGeneratorConnection::assertOpenedInMemory($opened); // a camada 2 deixa passar

        $this->expectException(DemoGeneratorRefused::class);

        DemoGeneratorConnection::assertIsolated(DemoGeneratorConnection::NAME);
    }

    private function forgedSqliteFile(): string
    {
        $this->forgedFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.'lapis-demo-guard-'.bin2hex(random_bytes(6)).'.sqlite';
        touch($this->forgedFile);

        return $this->forgedFile;
    }
}
