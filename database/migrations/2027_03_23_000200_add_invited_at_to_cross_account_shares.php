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
 * `invitation_address_hash`: o índice cego do endereço CANÓNICO a que o convite saiu
 * (`MaterialSharing::invitationAddressHash`, sem `+sufixo` e sem os pontos do Gmail), para o limite por
 * endereço contar as variantes do mesmo endereço. Só nas partilhas que levaram convite.
 *
 * `ended_on_departure`: a partilha terminou porque quem a enviou deixou a instituição do material
 * (CrossAccountShares::endPendingFromDepartingMember). Não conta para a suspensão dos convites: não
 * depende de quem envia.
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
            $table->char('invitation_address_hash', 64)->nullable()->after('invited_at');
            $table->boolean('ended_on_departure')->default(false)->after('revoked_at');
            $table->index(['sender_id', 'invited_at'], 'cross_account_shares_invited_idx');
            $table->index(['invitation_address_hash', 'invited_at'], 'cross_account_shares_invited_address_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('cross_account_shares', 'invited_at') && DB::table('cross_account_shares')->whereNotNull('invited_at')->exists()) {
            throw new RuntimeException('cross_account_shares tem convites registados (invited_at): a migration não é reversível com dados. O rollback é só de código.');
        }

        Schema::table('cross_account_shares', function (Blueprint $table): void {
            $table->dropIndex('cross_account_shares_invited_idx');
            $table->dropIndex('cross_account_shares_invited_address_idx');
            $table->dropColumn(['invited_at', 'invitation_address_hash', 'ended_on_departure']);
        });
    }
};
