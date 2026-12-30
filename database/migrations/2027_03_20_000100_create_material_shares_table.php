<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A partilha NOMEADA de um material com um colega da MESMA organização (docs/domain-model.md,
 * «Partilha de materiais»). Nesta primeira versão o único material é o elemento de avaliação
 * (`instrument`): enquanto a partilha valer, o colega vê a estrutura ATUAL do elemento na
 * importação de elementos e copia-a para uma turma sua quando quiser. Nada desta tabela aponta
 * para alunos.
 *
 * Uma linha por material e destinatário: partilhar de novo depois de retirar reativa a mesma
 * linha (`revoked_at` volta a NULL), por isso a unicidade não precisa de índice parcial — o
 * MySQL não os tem. O histórico de cada gesto fica na auditoria.
 *
 * Partilhar consigo próprio recusa-se no código (InstrumentSharing): o MySQL não aceita um CHECK
 * sobre colunas com chave estrangeira em cascata.
 *
 * `material_id` é polimórfico pelo `material_type`, por isso não tem chave estrangeira: um
 * material apagado deixa de aparecer porque a leitura passa sempre pelo próprio material.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('material_shares', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('material_type', 32);
            $table->unsignedBigInteger('material_id');
            $table->foreignId('shared_by')->constrained('users', 'id', 'material_shares_shared_by_fk')->cascadeOnDelete();
            $table->foreignId('shared_with')->constrained('users', 'id', 'material_shares_shared_with_fk')->cascadeOnDelete();
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['organization_id', 'material_type', 'material_id', 'shared_with'], 'material_shares_material_recipient_unique');
            $table->index(['organization_id', 'shared_with', 'revoked_at'], 'material_shares_recipient_idx');
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE material_shares ADD CONSTRAINT material_shares_type_check CHECK (material_type in ('instrument'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('material_shares');
    }
};
