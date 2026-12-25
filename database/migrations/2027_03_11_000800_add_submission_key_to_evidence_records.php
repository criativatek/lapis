<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A identidade de cada item de uma submissão: a chave do formulário e o aluno visado
     * (`submission_slot` = id da inscrição, ou 0 para a turma inteira). Fica gravada na mesma
     * transação do registo — o reenvio reconhece o que já existe sem depender da cache.
     *
     * São dados técnicos (uma chave aleatória), sem informação sobre o aluno, e não entram na
     * cópia de segurança: um restauro não repete submissões.
     */
    public function up(): void
    {
        Schema::table('evidence_records', function (Blueprint $table) {
            $table->string('submission_key', 64)->nullable();
            $table->unsignedBigInteger('submission_slot')->nullable();
            // `submission_key` em primeiro lugar: o índice nunca passa a servir uma chave
            // estrangeira, e por isso o down() pode removê-lo (MySQL 1553).
            $table->unique(['submission_key', 'submission_slot', 'class_id', 'created_by'], 'evidence_submission_item_unique');
        });
    }

    public function down(): void
    {
        Schema::table('evidence_records', function (Blueprint $table) {
            $table->dropUnique('evidence_submission_item_unique');
            $table->dropColumn(['submission_key', 'submission_slot']);
        });
    }
};
