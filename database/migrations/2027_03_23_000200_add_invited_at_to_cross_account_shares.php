<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Quando saiu o CONVITE por email a quem não tem conta (docs/partilha-de-materiais-entre-contas.md,
 * «Convites a quem não tem conta»). Nulo em todas as partilhas que não levaram convite — todas as
 * existentes. Serve só os limites de quem convida (por dia, à espera, por endereço) e a suspensão por
 * recusas; NUNCA sai para quem enviou, que não pode saber se o endereço tinha conta.
 *
 * O token do convite usa a coluna `token_hash`, que já existe (só o hash).
 *
 * ADITIVA, sem backfill. A reversão RECUSA-SE com convites registados: sem a data, os limites de quem
 * convida deixariam de contar os que já saíram. O rollback é só de código.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cross_account_shares', function (Blueprint $table): void {
            $table->timestamp('invited_at')->nullable()->after('token_hash');
            $table->index(['sender_id', 'invited_at'], 'cross_account_shares_invited_idx');
            $table->index(['email_hash', 'invited_at'], 'cross_account_shares_invited_email_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('cross_account_shares', 'invited_at') && DB::table('cross_account_shares')->whereNotNull('invited_at')->exists()) {
            throw new RuntimeException('cross_account_shares tem convites registados (invited_at): a migration não é reversível com dados. O rollback é só de código.');
        }

        Schema::table('cross_account_shares', function (Blueprint $table): void {
            $table->dropIndex('cross_account_shares_invited_idx');
            $table->dropIndex('cross_account_shares_invited_email_idx');
            $table->dropColumn('invited_at');
        });
    }
};
