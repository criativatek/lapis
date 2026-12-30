<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * O professor pode retirar o próprio pedido de acesso experimental enquanto está pendente: um quinto
 * estado, `withdrawn`. Migração aditiva: só alarga a regra de estados da base de dados (CHECK, só em
 * MySQL/MariaDB). A regra da chave de pendente (`ea_requests_pending_check`) não muda: um retirado
 * não está pendente, por isso tem `pending_module_key` a NULL como os outros estados fechados.
 *
 * Reversível enquanto nenhum pedido tiver sido retirado. Com retirados, recusa-se a reverter: a regra
 * antiga não os aceitaria, e um pedido nunca muda de estado depois de fechado.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->enforcesChecks()) {
            return;
        }

        $this->dropStatusCheck();
        DB::statement("ALTER TABLE experimental_access_requests ADD CONSTRAINT ea_requests_status_check CHECK (status IN ('pending','approved','declined','cancelled','withdrawn'))");
    }

    public function down(): void
    {
        if (DB::table('experimental_access_requests')->where('status', 'withdrawn')->exists()) {
            throw new RuntimeException('Cannot revert: experimental_access_requests has withdrawn requests.');
        }

        if (! $this->enforcesChecks()) {
            return;
        }

        $this->dropStatusCheck();
        DB::statement("ALTER TABLE experimental_access_requests ADD CONSTRAINT ea_requests_status_check CHECK (status IN ('pending','approved','declined','cancelled'))");
    }

    private function enforcesChecks(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function dropStatusCheck(): void
    {
        // MySQL (8.0.19+) tem `DROP CHECK`; MariaDB, `DROP CONSTRAINT`.
        DB::statement(DB::connection()->getDriverName() === 'mariadb'
            ? 'ALTER TABLE experimental_access_requests DROP CONSTRAINT ea_requests_status_check'
            : 'ALTER TABLE experimental_access_requests DROP CHECK ea_requests_status_check');
    }
};
