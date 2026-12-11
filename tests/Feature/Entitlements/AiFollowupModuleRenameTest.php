<?php

namespace Tests\Feature\Entitlements;

use App\Models\Module;
use Database\Seeders\EntitlementsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A capacidade `ai_followup` passou de «IA no Acompanhamento» a «IA na Evolução do Aluno»: só o
 * NOME no catálogo muda; a chave e a associação aos planos ficam.
 */
class AiFollowupModuleRenameTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_27_000100_rename_ai_followup_module_in_catalogue.php');
    }

    #[Test]
    public function the_seeder_names_the_capability_with_the_new_name(): void
    {
        $this->seed(EntitlementsSeeder::class);

        $this->assertSame('IA na Evolução do Aluno', Module::where('key', 'ai_followup')->value('name'));
    }

    #[Test]
    public function the_migration_renames_the_catalogue_row_both_ways_and_keeps_the_plans(): void
    {
        $this->seed(EntitlementsSeeder::class);
        $module = Module::where('key', 'ai_followup')->firstOrFail();
        $plans = $module->planVersions()->pluck('plan_versions.id')->sort()->values()->all();
        $migration = $this->migration();

        $migration->down();
        $this->assertSame('IA no Acompanhamento', $module->fresh()->name);

        $migration->up();
        $migration->up();
        $this->assertSame('IA na Evolução do Aluno', $module->fresh()->name);
        $this->assertSame($plans, $module->fresh()->planVersions()->pluck('plan_versions.id')->sort()->values()->all());
    }

    #[Test]
    public function the_migration_does_nothing_without_the_catalogue_row(): void
    {
        Module::where('key', 'ai_followup')->delete();

        $this->migration()->up();

        $this->assertNull(Module::where('key', 'ai_followup')->first());
    }
}
