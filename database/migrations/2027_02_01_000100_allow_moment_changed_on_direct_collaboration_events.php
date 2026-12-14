<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * ALTERAR O MOMENTO DE UM PEDIDO DIRETO depois de enviado (0.262.0;
 * docs/colaboracao-entre-contas-pessoais.md, «Integração nos contextos»): a lista fechada dos
 * eventos dos pedidos diretos (CHECK, só em MySQL/MariaDB) passa a aceitar `moment_changed`, o
 * mesmo evento dos pedidos internos.
 *
 * NÃO ESCREVE EM NENHUMA LINHA: só alarga a lista. Repetir `up()` deixa a mesma lista. A reversão
 * RECUSA-SE com eventos `moment_changed` gravados. O rollback é só de código.
 */
return new class extends Migration
{
    private const CHECK = 'direct_collaboration_events_type_check';

    private const PREVIOUS = "'created','accepted','unavailable','alternative_proposed','alternative_accepted','answered','completed','withdrawn','follow_up','commitment_cancelled','due_changed','student_changed'";

    public function up(): void
    {
        $this->replace(self::PREVIOUS.",'moment_changed'");
    }

    public function down(): void
    {
        if (DB::table('direct_collaboration_request_events')->where('type', 'moment_changed')->exists()) {
            throw new RuntimeException('Há eventos de alteração do momento em pedidos diretos: a migration não é reversível com dados. O rollback é só de código.');
        }

        $this->replace(self::PREVIOUS);
    }

    private function replace(string $types): void
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        try {
            DB::statement('ALTER TABLE direct_collaboration_request_events '.($driver === 'mariadb' ? 'DROP CONSTRAINT ' : 'DROP CHECK ').self::CHECK);
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), self::CHECK)) {
                throw $exception;
            }
        }

        DB::statement('ALTER TABLE direct_collaboration_request_events ADD CONSTRAINT '.self::CHECK." CHECK (type IN ({$types}))");
    }
};
