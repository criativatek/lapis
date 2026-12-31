<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Um sexto estado para os pagamentos, `internal_test`: um pedido de transferência
 * que foi um ensaio da própria equipa. Nunca é receita, nunca se confirma, e fica
 * fora dos indicadores e dos alertas (`PaymentStatus::InternalTest`).
 *
 * Migração aditiva: só alarga a regra de estados da base de dados (CHECK, só em
 * MySQL/MariaDB) e acrescenta uma regra nova, `subscription_payments_internal_test_check`:
 * uma linha marcada como teste nunca tem data de pagamento. A regra não fala de
 * `organization_subscription_id` de propósito: o MySQL recusa uma CHECK sobre uma
 * coluna com ação referencial (`nullOnDelete`); essa garantia fica na ação que marca.
 *
 * IDEMPOTENTE, e só com sintaxe de MySQL 8.0.19+ (e 9.x), como a migração dos pedidos
 * de acesso experimental retirados: lê a regra atual em `information_schema` e só a
 * troca se ainda não for a pretendida. Se uma execução anterior falhou entre retirar
 * e criar, só a cria.
 *
 * Reversível enquanto nenhum pagamento estiver marcado como teste interno. Com
 * marcados, recusa-se a reverter antes de qualquer DDL: a regra antiga não os
 * aceitaria, e um teste interno nunca muda de estado.
 */
return new class extends Migration
{
    private const TABLE = 'subscription_payments';

    private const STATUS_CHECK = 'subscription_payments_status_check';

    private const TEST_CHECK = 'subscription_payments_internal_test_check';

    public function up(): void
    {
        if (! $this->enforcesChecks()) {
            return;
        }

        $this->ensureStatusCheck(withInternalTest: true);

        if ($this->clauseOf(self::TEST_CHECK) === null) {
            DB::statement('ALTER TABLE '.self::TABLE.' ADD CONSTRAINT '.self::TEST_CHECK
                ." CHECK (status <> 'internal_test' OR paid_at IS NULL)");
        }
    }

    public function down(): void
    {
        if (DB::table(self::TABLE)->where('status', 'internal_test')->exists()) {
            throw new RuntimeException('Cannot revert: subscription_payments has payments marked as internal tests.');
        }

        if (! $this->enforcesChecks()) {
            return;
        }

        if ($this->clauseOf(self::TEST_CHECK) !== null) {
            $this->dropCheck(self::TEST_CHECK);
        }

        $this->ensureStatusCheck(withInternalTest: false);
    }

    private function enforcesChecks(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    /** Deixa a regra de estados como pretendida, mexendo só no que for preciso. */
    private function ensureStatusCheck(bool $withInternalTest): void
    {
        $clause = $this->clauseOf(self::STATUS_CHECK);

        if ($clause !== null && str_contains($clause, 'internal_test') === $withInternalTest) {
            return;
        }

        if ($clause !== null) {
            $this->dropCheck(self::STATUS_CHECK);
        }

        $states = $withInternalTest
            ? "'pending','paid','failed','refunded','cancelled','internal_test'"
            : "'pending','paid','failed','refunded','cancelled'";

        DB::statement('ALTER TABLE '.self::TABLE.' ADD CONSTRAINT '.self::STATUS_CHECK." CHECK (status IN ({$states}))");
    }

    private function dropCheck(string $name): void
    {
        // MySQL (8.0.19+) tem `DROP CHECK`; MariaDB, `DROP CONSTRAINT`.
        DB::statement(DB::connection()->getDriverName() === 'mariadb'
            ? 'ALTER TABLE '.self::TABLE.' DROP CONSTRAINT '.$name
            : 'ALTER TABLE '.self::TABLE.' DROP CHECK '.$name);
    }

    /** A cláusula atual de uma regra desta tabela, ou null se não existir. */
    private function clauseOf(string $name): ?string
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
            [$name, self::TABLE, 'CHECK'],
        );

        return $row === null ? null : (string) $row->clause;
    }
};
