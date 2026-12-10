<?php

namespace Tests\Feature\Accompaniment;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A migração do acompanhamento nunca perde a história: com acompanhamentos
 * gravados a reversão recusa-se (o rollback é só de código), e sem eles desfaz-se.
 */
class AccompanimentMigrationTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_13_000100_create_accompaniments_table.php');
    }

    #[Test]
    public function the_reversal_refuses_when_accompaniments_exist(): void
    {
        $this->freezeToday();
        [$owner, $organization] = $this->personalAccount();
        $this->accompany($organization, $this->unenrolled($organization), $owner, $owner);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('não é reversível com dados');

        $this->migration()->down();
    }

    #[Test]
    public function the_reversal_works_on_an_empty_table_and_up_is_idempotent(): void
    {
        $migration = $this->migration();
        // A migração posterior das medidas ancoradas no aluno (incremento F) tem uma
        // chave para `accompaniments`: sai primeiro e volta depois, como num rollback real.
        $anchored = require base_path('database/migrations/2026_12_16_000100_anchor_interventions_on_accompaniments.php');
        $anchored->down();

        $migration->down();
        $this->assertFalse(Schema::hasTable('accompaniments'));

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasTable('accompaniments'));

        $anchored->up();
        $this->assertTrue(Schema::hasColumn('interventions', 'accompaniment_id'));
    }
}
