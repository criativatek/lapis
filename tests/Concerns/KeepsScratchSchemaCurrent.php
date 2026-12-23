<?php

namespace Tests\Concerns;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

/**
 * As bases de rascunho dos testes MySQL sobrevivem entre corridas (e entre ramos): uma tabela que
 * já existe não prova que o esquema é o deste ramo. O esquema só está em dia quando a migração
 * mais recente de `database/migrations` está registada na tabela `migrations` do rascunho; caso
 * contrário, quem chama refaz a base (`migrate:fresh`) em vez de reutilizar um esquema antigo.
 *
 * O `migrate:fresh` só corre por `freshenScratchSchema()`, que o recusa se o teste não estiver ativado
 * pela sua variável `*_MYSQL_SCRATCH=1`, se a ligação for a por omissão, se a base for a da ligação
 * por omissão, ou se o nome da base não acabar em `_scratch`. Nunca apaga a base de trabalho.
 */
trait KeepsScratchSchemaCurrent
{
    protected function scratchSchemaIsCurrent(Connection $connection): bool
    {
        if (! $connection->getSchemaBuilder()->hasTable('migrations')) {
            return false;
        }

        return $connection->table('migrations')->where('migration', $this->latestMigrationName())->exists();
    }

    /** O nome (sem `.php`) da migração mais recente deste ramo, como o Laravel o regista. */
    protected function latestMigrationName(): string
    {
        $files = glob(database_path('migrations/*.php')) ?: [];
        $names = array_map(fn (string $path): string => basename($path, '.php'), $files);
        sort($names, SORT_STRING);

        $latest = end($names);
        $this->assertIsString($latest, 'Não há migrações em database/migrations.');

        return $latest;
    }

    /** Refaz a base de rascunho — só depois de `assertScratchMayBeFreshened()`. */
    protected function freshenScratchSchema(string $connectionName, string $enabledBy): void
    {
        $this->assertScratchMayBeFreshened($connectionName, $enabledBy);

        $this->assertSame(0, Artisan::call('migrate:fresh', ['--database' => $connectionName, '--force' => true]), Artisan::output());
    }

    /**
     * A guarda do `migrate:fresh`: lança antes de qualquer comando se alguma condição falhar.
     *
     * Compara com a base de TRABALHO do ambiente (`DB_DATABASE`) e com as ligações da aplicação, e
     * não com a ligação por omissão do momento: alguns testes tornam o rascunho a ligação por omissão
     * antes de o preparar.
     *
     * @throws RuntimeException
     */
    protected function assertScratchMayBeFreshened(string $connectionName, string $enabledBy): void
    {
        if (! str_ends_with($enabledBy, '_MYSQL_SCRATCH') || env($enabledBy) !== '1') {
            throw new RuntimeException("migrate:fresh recusado: o teste não está ativado por {$enabledBy}=1.");
        }

        if (in_array($connectionName, ['mysql', 'mariadb', 'sqlite', 'pgsql', 'sqlsrv'], true)) {
            throw new RuntimeException("migrate:fresh recusado: «{$connectionName}» é uma ligação da aplicação, não um rascunho.");
        }

        $database = (string) config("database.connections.{$connectionName}.database");

        if ($database === '' || $database === (string) env('DB_DATABASE') || ! str_ends_with($database, '_scratch')) {
            throw new RuntimeException("migrate:fresh recusado: a base «{$database}» não é uma base de rascunho («…_scratch») separada da base de trabalho.");
        }
    }
}
