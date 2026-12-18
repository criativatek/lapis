<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Os tipos de pedido de colaboração (0.303.0): seis categorias atuais, mais os cinco tipos
 * anteriores como HISTÓRICOS. Nenhum dado é convertido — as linhas existentes ficam com o
 * tipo que tinham — e a lista fechada da base passa a admitir os onze valores.
 *
 * `kind_other` é a especificação de quem escolhe «Outros»: texto cifrado como a finalidade,
 * nulo em qualquer outro tipo. Nos dois domínios (pedidos internos e pedidos diretos).
 *
 * O `down()` repõe a lista antiga e retira a coluna; falha, de propósito, se já existirem
 * pedidos com um tipo novo (a lista antiga não os admite).
 */
return new class extends Migration
{
    private const OLD = "'observation','consultation','support','collaboration','needs_appraisal','assessment_adaptations'";

    private const WIDE = "'observation','consultation','support','collaboration','needs_appraisal','assessment_adaptations','observation_monitoring','reflection_advice','direct_intervention','communication_documentation','other'";

    /** @var array<string, string> tabela => nome da restrição */
    private const CHECKS = [
        'collaboration_requests' => 'collaboration_requests_kind_check',
        'direct_collaboration_requests' => 'direct_collaboration_requests_kind_check',
    ];

    public function up(): void
    {
        foreach (array_keys(self::CHECKS) as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'kind_other')) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->text('kind_other')->nullable()->after('kind');
                });
            }
        }

        $this->replaceChecks(self::WIDE);
    }

    public function down(): void
    {
        $this->replaceChecks(self::OLD);

        foreach (array_keys(self::CHECKS) as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'kind_other')) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->dropColumn('kind_other');
                });
            }
        }
    }

    private function replaceChecks(string $values): void
    {
        // O SQLite dos testes não aplica listas fechadas; os pedidos validam em qualquer motor.
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (self::CHECKS as $table => $name) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $exists = DB::table('information_schema.table_constraints')
                ->where('table_schema', DB::connection()->getDatabaseName())
                ->where('table_name', $table)
                ->where('constraint_name', $name)
                ->exists();

            if ($exists) {
                DB::statement("ALTER TABLE {$table} DROP CHECK {$name}");
            }

            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK (kind IN ({$values}))");
        }
    }
};
