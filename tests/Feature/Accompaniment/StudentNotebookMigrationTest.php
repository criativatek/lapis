<?php

namespace Tests\Feature\Accompaniment;

use App\Models\StudentNotebookEntry;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\Feature\Accompaniment\Concerns\BuildsAccompanimentFixtures;
use Tests\TestCase;

/**
 * A migração da caderneta pedagógica (§10.21) nunca perde o que se escreveu: com um registo
 * gravado — também eliminado — a reversão recusa-se (o rollback é só de código); sem registos
 * desfaz-se, e `up()` corre duas vezes sem erro. Em MySQL as listas fechadas e a coerência do
 * contexto valem na base.
 */
class StudentNotebookMigrationTest extends TestCase
{
    use BuildsAccompanimentFixtures;
    use RefreshDatabase;

    private function migration(): object
    {
        return require base_path('database/migrations/2026_12_23_000100_create_student_notebook_entries_table.php');
    }

    private function entry(): StudentNotebookEntry
    {
        $this->freezeToday();
        [$owner, $organization] = $this->personalAccount();
        $student = $this->unenrolled($organization, 'Aluno Fictício Migração');

        return $this->inTenant($organization, function () use ($owner, $student): StudentNotebookEntry {
            $entry = new StudentNotebookEntry;
            $entry->forceFill([
                'student_id' => $student->id, 'author_id' => $owner->id, 'kind' => 'achievement', 'body' => 'Registo fictício',
                'occurred_on' => '2026-10-15', 'context' => 'general', 'scope' => 'private',
            ])->save();

            return $entry;
        });
    }

    #[Test]
    public function the_reversal_refuses_when_an_entry_exists_even_a_deleted_one(): void
    {
        $this->entry()->delete();

        try {
            $this->migration()->down();
            $this->fail('A reversão devia recusar-se com registos gravados.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('não é reversível com dados', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasTable('student_notebook_entries'));
    }

    #[Test]
    public function the_reversal_works_on_an_empty_table_and_up_is_idempotent(): void
    {
        $migration = $this->migration();

        $migration->down();
        $migration->down();
        $this->assertFalse(Schema::hasTable('student_notebook_entries'));

        $migration->up();
        $migration->up();
        $this->assertTrue(Schema::hasColumn('student_notebook_entries', 'scope'));
        $this->assertTrue(Schema::hasColumn('student_notebook_entries', 'deleted_at'));
    }

    #[Test]
    public function on_mysql_the_database_refuses_unknown_lists_and_incoherent_contexts(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('As restrições CHECK só existem em MySQL.');
        }

        $entry = $this->entry();
        $base = [
            'organization_id' => $entry->organization_id, 'student_id' => $entry->student_id, 'author_id' => $entry->author_id,
            'body' => 'x', 'occurred_on' => '2026-10-15', 'created_at' => now(), 'updated_at' => now(),
        ];

        foreach ([
            'tipo desconhecido' => ['kind' => 'diagnosis', 'context' => 'general', 'scope' => 'private'],
            'âmbito desconhecido' => ['kind' => 'achievement', 'context' => 'general', 'scope' => 'all_teachers'],
            'turma sem turma' => ['kind' => 'achievement', 'context' => 'class', 'scope' => 'private'],
            'acompanhamento sem acompanhamento' => ['kind' => 'achievement', 'context' => 'accompaniment', 'scope' => 'private'],
            'contexto desconhecido' => ['kind' => 'achievement', 'context' => 'school', 'scope' => 'private'],
        ] as $label => $row) {
            try {
                DB::table('student_notebook_entries')->insert($row + $base + ['ulid' => Str::lower((string) Str::ulid())]);
                $this->fail("A base aceitou: {$label}.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
