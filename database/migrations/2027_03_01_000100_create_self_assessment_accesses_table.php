<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O ACESSO DO ALUNO À AUTOAVALIAÇÃO (docs/domain-model.md §10.3): uma linha por inscrição e
 * período, que é o cartão que esse aluno tem na mão. A chave única é o que garante que há no
 * máximo um código em uso: reemitir substitui-o na mesma linha.
 *
 * O código guarda-se cifrado (para voltar a imprimir o mesmo cartão enquanto vale) e em HMAC
 * (para o procurar). Anular apaga os dois e deixa a linha: a existência da linha é o que faz
 * deixar de funcionar uma ligação assinada emitida antes.
 *
 * É uma credencial, não é um dado pedagógico: sai com a inscrição, com o período e com a
 * organização, e não vai nas exportações nem nos backups.
 *
 * ADITIVA E IDEMPOTENTE: não escreve em nenhuma linha existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('self_assessment_accesses')) {
            return;
        }

        Schema::create('self_assessment_accesses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained('organizations', 'id', 'sa_accesses_organization_fk')->cascadeOnDelete();
            $table->foreignId('enrollment_id')->constrained('enrollments', 'id', 'sa_accesses_enrollment_fk')->cascadeOnDelete();
            $table->foreignId('academic_period_id')->constrained('academic_periods', 'id', 'sa_accesses_period_fk')->cascadeOnDelete();
            $table->text('code_encrypted')->nullable();
            $table->char('code_hash', 64)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'sa_accesses_created_by_fk')->nullOnDelete();
            $table->timestamps();

            $table->unique(['enrollment_id', 'academic_period_id'], 'sa_accesses_enrollment_period_unique');
            $table->unique('code_hash', 'sa_accesses_code_hash_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('self_assessment_accesses');
    }
};
