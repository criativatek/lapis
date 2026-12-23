<?php

namespace Tests\Feature\Students;

use App\Support\Students\StudentReferences;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * O INVENTÁRIO DA UNIFICAÇÃO NÃO ENVELHECE (§10.25): lê do esquema tudo o que aponta para
 * `students` e falha se aparecer uma tabela que MergeStudents não conhece. Uma tabela nova com
 * uma chave para o aluno e sem passar por aqui deixaria a unificação a recusar-se (a chave é
 * RESTRICT) — ou, pior, a deixar linhas para trás.
 */
class StudentReferencesInventoryTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Toda a tabela com uma chave estrangeira para `students`, ou com uma coluna `student_id`
     * (o SQLite dos testes nem sempre cria as chaves acrescentadas depois de a tabela existir).
     *
     * @return array<string, list<string>> tabela → colunas
     */
    private function tablesReferencingStudents(): array
    {
        $found = [];

        // Só as tabelas desta base de dados: num servidor MySQL com várias bases,
        // `getTables()` sem schema também lista as das outras.
        $schema = DB::connection()->getDriverName() === 'mysql' ? DB::connection()->getDatabaseName() : null;

        foreach (Schema::getTables($schema) as $table) {
            $name = $table['name'];

            foreach (Schema::getForeignKeys($name) as $key) {
                if ($key['foreign_table'] === 'students') {
                    foreach ($key['columns'] as $column) {
                        $found[$name][] = $column;
                    }
                }
            }

            foreach (Schema::getColumnListing($name) as $column) {
                if ($column === 'student_id') {
                    $found[$name][] = $column;
                }
            }
        }

        return array_map(fn (array $columns): array => array_values(array_unique($columns)), $found);
    }

    #[Test]
    public function every_table_pointing_at_students_is_known_to_the_merge(): void
    {
        $unknown = array_diff(array_keys($this->tablesReferencingStudents()), StudentReferences::known());

        $this->assertSame(
            [],
            array_values($unknown),
            'Há tabelas com uma chave para `students` que a unificação de alunos não conhece: '
            .implode(', ', $unknown).'. Acrescente-as a StudentReferences (MOVED ou SPECIAL) e trate-as em MergeStudents.',
        );
    }

    #[Test]
    public function every_known_table_exists_and_every_moved_one_is_keyed_by_student_id(): void
    {
        $found = $this->tablesReferencingStudents();

        foreach (StudentReferences::MOVED as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} deixou de existir.");
            $this->assertContains('student_id', $found[$table] ?? [], "{$table} já não tem `student_id`.");
        }

        foreach (StudentReferences::SPECIAL as $table) {
            $this->assertTrue(Schema::hasTable($table), "{$table} deixou de existir.");
        }

        foreach (StudentReferences::SPECIAL_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertTrue(Schema::hasColumn($table, $column));
            }
        }
    }

    #[Test]
    public function the_foreign_keys_the_merge_adds_have_explicit_short_names(): void
    {
        foreach (['student_merges', 'student_distinctions'] as $table) {
            foreach (Schema::getForeignKeys($table) as $key) {
                $this->assertLessThan(64, strlen((string) $key['name']), "A chave {$key['name']} de {$table} é demasiado longa para o MySQL.");
            }

            foreach (Schema::getIndexes($table) as $index) {
                $this->assertLessThan(64, strlen((string) $index['name']));
            }
        }
    }
}
