<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quem pagou cada chamada (ADR-0024). Aditiva: as linhas existentes são todas da
 * plataforma. `budget_exempt` continua a marcar as contas excecionadas, que são
 * pagas pela plataforma; `funding_source` distingue apenas o dinheiro da
 * plataforma do do próprio professor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_usage_events', function (Blueprint $table): void {
            $table->string('funding_source', 16)->default('platform');
            $table->foreignId('personal_connection_id')->nullable()
                ->constrained('ai_personal_connections', indexName: 'ai_usage_connection_fk')->nullOnDelete();
            // O custo comunicado pelo fornecedor pessoal, informativo: nunca entra no orçamento.
            $table->unsignedBigInteger('reported_cost_micros')->nullable();
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE ai_usage_events ADD CONSTRAINT ai_usage_funding_check CHECK (funding_source in ('platform', 'personal'))");
        }
    }

    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE ai_usage_events DROP CONSTRAINT ai_usage_funding_check');
        }

        Schema::table('ai_usage_events', function (Blueprint $table): void {
            // Em SQLite a chave sai com a coluna; o nome explícito só existe em MySQL.
            $table->dropForeign(DB::connection()->getDriverName() === 'sqlite' ? ['personal_connection_id'] : 'ai_usage_connection_fk');
            $table->dropColumn(['funding_source', 'personal_connection_id', 'reported_cost_micros']);
        });
    }
};
