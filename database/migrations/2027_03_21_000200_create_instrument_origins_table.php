<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * De onde veio a estrutura de um elemento de avaliação copiado de uma partilha
 * (docs/partilha-de-materiais-entre-contas.md): de um colega da mesma escola (`material_share`)
 * ou de outro utilizador do Lapispro (`cross_account_share`). Pertence à organização de QUEM
 * COPIOU (âmbito global) e liga-se ao elemento copiado; o elemento original nunca é referido.
 *
 * Só ids, a versão e o hash da fotografia copiada: é o que permite, mais tarde, avisar que há uma
 * versão mais recente sem guardar o conteúdo outra vez.
 *
 * Escreve-se também com a partilha entre contas desligada (as cópias da mesma escola registam a
 * origem), por isso pode ter linhas antes de essa funcionalidade se ligar.
 *
 * NÃO ESCREVE EM DADOS EXISTENTES. A reversão RECUSA-SE com linhas gravadas: o rollback é só de
 * código (as origens são a única ligação entre uma cópia e a partilha de onde veio).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instrument_origins', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('instrument_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('origin_type', 32);
            $table->unsignedBigInteger('origin_id');
            $table->unsignedInteger('snapshot_version')->nullable();
            $table->char('snapshot_hash', 64)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['origin_type', 'origin_id'], 'instrument_origins_origin_idx');
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE instrument_origins ADD CONSTRAINT instrument_origins_type_check CHECK (origin_type in ('material_share', 'cross_account_share'))");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('instrument_origins') && DB::table('instrument_origins')->exists()) {
            throw new RuntimeException('instrument_origins tem registos: a migration não é reversível com dados. O rollback é só de código.');
        }

        Schema::dropIfExists('instrument_origins');
    }
};
