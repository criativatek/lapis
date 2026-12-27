<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A fração exata de uma classificação que veio de uma grelha: pontos obtidos sobre a cotação
 * aplicável (14,50 em 30). A coluna `score` continua a guardar o valor na escala da prova, a duas
 * casas; o cálculo usa a fração quando existe, para que 14/30 e 14,5/30 com pesos iguais deem 9,5
 * exatos. Uma classificação lançada à mão não tem fração. Aditiva: nada existente muda.
 */
return new class extends Migration
{
    private const TABLES = ['higher_education_component_scores', 'higher_education_exam_attempts'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->decimal('raw_points', 8, 2)->nullable()->after('score');
                $table->decimal('raw_max', 8, 2)->nullable()->after('raw_points');
            });
        }
    }

    public function down(): void
    {
        // Verifica tudo ANTES de alterar seja o que for. O rollback desfaz esta migração primeiro: se
        // as grelhas (a migração anterior) recusassem depois, a base ficava a meio.
        foreach (['higher_education_grid_cells', 'higher_education_grid_students', 'higher_education_grid_items', 'higher_education_grids'] as $name) {
            if (Schema::hasTable($name) && DB::table($name)->exists()) {
                throw new RuntimeException("Cannot roll back the grid migrations: {$name} contains records.");
            }
        }

        foreach (self::TABLES as $name) {
            if (Schema::hasColumn($name, 'raw_points') && DB::table($name)->whereNotNull('raw_points')->exists()) {
                throw new RuntimeException("Cannot drop the exact points of {$name}: they are in use.");
            }
        }

        foreach (self::TABLES as $name) {
            if (Schema::hasColumn($name, 'raw_points')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->dropColumn(['raw_points', 'raw_max']);
                });
            }
        }
    }
};
