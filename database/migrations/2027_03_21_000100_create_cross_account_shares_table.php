<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A partilha de um material pedagógico com OUTRO UTILIZADOR do Lapispro, de qualquer escola ou
 * conta (docs/partilha-de-materiais-entre-contas.md). Um ENVELOPE fora de qualquer organização,
 * como os convites da colaboração entre contas pessoais: não tem `organization_id` nem âmbito
 * global, e lê-se sempre por quem enviou (`sender_id`) ou por quem recebe (o índice cego do
 * endereço enquanto espera resposta, `recipient_id` depois de aceite).
 *
 * O QUE O DESTINATÁRIO LÊ é só a FOTOGRAFIA (`snapshot`, cifrada) da estrutura autorizada, tirada
 * no envio dentro da organização de quem envia. Nunca lê a organização do autor: nenhum caminho
 * precisa de sair do isolamento (ADR-0002). `source_organization_id` e `source_material_id` são
 * ponteiros do LADO DE QUEM ENVIA, sem chave estrangeira, que só se desreferenciam por modelos com
 * âmbito — no tenant do destinatário devolvem sempre nada — e nunca saem para o destinatário.
 *
 * O endereço (cifrado) e a fotografia apagam-se quando deixam de ser precisos (aceitar, retirar,
 * expirar, encerramento da conta). Nada desta tabela aponta para alunos.
 *
 * NÃO ESCREVE EM DADOS EXISTENTES. A reversão RECUSA-SE com linhas gravadas: o rollback é só de
 * código.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cross_account_shares', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('material_type', 32);
            $table->string('channel', 16);
            $table->foreignId('sender_id')->constrained('users')->restrictOnDelete();
            // Do lado de quem envia: sem chave estrangeira, nunca no que o destinatário lê.
            $table->unsignedBigInteger('source_organization_id');
            $table->unsignedBigInteger('source_material_id');
            // O destino enquanto não há aceitação: índice cego e endereço cifrado (só enquanto é preciso).
            $table->char('email_hash', 64)->nullable();
            $table->text('email')->nullable();
            $table->foreignId('recipient_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('message')->nullable();
            $table->longText('snapshot')->nullable();
            $table->unsignedInteger('snapshot_version')->default(1);
            $table->char('snapshot_hash', 64);
            $table->string('status', 12);
            // Para a ligação privada e os convites a quem não tem conta: só o hash.
            $table->char('token_hash', 64)->nullable()->unique();
            $table->timestamp('expires_at');
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();

            $table->index(['sender_id', 'status', 'created_at'], 'cross_account_shares_sender_idx');
            $table->index(['email_hash', 'status', 'expires_at'], 'cross_account_shares_email_idx');
            $table->index(['recipient_id', 'status'], 'cross_account_shares_recipient_idx');
            $table->index(['source_organization_id', 'sender_id', 'status'], 'cross_account_shares_source_idx');
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE cross_account_shares ADD CONSTRAINT cross_account_shares_type_check CHECK (material_type in ('instrument'))");
            DB::statement("ALTER TABLE cross_account_shares ADD CONSTRAINT cross_account_shares_channel_check CHECK (channel in ('email'))");
            DB::statement("ALTER TABLE cross_account_shares ADD CONSTRAINT cross_account_shares_status_check CHECK (status in ('pending', 'accepted', 'declined', 'revoked', 'expired'))");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('cross_account_shares') && DB::table('cross_account_shares')->exists()) {
            throw new RuntimeException('cross_account_shares tem registos: a migration não é reversível com dados. O rollback é só de código.');
        }

        Schema::dropIfExists('cross_account_shares');
    }
};
