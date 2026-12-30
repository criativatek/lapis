<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Quem aceitou que versão das condições específicas de uma área experimental, com que versões dos
 * documentos gerais e quando. Só se acrescenta. Migração aditiva: não altera nenhuma tabela existente.
 * Decalcada de `higher_education_condition_acceptances`, por área (`module_key`) e sem modalidades.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('experimental_area_condition_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('module_key', 50);
            $table->string('version', 100);
            // O último dia da experimentação mostrado no texto aceite (AAAA-MM-DD; vem da configuração, não da versão).
            $table->string('conditions_until', 10)->nullable();
            // O texto aceite, tal como foi mostrado (resumo e documento, com a data já escrita), e o seu
            // sha256: prova do que se aceitou, mesmo depois de o texto ou a data mudarem. O texto é a
            // string JSON exata que foi resumida (texto, não `json`: o MySQL reordena as chaves de uma
            // coluna JSON e o sha256 deixaria de bater com os bytes guardados).
            $table->char('text_hash', 64);
            $table->longText('accepted_text');
            // A data de vigência dos documentos gerais no momento da aceitação (prova, não validade).
            $table->string('terms_version', 10);
            $table->string('processing_version', 10);
            $table->string('privacy_version', 10);
            $table->timestamp('accepted_at')->useCurrent();

            $table->index(['organization_id', 'user_id', 'module_key', 'version'], 'ea_condition_acceptances_lookup');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('experimental_area_condition_acceptances') && DB::table('experimental_area_condition_acceptances')->exists()) {
            throw new RuntimeException('Cannot drop experimental_area_condition_acceptances: it contains records.');
        }

        Schema::dropIfExists('experimental_area_condition_acceptances');
    }
};
