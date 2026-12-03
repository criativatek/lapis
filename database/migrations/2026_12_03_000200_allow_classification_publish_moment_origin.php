<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nova origem dos momentos de consolidação: `classification_publish`.
 *
 * Publicar as classificações de um período é uma confirmação formal do
 * professor e passa a consolidar o final desse período (product-direction
 * §3.2.5) — sem segunda operação. A migração que criou a tabela é imutável;
 * esta só substitui o CHECK da origem. Só existe em MySQL/MariaDB, como os
 * restantes CHECKs da tabela; o SQLite dos testes não os aplica.
 *
 * `down()` repõe o CHECK anterior e FALHA, de propósito, se já houver momentos
 * com a origem nova: reescrever-lhes a origem seria falsificar o registo.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replaceCheck("origin IN ('evaluation_sheet', 'inovar_export', 'interim_assessment', 'classification_publish')");
    }

    public function down(): void
    {
        $this->replaceCheck("origin IN ('evaluation_sheet', 'inovar_export', 'interim_assessment')");
    }

    protected function replaceCheck(string $expression): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE assessment_moments DROP CHECK assessment_moments_origin_check');
        } elseif ($driver === 'mariadb') {
            DB::statement('ALTER TABLE assessment_moments DROP CONSTRAINT assessment_moments_origin_check');
        } else {
            return;
        }

        DB::statement("ALTER TABLE assessment_moments ADD CONSTRAINT assessment_moments_origin_check CHECK ({$expression})");
    }
};
