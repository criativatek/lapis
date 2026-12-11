<?php

namespace Tests\Feature\Accompaniment;

use App\Models\Module;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O módulo «Acompanhamento» passou a chamar-se «Educação Especial e Inclusão» (0.238.2): só o
 * NOME no catálogo muda; a chave `accompaniment` fica.
 */
class AccompanimentModuleRenameTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_26_000100_rename_accompaniment_module_in_catalogue.php');
    }

    #[Test]
    public function the_seeder_names_the_module_with_the_new_name(): void
    {
        $this->seed(EntitlementsSeeder::class);

        $this->assertSame('Educação Especial e Inclusão', Module::where('key', 'accompaniment')->value('name'));
    }

    #[Test]
    public function the_migration_renames_the_catalogue_row_both_ways_and_is_idempotent(): void
    {
        $this->seed(EntitlementsSeeder::class);
        $migration = $this->migration();

        $migration->down();
        $this->assertSame('Acompanhamento', Module::where('key', 'accompaniment')->value('name'));

        $migration->up();
        $migration->up();
        $this->assertSame('Educação Especial e Inclusão', Module::where('key', 'accompaniment')->value('name'));
    }

    #[Test]
    public function the_migration_does_nothing_without_the_catalogue_row(): void
    {
        Module::where('key', 'accompaniment')->delete();

        $this->migration()->up();

        $this->assertNull(Module::where('key', 'accompaniment')->first());
    }
}
