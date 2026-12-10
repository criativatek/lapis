<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sínteses de avaliação (E13, contributo 1, decisão 1; docs/domain-model.md §10.17).
 *
 * A síntese É UM RELATÓRIO do motor existente (ADR-0005: rascunho → finalizado →
 * derivado, autoria, PDF e Word), com uma âncora nova: o aluno e o acompanhamento de
 * quem a prepara, em vez de uma turma. Aditiva:
 *
 *  - `reports.student_id` e `reports.accompaniment_id`, nulos, com chave `restrict`
 *    (um aluno ou um acompanhamento com sínteses não se apaga por baixo delas);
 *  - a CHECK `reports_scope_matches_type_check` (só MySQL) ganha o braço do tipo novo:
 *    `accompaniment_synthesis` exige aluno e acompanhamento e nunca tem turma nem
 *    inscrição. Os quatro braços existentes ficam exatamente como estavam.
 *
 * Nenhuma linha existente é reescrita. A reversão recusa-se com sínteses gravadas: o
 * rollback é só de código.
 */
return new class extends Migration
{
    private const LEGACY_SCOPE_CHECK = "(type = 'class' AND class_id IS NOT NULL)"
        ." OR (type = 'student' AND class_id IS NOT NULL AND enrollment_id IS NOT NULL)"
        ." OR (type = 'records' AND academic_year_id IS NOT NULL)"
        ." OR (type = 'school' AND academic_year_id IS NOT NULL)";

    private const SCOPE_CHECK = self::LEGACY_SCOPE_CHECK
        ." OR (type = 'accompaniment_synthesis' AND student_id IS NOT NULL AND accompaniment_id IS NOT NULL"
        .' AND class_id IS NULL AND enrollment_id IS NULL)';

    public function up(): void
    {
        if (! Schema::hasColumn('reports', 'accompaniment_id')) {
            Schema::table('reports', function (Blueprint $table): void {
                $table->foreignId('student_id')->nullable()->after('interim_assessment_id')->constrained('students')->restrictOnDelete();
                $table->foreignId('accompaniment_id')->nullable()->after('student_id')->constrained('accompaniments')->restrictOnDelete();
                $table->index(['organization_id', 'student_id'], 'reports_org_student_idx');
            });
        }

        $this->dropCheck('reports', 'reports_scope_matches_type_check');
        $this->addCheck('reports', 'reports_scope_matches_type_check', self::SCOPE_CHECK);
    }

    public function down(): void
    {
        if (DB::table('reports')->where('type', 'accompaniment_synthesis')->exists()) {
            throw new RuntimeException(
                'Há sínteses de avaliação gravadas: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        $this->dropCheck('reports', 'reports_scope_matches_type_check');
        $this->addCheck('reports', 'reports_scope_matches_type_check', self::LEGACY_SCOPE_CHECK);

        if (Schema::hasColumn('reports', 'accompaniment_id')) {
            Schema::table('reports', function (Blueprint $table): void {
                $table->dropIndex('reports_org_student_idx');
            });

            Schema::table('reports', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('accompaniment_id');
                $table->dropConstrainedForeignId('student_id');
            });
        }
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
