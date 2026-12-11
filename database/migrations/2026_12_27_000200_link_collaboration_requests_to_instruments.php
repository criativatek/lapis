<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Articulação dos pedidos de colaboração com a avaliação (E14; docs/domain-model.md §10.23).
 *
 * 1. `collaboration_requests.instrument_id` — o elemento de avaliação de onde o pedido
 *    partiu (opcional). Como a medida (`intervention_id`), é só para quem pede se orientar:
 *    quem recebe nunca o lê. A chave é `nullOnDelete`: eliminar um elemento de avaliação
 *    NUNCA é bloqueado por um pedido — o pedido fica, sem a ligação.
 *
 * 2. Dois tipos de evento novos, na lista fechada de `collaboration_request_events.type`
 *    (CHECK, só em MySQL/MariaDB): `commitment_cancelled` (quem assumiu desiste do
 *    compromisso) e `due_changed` (quem pede altera ou retira o prazo).
 *
 * ADITIVA: uma coluna nula e uma lista mais larga; nenhuma linha existente é reescrita.
 * Correr `up()` duas vezes não faz nada de novo.
 *
 * A reversão RECUSA-SE com ligações a elementos ou eventos dos tipos novos gravados: a
 * coluna é o único registo da ligação e a lista antiga não aceitaria esses eventos. O
 * rollback é só de código.
 */
return new class extends Migration
{
    private const LEGACY_TYPES = "'created','marked_sent','accepted','unavailable','alternative_proposed','alternative_accepted','answered','completed','withdrawn','follow_up'";

    private const NEW_TYPES = ['commitment_cancelled', 'due_changed'];

    private const CHECK = 'collaboration_request_events_type_check';

    public function up(): void
    {
        if (! Schema::hasColumn('collaboration_requests', 'instrument_id')) {
            Schema::table('collaboration_requests', function (Blueprint $table): void {
                $table->foreignId('instrument_id')->nullable()->after('intervention_id')->constrained('instruments')->nullOnDelete();
            });
        }

        $this->dropCheck();
        $this->addCheck(self::LEGACY_TYPES.",'".implode("','", self::NEW_TYPES)."'");
    }

    public function down(): void
    {
        if (! Schema::hasColumn('collaboration_requests', 'instrument_id')) {
            return;
        }

        if (DB::table('collaboration_requests')->whereNotNull('instrument_id')->exists()
            || DB::table('collaboration_request_events')->whereIn('type', self::NEW_TYPES)->exists()) {
            throw new RuntimeException(
                'Há pedidos ligados a elementos de avaliação ou eventos de prazo/compromisso gravados: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        $this->dropCheck();
        $this->addCheck(self::LEGACY_TYPES);

        Schema::table('collaboration_requests', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('instrument_id');
        });
    }

    private function addCheck(string $types): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE collaboration_request_events ADD CONSTRAINT '.self::CHECK." CHECK (type IN ({$types}))");
        }
    }

    private function dropCheck(): void
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        $clause = $driver === 'mariadb' ? 'DROP CONSTRAINT' : 'DROP CHECK';

        try {
            DB::statement("ALTER TABLE collaboration_request_events {$clause} ".self::CHECK);
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), self::CHECK)) {
                throw $exception;
            }
        }
    }
};
