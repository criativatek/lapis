<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A REDAÇÃO PELA QUAL UMA IMPORTAÇÃO DA CARACTERIZAÇÃO FOI LIDA.
 *
 * As letras das medidas («MU b)», «MA c)») mudaram com a nova redação do
 * diploma: a mesma letra nomeia medidas diferentes conforme o documento é
 * anterior ou posterior. A importação passa a guardar, no lote e em cada
 * medida de origem, o código da redação pela qual o ficheiro foi lido — a que
 * a pré-visualização mostrou e o professor confirmou —, para que essa leitura
 * fique registada ao lado do texto original (`raw_token`) e não tenha de ser
 * deduzida mais tarde.
 *
 * ADITIVA E SEM PREENCHER O PASSADO. As linhas existentes ficam a NULL: foram
 * lidas pela redação em vigor no dia da confirmação, e isso não se reescreve
 * aqui. Nenhum valor existente muda.
 *
 * IDEMPOTENTE nas duas direções, coluna a coluna.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = ['characterisation_import_batches', 'enrollment_characterisation_source_measures'];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            if (Schema::hasColumn($tableName, 'legal_framework_code')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) {
                $table->string('legal_framework_code', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $tableName) {
            if (! Schema::hasColumn($tableName, 'legal_framework_code')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) {
                $table->dropColumn('legal_framework_code');
            });
        }
    }
};
