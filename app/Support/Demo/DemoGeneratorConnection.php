<?php

namespace App\Support\Demo;

use Illuminate\Support\Facades\DB;

/**
 * A ligação ÚNICA onde o gerador da turma de demonstração pode escrever.
 *
 * O gerador (`lapis:demo:build`) semeia o cenário fictício pelos serviços reais
 * de escrita — e por isso escreve alunos, inscrições, classificações e
 * auditoria. Esses dados nunca podem cair numa base de dados verdadeira. A
 * garantia não é «alguém lembrou-se de configurar bem»: é esta classe, que
 * CRIA uma SQLite em memória com um nome próprio e RECUSA qualquer outra.
 *
 * `assertIsolated()` exige as três coisas ao mesmo tempo: o nome desta ligação,
 * o driver `sqlite` e a base `:memory:` — na configuração E na ligação já
 * aberta. A ligação por omissão da aplicação, a `mysql`, ou esta mesma ligação
 * reconfigurada para outro sítio, são recusadas antes de qualquer escrita.
 * Quando o comando termina, a ligação é fechada e a base deixa de existir.
 */
class DemoGeneratorConnection
{
    public const NAME = 'lapis_demo_generator';

    /**
     * Regista (ou volta a registar) a ligação e devolve-lhe o nome. Cada chamada
     * começa numa base vazia: a ligação anterior é fechada primeiro.
     */
    public static function open(): string
    {
        DB::purge(self::NAME);

        config(['database.connections.'.self::NAME => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);

        self::assertIsolated(self::NAME);

        return self::NAME;
    }

    public static function close(): void
    {
        DB::purge(self::NAME);
        config(['database.connections.'.self::NAME => null]);
    }

    /**
     * @throws DemoGeneratorRefused quando a ligação não é a SQLite em memória criada por `open()`
     */
    public static function assertIsolated(?string $connection): void
    {
        if ($connection !== self::NAME) {
            throw DemoGeneratorRefused::notTheGeneratorConnection((string) $connection);
        }

        $configuration = config('database.connections.'.self::NAME);

        if (! is_array($configuration)
            || ($configuration['driver'] ?? null) !== 'sqlite'
            || ($configuration['database'] ?? null) !== ':memory:') {
            throw DemoGeneratorRefused::notInMemory($connection);
        }

        $opened = DB::connection(self::NAME);

        if ($opened->getDriverName() !== 'sqlite' || $opened->getDatabaseName() !== ':memory:') {
            throw DemoGeneratorRefused::notInMemory($connection);
        }
    }
}
