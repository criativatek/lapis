<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Momentos personalizados com intervalo de datas (E08, conclusão): a pauta
 * guardada diz, em colunas, que é a leitura de um INTERVALO — `interval_starts_on`
 * e `interval_ends_on`, as datas literais, inclusivas.
 *
 * O payload congelado já o diz (`payload.interval`); as colunas existem para que
 * as leituras que tomam as pautas por «a pauta da unidade» as possam EXCLUIR POR
 * CONSULTA, sem abrir o JSON de cada uma (EvaluationSheetExport::scopeWithoutCustomInterval).
 *
 * SÓ ALARGAMENTO: duas colunas anuláveis, nenhuma linha existente muda e todas as
 * pautas de hoje ficam com as duas a null — que é exatamente «não é de um
 * intervalo». O CHECK (só em MySQL/MariaDB, como nas tabelas vizinhas; o SQLite
 * dos testes não o aplica e o serviço garante a mesma invariante) diz: ambas nulas
 * ou ambas preenchidas e início ≤ fim.
 *
 * `down()` recusa-se, sem alterar nada, se alguma pauta for de um intervalo:
 * apagar as datas seria transformar, em silêncio, a leitura de um intervalo
 * numa «pauta da unidade».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('evaluation_sheet_exports', function (Blueprint $table): void {
            $table->date('interval_starts_on')->nullable()->after('effective_at');
            $table->date('interval_ends_on')->nullable()->after('interval_starts_on');
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(
                'ALTER TABLE evaluation_sheet_exports ADD CONSTRAINT evaluation_sheet_exports_interval_check '
                .'CHECK ((interval_starts_on IS NULL AND interval_ends_on IS NULL) '
                .'OR (interval_starts_on IS NOT NULL AND interval_ends_on IS NOT NULL AND interval_starts_on <= interval_ends_on))',
            );
        }
    }

    public function down(): void
    {
        if (DB::table('evaluation_sheet_exports')->whereNotNull('interval_starts_on')->exists()) {
            throw new RuntimeException(
                'Não é possível reverter: existem pautas guardadas de momentos personalizados com intervalo de datas. Nenhuma é apagada nem alterada por esta migração.',
            );
        }

        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $drop = $driver === 'mysql' ? 'DROP CHECK' : 'DROP CONSTRAINT';
            DB::statement("ALTER TABLE evaluation_sheet_exports {$drop} evaluation_sheet_exports_interval_check");
        }

        Schema::table('evaluation_sheet_exports', function (Blueprint $table): void {
            $table->dropColumn(['interval_starts_on', 'interval_ends_on']);
        });
    }
};
