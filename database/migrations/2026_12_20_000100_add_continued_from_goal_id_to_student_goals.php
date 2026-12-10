<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Continuidade pedagógica (E13, EE19; docs/domain-model.md §10.19): «Continuar um
 * objetivo» de um acompanhamento terminado cria um objetivo NOVO no acompanhamento em
 * vigor, com o texto copiado, e guarda aqui de onde veio. O original nunca se move nem se
 * altera: as observações e as revisões ficam nele.
 *
 * ADITIVA: uma coluna nula, sem reescrever nenhuma linha. A chave é `restrict`, como todas
 * as de `student_goals` — um objetivo nunca se apaga pela aplicação, e a referência à
 * origem é história.
 *
 * Com continuações gravadas a reversão RECUSA-SE: a coluna é o único registo da ligação.
 * O rollback é só de código.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('student_goals', 'continued_from_goal_id')) {
            return;
        }

        Schema::table('student_goals', function (Blueprint $table): void {
            $table->foreignId('continued_from_goal_id')->nullable()->after('accompaniment_id')->constrained('student_goals')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('student_goals', 'continued_from_goal_id')) {
            return;
        }

        if (DB::table('student_goals')->whereNotNull('continued_from_goal_id')->exists()) {
            throw new RuntimeException(
                'Há objetivos continuados gravados: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        Schema::table('student_goals', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('continued_from_goal_id');
        });
    }
};
