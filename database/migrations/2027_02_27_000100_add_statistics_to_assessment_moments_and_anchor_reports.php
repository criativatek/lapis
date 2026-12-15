<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Relatórios sobre um momento consolidado (M5; docs/domain-model.md §10.8).
 *
 * Aditiva e sem reescrever nenhuma linha:
 *
 *  - `assessment_moments.statistics` e `statistics_hash`: a leitura estatística da turma
 *    congelada na consolidação, com a forma da fotografia de uma avaliação intercalar, e o
 *    seu hash canónico — como `synthesis`/`synthesis_hash`. Os dois nulos, ou os dois
 *    preenchidos. Os momentos que já existem ficam sem ela, e nada a reconstrói depois;
 *  - `reports.assessment_moment_id`: a VERSÃO concreta do momento em que o relatório se
 *    apoia, nula, sem cascata (um momento com relatórios não se apaga por baixo deles).
 *
 * O CHECK só existe em MySQL/MariaDB; o SQLite dos testes não o aplica e o serviço
 * garante a mesma invariante.
 *
 * `down()` recusa-se, sem alterar nada, se houver relatórios ancorados ou leituras
 * guardadas: apagá-las seria destruir história. O rollback é só de código.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('assessment_moments', 'statistics')) {
            Schema::table('assessment_moments', function (Blueprint $table): void {
                $table->json('statistics')->nullable()->after('synthesis_hash');
                $table->char('statistics_hash', 64)->nullable()->after('statistics');
            });

            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                DB::statement(
                    'ALTER TABLE assessment_moments ADD CONSTRAINT assessment_moments_statistics_check '
                    .'CHECK ((statistics IS NULL AND statistics_hash IS NULL) OR (statistics IS NOT NULL AND statistics_hash IS NOT NULL))',
                );
            }
        }

        if (! Schema::hasColumn('reports', 'assessment_moment_id')) {
            Schema::table('reports', function (Blueprint $table): void {
                $table->foreignId('assessment_moment_id')->nullable()->after('interim_assessment_id')
                    ->constrained('assessment_moments')->restrictOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('reports', 'assessment_moment_id')
            && DB::table('reports')->whereNotNull('assessment_moment_id')->exists()) {
            throw new RuntimeException(
                'Não é possível reverter: existem relatórios apoiados num momento de consolidação. Nenhum é apagado nem alterado por esta migração.',
            );
        }

        if (Schema::hasColumn('assessment_moments', 'statistics')
            && DB::table('assessment_moments')->whereNotNull('statistics')->exists()) {
            throw new RuntimeException(
                'Não é possível reverter: existem momentos de consolidação com a leitura estatística guardada. Nenhum é apagado nem alterado por esta migração.',
            );
        }

        if (Schema::hasColumn('reports', 'assessment_moment_id')) {
            Schema::table('reports', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('assessment_moment_id');
            });
        }

        if (Schema::hasColumn('assessment_moments', 'statistics')) {
            $driver = DB::connection()->getDriverName();

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $drop = $driver === 'mysql' ? 'DROP CHECK' : 'DROP CONSTRAINT';
                DB::statement("ALTER TABLE assessment_moments {$drop} assessment_moments_statistics_check");
            }

            Schema::table('assessment_moments', function (Blueprint $table): void {
                $table->dropColumn(['statistics', 'statistics_hash']);
            });
        }
    }
};
