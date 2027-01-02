<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * A migração da identidade das aprendizagens: aditiva, idempotente e reversível sem dados; com dados do
 * professor, a reversão recusa-se ANTES de qualquer DDL e não apaga nada.
 *
 * SEM DDL DEPOIS DE CRIAR DADOS, como os outros testes de migrações: em MySQL um ALTER TABLE confirma a
 * transação do teste. O teste que cria dados recusa-se antes de qualquer DDL.
 */
class LearningIdentityMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2027_04_07_000100_add_learning_identity.php');
    }

    private function assertInstalled(bool $installed): void
    {
        foreach (['curriculum_sources', 'library_entry_aliases', 'learning_links'] as $table) {
            $this->assertSame($installed, Schema::hasTable($table), $table);
        }

        foreach (['parent_id', 'domain_id', 'grade_level', 'curriculum_source_id', 'official_reference', 'merged_into_id', 'revision', 'restored_from_ulid'] as $column) {
            $this->assertSame($installed, Schema::hasColumn('report_library_entries', $column), $column);
        }
    }

    #[Test]
    public function it_is_additive_idempotent_and_reversible_without_data(): void
    {
        $migration = $this->migration();
        $this->assertInstalled(true);

        $migration->up();
        $this->assertInstalled(true);

        $migration->down();
        $this->assertInstalled(false);
        // As colunas anteriores ficam.
        $this->assertTrue(Schema::hasColumn('report_library_entries', 'descriptor_key'));
        $this->assertTrue(Schema::hasColumn('report_library_entries', 'subject_id'));

        $migration->up();
        $this->assertInstalled(true);
    }

    #[Test]
    public function the_rollback_refuses_before_any_ddl_when_a_teacher_has_learnings(): void
    {
        $user = User::factory()->create();
        DB::table('report_library_entries')->insert([
            'ulid' => (string) Str::ulid(), 'organization_id' => $user->personalOrganization()->id, 'user_id' => $user->id,
            'kind' => 'learning_content', 'label' => 'Frações equivalentes', 'active' => true, 'sort_order' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        try {
            $this->migration()->down();
            $this->fail('A reversão devia recusar-se.');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('learning entries', $refused->getMessage());
        }

        $this->assertInstalled(true);
        $this->assertSame(1, DB::table('report_library_entries')->where('kind', 'learning_content')->count());
    }
}
