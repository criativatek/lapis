<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Os endereços que pediram para NÃO VOLTAR A RECEBER CONVITES de partilha de materiais
 * (docs/partilha-de-materiais-entre-contas.md, «Convites a quem não tem conta»). Guarda-se SÓ o
 * índice cego do endereço (`MaterialSharing::emailHash`): não permite voltar a ler o endereço, só
 * reconhecê-lo num envio futuro para não lhe escrever. Sem prazo automático de eliminação — a Política
 * di-lo —, enquanto a pessoa não pedir que se retire.
 *
 * Sem ligação a contas, organizações ou alunos. NÃO ESCREVE EM DADOS EXISTENTES. A reversão
 * RECUSA-SE com linhas gravadas: apagá-las voltaria a escrever a quem pediu que não.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('material_share_opt_outs', function (Blueprint $table): void {
            $table->id();
            $table->char('address_hash', 64)->unique();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('material_share_opt_outs') && DB::table('material_share_opt_outs')->exists()) {
            throw new RuntimeException('material_share_opt_outs tem registos: a migration não é reversível com dados (seriam convites a quem pediu para não os receber). O rollback é só de código.');
        }

        Schema::dropIfExists('material_share_opt_outs');
    }
};
