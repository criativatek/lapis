<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Síntese de passagem de testemunho (E15-6; docs/domain-model.md §10.8).
 *
 * É UM RELATÓRIO do motor existente, com um tipo novo — `class_handover` — ancorado na
 * turma. Nenhuma coluna nova: só a CHECK `reports_scope_matches_type_check` (só MySQL)
 * ganha o braço do tipo, que exige a turma e recusa a inscrição, o aluno e o
 * acompanhamento (é um documento da turma, nunca de um aluno). Os cinco braços existentes
 * ficam exatamente como estavam e nenhuma linha é reescrita.
 *
 * A reversão recusa-se com sínteses de passagem de testemunho gravadas (a CHECK antiga
 * não as aceitaria): o rollback é só de código.
 */
return new class extends Migration
{
    private const PREVIOUS_SCOPE_CHECK = "(type = 'class' AND class_id IS NOT NULL)"
        ." OR (type = 'student' AND class_id IS NOT NULL AND enrollment_id IS NOT NULL)"
        ." OR (type = 'records' AND academic_year_id IS NOT NULL)"
        ." OR (type = 'school' AND academic_year_id IS NOT NULL)"
        ." OR (type = 'accompaniment_synthesis' AND student_id IS NOT NULL AND accompaniment_id IS NOT NULL"
        .' AND class_id IS NULL AND enrollment_id IS NULL)';

    private const SCOPE_CHECK = self::PREVIOUS_SCOPE_CHECK
        ." OR (type = 'class_handover' AND class_id IS NOT NULL AND enrollment_id IS NULL"
        .' AND student_id IS NULL AND accompaniment_id IS NULL)';

    public function up(): void
    {
        $this->dropCheck('reports', 'reports_scope_matches_type_check');
        $this->addCheck('reports', 'reports_scope_matches_type_check', self::SCOPE_CHECK);
    }

    public function down(): void
    {
        if (DB::table('reports')->where('type', 'class_handover')->exists()) {
            throw new RuntimeException(
                'Há sínteses de passagem de testemunho gravadas: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        $this->dropCheck('reports', 'reports_scope_matches_type_check');
        $this->addCheck('reports', 'reports_scope_matches_type_check', self::PREVIOUS_SCOPE_CHECK);
    }

    protected function addCheck(string $table, string $name, string $expression): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }

    protected function dropCheck(string $table, string $name): void
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        $clause = $driver === 'mariadb' ? 'DROP CONSTRAINT' : 'DROP CHECK';

        try {
            DB::statement("ALTER TABLE {$table} {$clause} {$name}");
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), $name)) {
                throw $exception;
            }
        }
    }
};
