<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * O PRAZO DE UM PEDIDO DE TRANSFERÊNCIA PASSA A SER UMA COLUNA DO PEDIDO.
 *
 * Até aqui vivia só em `metadata.expires_at`, escrito na criação e lido por três
 * sítios diferentes. Uma coluna dá-lhe o mesmo estatuto que o valor: escrita uma
 * vez e protegida pela guarda de imutabilidade do modelo (não está na lista do
 * que uma correção pode mexer), e legível pelos alertas sem abrir o JSON.
 *
 * ADITIVA E SEM PREENCHER O PASSADO. Os pedidos já existentes ficam com a coluna
 * a NULL: o prazo que lhes foi comunicado continua em `metadata.expires_at`, e é
 * esse que `SubscriptionPayment::transferExpiresAt()` lê para eles. Nenhuma linha
 * existente é reescrita, e nenhum pedido antigo ganha um prazo que não lhe foi
 * anunciado.
 *
 * IDEMPOTENTE: só cria a coluna (e o índice) se ainda não existir; a descida só a
 * retira se existir. Sem dados perdidos na descida: os pedidos novos guardam o
 * mesmo instante também em `metadata.expires_at`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('subscription_payments', 'expires_at')) {
            return;
        }

        Schema::table('subscription_payments', function (Blueprint $table) {
            // Depois de `paid_at`: as duas datas de que depende o estado de um pedido.
            $table->dateTime('expires_at')->nullable()->after('paid_at');
            $table->index(['status', 'expires_at'], 'subscription_payments_status_expires_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('subscription_payments', 'expires_at')) {
            return;
        }

        Schema::table('subscription_payments', function (Blueprint $table) {
            $table->dropIndex('subscription_payments_status_expires_index');
            $table->dropColumn('expires_at');
        });
    }
};
