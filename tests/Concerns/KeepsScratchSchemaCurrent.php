<?php

namespace Tests\Concerns;

use Illuminate\Database\Connection;

/**
 * As bases de rascunho dos testes MySQL sobrevivem entre corridas (e entre ramos): uma tabela que
 * já existe não prova que o esquema é o deste ramo. O esquema só está em dia quando a migração
 * mais recente de `database/migrations` está registada na tabela `migrations` do rascunho; caso
 * contrário, quem chama refaz a base (`migrate:fresh`) em vez de reutilizar um esquema antigo.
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
}
