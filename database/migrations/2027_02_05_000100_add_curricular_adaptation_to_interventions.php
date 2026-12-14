<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * EE06, parte 1 (docs/domain-model.md §10.14): o CONTEÚDO de uma adaptação curricular
 * (não significativa ou significativa) e a ligação de uma medida aos objetivos individuais.
 *
 * TRÊS COLUNAS NULAS em `interventions`, e não uma tabela 1:1: o conteúdo é da medida, uma só
 * vez, e segue-a sem código próprio onde ela for (continuar num acompanhamento novo, transição,
 * eliminar, recuperar). O quarto elemento, «Estratégias e recursos», é a `strategy_label` que
 * já existia. Texto CIFRADO em repouso (`encrypted`), por isso `text`.
 *
 * ADITIVA: nenhuma linha existente é escrita; todas as medidas ficam com as três colunas nulas
 * e sem ligações. Idempotente.
 */
return new class extends Migration
{
    private const COLUMNS = ['curricular_changes', 'curricular_expectations', 'curricular_assessment'];

    public function up(): void
    {
        $missing = array_values(array_filter(self::COLUMNS, fn (string $column): bool => ! Schema::hasColumn('interventions', $column)));

        if ($missing !== []) {
            Schema::table('interventions', function (Blueprint $table) use ($missing): void {
                foreach ($missing as $column) {
                    $table->text($column)->nullable();
                }
            });
        }

        if (! Schema::hasTable('intervention_student_goals')) {
            Schema::create('intervention_student_goals', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('intervention_id')->constrained('interventions', 'id', 'isg_intervention_fk')->cascadeOnDelete();
                $table->foreignId('student_goal_id')->constrained('student_goals', 'id', 'isg_goal_fk')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['intervention_id', 'student_goal_id'], 'intervention_student_goals_unique');
                $table->index('student_goal_id', 'intervention_student_goals_goal_idx');
            });
        }
    }

    /**
     * Com conteúdo ou ligações gravados a reversão RECUSA-SE: são a única cópia. O rollback é
     * só de código.
     */
    public function down(): void
    {
        $present = array_values(array_filter(self::COLUMNS, fn (string $column): bool => Schema::hasColumn('interventions', $column)));

        $hasContent = $present !== [] && DB::table('interventions')
            ->where(function ($query) use ($present): void {
                foreach ($present as $column) {
                    $query->orWhereNotNull($column);
                }
            })
            ->exists();

        if ($hasContent || (Schema::hasTable('intervention_student_goals') && DB::table('intervention_student_goals')->exists())) {
            throw new RuntimeException(
                'Há adaptações curriculares descritas ou medidas ligadas a objetivos: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        Schema::dropIfExists('intervention_student_goals');

        if ($present !== []) {
            Schema::table('interventions', function (Blueprint $table) use ($present): void {
                $table->dropColumn($present);
            });
        }
    }
};
