<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O acompanhamento MANUAL de cada funcionalidade do catálogo (Backoffice > Funcionalidades).
 * Tabela da plataforma, sem organização. Aditiva: não toca em mais nada. O histórico das
 * alterações fica no trilho de auditoria.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feature_followups', function (Blueprint $table): void {
            $table->id();
            // O id estável do catálogo; sem chave estrangeira: o catálogo é um ficheiro.
            $table->string('feature_id', 80)->unique();
            $table->string('decision_state', 30)->default('none');
            $table->string('reason_category', 30)->nullable();
            $table->string('reason', 1000)->nullable();
            $table->string('owner_label', 120)->nullable();
            $table->string('priority', 10)->nullable();
            $table->string('next_step', 500)->nullable();
            $table->date('review_on')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feature_followups');
    }
};
