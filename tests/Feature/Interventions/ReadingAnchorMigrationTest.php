<?php

namespace Tests\Feature\Interventions;

use App\Models\Intervention;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A migração das âncoras de leitura é aditiva e reversível: sobe duas vezes sem erro, desce com a
 * tabela vazia e recusa-se a descer quando há observações guardadas.
 */
class ReadingAnchorMigrationTest extends TestCase
{
    use BuildsAccompanimentFixtures, RefreshDatabase;

    private function migration(): object
    {
        return require base_path('database/migrations/2027_02_28_000100_create_intervention_reading_anchors_table.php');
    }

    #[Test]
    public function the_reversal_works_on_an_empty_table_and_up_is_idempotent(): void
    {
        $migration = $this->migration();

        $migration->up();
        $migration->down();
        $this->assertFalse(Schema::hasTable('intervention_reading_anchors'));
        $migration->down();

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasTable('intervention_reading_anchors'));
    }

    #[Test]
    public function the_reversal_refuses_when_anchors_exist(): void
    {
        $this->freezeToday();
        [$owner, $organization] = $this->personalAccount();
        $class = $this->makeClass($organization, '7.º A', [$owner->id => 'owner']);
        $student = $this->enrolled($organization, $class, 'A. B.', number: 1);
        $measure = $this->measureFor($organization, $class, $student, $owner);
        $this->assertInstanceOf(Intervention::class, $measure);

        DB::table('intervention_reading_anchors')->insert([
            'ulid' => (string) Str::ulid(), 'organization_id' => $organization->id, 'intervention_id' => $measure->id,
            'source_kind' => 'live', 'criterion' => 'free_selection', 'read_on' => '2026-10-15', 'created_at' => '2026-10-15 10:00:00',
        ]);

        $this->expectException(RuntimeException::class);

        $this->migration()->down();
    }
}
