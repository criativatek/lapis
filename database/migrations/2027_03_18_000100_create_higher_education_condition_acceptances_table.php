<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Quem aceitou que versão das condições do Ensino Superior, em que modalidade, com que versões dos documentos e quando. Só se
 * acrescenta. Migração aditiva: não altera nenhuma tabela existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('higher_education_condition_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('mode', 16);
            $table->string('version', 100);
            // A data de vigência dos documentos em vigor no momento da aceitação.
            $table->string('terms_version', 10);
            $table->string('processing_version', 10);
            $table->string('privacy_version', 10);
            $table->timestamp('accepted_at')->useCurrent();

            $table->index(['organization_id', 'user_id', 'version'], 'he_condition_acceptances_lookup');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('higher_education_condition_acceptances') && DB::table('higher_education_condition_acceptances')->exists()) {
            throw new RuntimeException('Cannot drop higher_education_condition_acceptances: it contains records.');
        }

        Schema::dropIfExists('higher_education_condition_acceptances');
    }
};
