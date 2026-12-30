<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * O professor pode retirar o próprio pedido de acesso experimental enquanto está pendente: um quinto
 * estado, `withdrawn`. Migração aditiva: só alarga a regra de estados da base de dados (CHECK, só em
 * MySQL/MariaDB). A regra da chave de pendente (`ea_requests_pending_check`) não muda: um retirado
 * não está pendente, por isso tem `pending_module_key` a NULL como os outros estados fechados.
 *
 * IDEMPOTENTE, e só com sintaxe de MySQL 8.0.19+ (e 9.x): lê a regra atual em `information_schema`
 * e só a troca se ainda não for a pretendida — uma instrução para a retirar (`DROP CHECK`) e outra
 * para a criar. Se uma execução anterior falhou entre as duas (a regra não existe), só a cria; se já
 * aceita `withdrawn`, não faz nada.
 *
 * Reversível enquanto nenhum pedido tiver sido retirado. Com retirados, recusa-se a reverter: a regra
 * antiga não os aceitaria, e um pedido nunca muda de estado depois de fechado.
 */
return new class extends Migration
{
    private const TABLE = 'experimental_access_requests';

    private const CHECK = 'ea_requests_status_check';

    public function up(): void
    {
        if (! $this->enforcesChecks()) {
            return;
        }

        $this->ensureStatusCheck(withWithdrawn: true);
    }

    public function down(): void
    {
        if (DB::table(self::TABLE)->where('status', 'withdrawn')->exists()) {
            throw new RuntimeException('Cannot revert: experimental_access_requests has withdrawn requests.');
        }

        if (! $this->enforcesChecks()) {
            return;
        }

        $this->ensureStatusCheck(withWithdrawn: false);
    }

    private function enforcesChecks(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /** Deixa a regra de estados como pretendida, mexendo só no que for preciso. */
    private function ensureStatusCheck(bool $withWithdrawn): void
    {
        $clause = $this->currentClause();

        if ($clause !== null && str_contains($clause, 'withdrawn') === $withWithdrawn) {
            return;
        }

        if ($clause !== null) {
            // MySQL (8.0.19+) tem `DROP CHECK`; MariaDB, `DROP CONSTRAINT`.
            DB::statement(DB::connection()->getDriverName() === 'mariadb'
                ? 'ALTER TABLE '.self::TABLE.' DROP CONSTRAINT '.self::CHECK
                : 'ALTER TABLE '.self::TABLE.' DROP CHECK '.self::CHECK);
        }

        $states = $withWithdrawn
            ? "'pending','approved','declined','cancelled','withdrawn'"
            : "'pending','approved','declined','cancelled'";

        DB::statement('ALTER TABLE '.self::TABLE.' ADD CONSTRAINT '.self::CHECK." CHECK (status IN ({$states}))");
    }

    /** A cláusula atual da regra de estados desta tabela, ou null se não existir. */
    private function currentClause(): ?string
    {
        $row = DB::selectOne(
            'SELECT cc.CHECK_CLAUSE AS clause
               FROM information_schema.CHECK_CONSTRAINTS cc
               JOIN information_schema.TABLE_CONSTRAINTS tc
                 ON tc.CONSTRAINT_SCHEMA = cc.CONSTRAINT_SCHEMA
                AND tc.CONSTRAINT_NAME = cc.CONSTRAINT_NAME
              WHERE cc.CONSTRAINT_SCHEMA = DATABASE()
                AND cc.CONSTRAINT_NAME = ?
                AND tc.TABLE_NAME = ?
                AND tc.CONSTRAINT_TYPE = ?',
            [self::CHECK, self::TABLE, 'CHECK'],
        );

        return $row === null ? null : (string) $row->clause;
    }
};
