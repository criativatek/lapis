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

        $this->replaceStatusCheck("'pending','approved','declined','cancelled','withdrawn'");
    }

    public function down(): void
    {
        if (DB::table('experimental_access_requests')->where('status', 'withdrawn')->exists()) {
            throw new RuntimeException('Cannot revert: experimental_access_requests has withdrawn requests.');
        }

        if (! $this->enforcesChecks()) {
            return;
        }

        $this->replaceStatusCheck("'pending','approved','declined','cancelled'");
    }

    private function enforcesChecks(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /**
     * Troca a regra num só `ALTER TABLE`: não há um instante sem regra de estados, e uma falha a meio
     * não deixa a tabela sem ela. MySQL (8.0.19+) tem `DROP CHECK`; MariaDB, `DROP CONSTRAINT`.
     */
    private function replaceStatusCheck(string $states): void
    {
        $drop = DB::connection()->getDriverName() === 'mariadb' ? 'DROP CONSTRAINT' : 'DROP CHECK';

        DB::statement("ALTER TABLE experimental_access_requests {$drop} ea_requests_status_check, ADD CONSTRAINT ea_requests_status_check CHECK (status IN ({$states}))");
    }
};
