<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Horário, calendário e concretização dos pedidos de colaboração (E14-3, E14-4, E14-5;
 * docs/domain-model.md §10.23).
 *
 * 1. O MOMENTO do pedido (E14-3), opcional: `moment_on` (o dia) e, opcionalmente,
 *    `moment_starts_at`/`moment_ends_at` (o intervalo de horas, sempre os dois). Quem pede
 *    indica-o — ou propõe-se a data do elemento de avaliação de onde o pedido parte —, e quem
 *    recebe vê, só para si, se tem aula ou apoio nesse momento. O calendário de quem assumiu
 *    mostra o compromisso nesse dia (E14-4: informação derivada, nunca um acontecimento).
 *
 * 2. A CONCRETIZAÇÃO (E14-5), opcional, escrita ao concluir: `completed_on` (o dia em que a
 *    intervenção ocorreu, não futuro) e `completed_session_id` (uma sessão de apoio DE QUEM
 *    CONCLUI, com o aluno entre os participantes). Concluir continua a não criar nada. A chave
 *    da sessão é `nullOnDelete`: eliminar a sessão nunca é bloqueado por um pedido.
 *
 * 3. Um tipo de evento novo na lista fechada (CHECK, só em MySQL/MariaDB): `moment_changed`
 *    (quem pede alterou, definiu ou retirou o momento; não muda o estado).
 *
 * ADITIVA: colunas nulas e uma lista mais larga; nenhuma linha existente é reescrita (os
 * pedidos que já existem ficam sem momento e sem concretização registada). Correr `up()` duas
 * vezes não faz nada de novo.
 *
 * A reversão RECUSA-SE com dados nas colunas novas ou eventos `moment_changed` gravados: são o
 * único registo deles. O rollback é só de código.
 */
return new class extends Migration
{
    private const PREVIOUS_TYPES = "'created','marked_sent','accepted','unavailable','alternative_proposed','alternative_accepted','answered','completed','withdrawn','follow_up','commitment_cancelled','due_changed'";

    private const NEW_TYPES = ['moment_changed'];

    private const TYPE_CHECK = 'collaboration_request_events_type_check';

    private const MOMENT_CHECK = 'collaboration_requests_moment_check';

    private const COLUMNS = ['moment_on', 'moment_starts_at', 'moment_ends_at', 'completed_on', 'completed_session_id'];

    public function up(): void
    {
        if (! Schema::hasColumn('collaboration_requests', 'moment_on')) {
            Schema::table('collaboration_requests', function (Blueprint $table): void {
                $table->date('moment_on')->nullable()->after('due_on');
                $table->time('moment_starts_at')->nullable()->after('moment_on');
                $table->time('moment_ends_at')->nullable()->after('moment_starts_at');
            });
        }

        if (! Schema::hasColumn('collaboration_requests', 'completed_on')) {
            Schema::table('collaboration_requests', function (Blueprint $table): void {
                $table->date('completed_on')->nullable()->after('completed_accompaniment_id');
                $table->foreignId('completed_session_id')->nullable()->after('completed_on')
                    ->constrained('timetable_activity_sessions')->nullOnDelete();
            });
        }

        if ($this->checksApply()) {
            $this->dropCheck('collaboration_requests', self::MOMENT_CHECK);
            // As horas vão sempre as duas, com o dia, e o fim depois do início.
            DB::statement('ALTER TABLE collaboration_requests ADD CONSTRAINT '.self::MOMENT_CHECK.' CHECK ('
                .'(moment_starts_at IS NULL AND moment_ends_at IS NULL) OR '
                .'(moment_on IS NOT NULL AND moment_starts_at IS NOT NULL AND moment_ends_at IS NOT NULL AND moment_ends_at > moment_starts_at))');

            $this->dropCheck('collaboration_request_events', self::TYPE_CHECK);
            $this->addTypeCheck(self::PREVIOUS_TYPES.",'".implode("','", self::NEW_TYPES)."'");
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('collaboration_requests', 'moment_on')) {
            return;
        }

        $hasData = DB::table('collaboration_requests')->where(function ($query): void {
            foreach (self::COLUMNS as $column) {
                $query->orWhereNotNull($column);
            }
        })->exists();

        if ($hasData || DB::table('collaboration_request_events')->whereIn('type', self::NEW_TYPES)->exists()) {
            throw new RuntimeException(
                'Há pedidos com momento ou concretização registados, ou eventos de alteração do momento: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        if ($this->checksApply()) {
            $this->dropCheck('collaboration_requests', self::MOMENT_CHECK);
            $this->dropCheck('collaboration_request_events', self::TYPE_CHECK);
            $this->addTypeCheck(self::PREVIOUS_TYPES);
        }

        Schema::table('collaboration_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('completed_session_id');
        });

        Schema::table('collaboration_requests', function (Blueprint $table): void {
            $table->dropColumn(['moment_on', 'moment_starts_at', 'moment_ends_at', 'completed_on']);
        });
    }

    private function checksApply(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function addTypeCheck(string $types): void
    {
        DB::statement('ALTER TABLE collaboration_request_events ADD CONSTRAINT '.self::TYPE_CHECK." CHECK (type IN ({$types}))");
    }

    private function dropCheck(string $table, string $name): void
    {
        $clause = DB::connection()->getDriverName() === 'mariadb' ? 'DROP CONSTRAINT' : 'DROP CHECK';

        try {
            DB::statement("ALTER TABLE {$table} {$clause} {$name}");
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), $name)) {
                throw $exception;
            }
        }
    }
};
