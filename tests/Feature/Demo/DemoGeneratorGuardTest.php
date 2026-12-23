<?php

namespace Tests\Feature\Demo;

use App\Support\Demo\DemoGeneratorConnection;
use App\Support\Demo\DemoGeneratorRefused;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A guarda do gerador da demonstração: só escreve na SQLite em memória que ele
 * próprio cria, e recusa todas as outras — a ligação por omissão da aplicação,
 * a `mysql`, ou a sua própria ligação reconfigurada para outro sítio.
 */
class DemoGeneratorGuardTest extends TestCase
{
    protected function tearDown(): void
    {
        DemoGeneratorConnection::close();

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
}
