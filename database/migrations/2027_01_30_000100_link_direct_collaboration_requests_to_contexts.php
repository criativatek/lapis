<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A colaboração direta entre contas pessoais nos CONTEXTOS DE ORIGEM (0.260.0;
 * docs/colaboracao-entre-contas-pessoais.md, «Integração nos contextos (0.260.0)»; docs/domain-model.md §10.23).
 *
 * 1. O MOMENTO do pedido direto (como o dos pedidos internos, E14-3): `moment_on` (o dia) e,
 *    opcionalmente, `moment_starts_at`/`moment_ends_at` (o intervalo de horas, sempre os dois),
 *    no ENVELOPE — é texto escrito por quem pede para as duas partes lerem, como o prazo. Quem
 *    recebe vê, só para si, se tem aula ou apoio nesse momento (calculado do SEU horário).
 *
 * 2. A LIGAÇÃO LOCAL (`direct_collaboration_request_links`; secção 3, ponto 2 do desenho): liga
 *    um pedido direto ao aluno, à medida e ao elemento de avaliação de onde partiu — DENTRO DA
 *    ORGANIZAÇÃO DE QUEM PEDE (`organization_id`), que é a única que a lê. O envelope continua
 *    sem `organization_id` e sem chaves para dados de organizações: quem recebe nunca lê esta
 *    linha nem nada da outra conta. Uma ligação por pedido. O aluno é obrigatório (todos os
 *    pontos de entrada partem de um aluno) e `restrict` (os alunos não se apagam); a medida e o
 *    elemento são `nullOnDelete`: apagar uma medida ou um elemento nunca é bloqueado por um
 *    pedido, e o pedido continua.
 *
 * ADITIVA: colunas nulas e uma tabela nova. NENHUMA LINHA EXISTENTE É REESCRITA (os pedidos
 * diretos que já existem ficam sem momento e sem ligação). Correr `up()` duas vezes não faz nada
 * de novo. CHECK (só em MySQL/MariaDB): as horas do momento vão as duas, com o dia, e o fim
 * depois do início.
 *
 * A reversão RECUSA-SE com momentos ou ligações gravados: são o único registo deles. O rollback
 * é só de código.
 */
return new class extends Migration
{
    private const MOMENT_CHECK = 'direct_collaboration_requests_moment_check';

    private const MOMENT_COLUMNS = ['moment_on', 'moment_starts_at', 'moment_ends_at'];

    public function up(): void
    {
        if (! Schema::hasColumn('direct_collaboration_requests', 'moment_on')) {
            Schema::table('direct_collaboration_requests', function (Blueprint $table): void {
                $table->date('moment_on')->nullable()->after('due_on');
                $table->time('moment_starts_at')->nullable()->after('moment_on');
                $table->time('moment_ends_at')->nullable()->after('moment_starts_at');
            });
        }

        if (! Schema::hasTable('direct_collaboration_request_links')) {
            Schema::create('direct_collaboration_request_links', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                // Nomes explícitos: os gerados passam dos 64 carateres que o MySQL aceita.
                $table->foreignId('direct_collaboration_request_id')->unique('direct_collaboration_links_request_unique')
                    ->constrained('direct_collaboration_requests', 'id', 'direct_collaboration_links_request_fk')->restrictOnDelete();
                $table->foreignId('student_id')->constrained('students', 'id', 'direct_collaboration_links_student_fk')->restrictOnDelete();
                $table->foreignId('intervention_id')->nullable()->constrained('interventions', 'id', 'direct_collaboration_links_intervention_fk')->nullOnDelete();
                $table->foreignId('instrument_id')->nullable()->constrained('instruments', 'id', 'direct_collaboration_links_instrument_fk')->nullOnDelete();
                $table->timestamps();

                $table->index(['organization_id', 'student_id'], 'direct_collaboration_links_student_idx');
                $table->index(['organization_id', 'intervention_id'], 'direct_collaboration_links_intervention_idx');
                $table->index(['organization_id', 'instrument_id'], 'direct_collaboration_links_instrument_idx');
            });
        }

        if ($this->checksApply()) {
            $this->dropCheck();
            DB::statement('ALTER TABLE direct_collaboration_requests ADD CONSTRAINT '.self::MOMENT_CHECK.' CHECK ('
                .'(moment_starts_at IS NULL AND moment_ends_at IS NULL) OR '
                .'(moment_on IS NOT NULL AND moment_starts_at IS NOT NULL AND moment_ends_at IS NOT NULL AND moment_ends_at > moment_starts_at))');
        }
    }

    public function down(): void
    {
        $hasMoments = Schema::hasColumn('direct_collaboration_requests', 'moment_on')
            && DB::table('direct_collaboration_requests')->where(function ($query): void {
                foreach (self::MOMENT_COLUMNS as $column) {
                    $query->orWhereNotNull($column);
                }
            })->exists();

        $hasLinks = Schema::hasTable('direct_collaboration_request_links')
            && DB::table('direct_collaboration_request_links')->exists();

        if ($hasMoments || $hasLinks) {
            throw new RuntimeException(
                'Há pedidos diretos com momento ou ligados a um contexto de origem: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        Schema::dropIfExists('direct_collaboration_request_links');

        if (Schema::hasColumn('direct_collaboration_requests', 'moment_on')) {
            if ($this->checksApply()) {
                $this->dropCheck();
            }

            Schema::table('direct_collaboration_requests', function (Blueprint $table): void {
                $table->dropColumn(self::MOMENT_COLUMNS);
            });
        }
    }

    private function checksApply(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function dropCheck(): void
    {
        $clause = DB::connection()->getDriverName() === 'mariadb' ? 'DROP CONSTRAINT' : 'DROP CHECK';

        try {
            DB::statement('ALTER TABLE direct_collaboration_requests '.$clause.' '.self::MOMENT_CHECK);
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), self::MOMENT_CHECK)) {
                throw $exception;
            }
        }
    }
};
