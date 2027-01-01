<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * A prova da aceitação transversal das condições de utilização (docs/legal.md, «Aceitação transversal»): quem aceitou,
 * quando, em que contexto, que versões dos Termos, do Acordo, da Política e da Declaração de Responsabilidade do
 * Utilizador, e que texto lhe foi apresentado.
 *
 * DUAS TABELAS, PORQUE O TEXTO É O MESMO PARA TODOS. O texto apresentado (os três documentos e a frase da caixa) fica
 * guardado UMA vez por versão em `legal_acceptance_texts`, com o seu sha256; cada aceitação aponta para ele pelo hash.
 * Guardar uma cópia por pessoa seria repetir milhares de vezes o mesmo documento.
 *
 * SÓ SE ACRESCENTA, e não se guarda IP nem navegador (a razão está em `add_terms_acceptance_to_users`). Migração
 * aditiva: não altera nenhuma tabela existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legal_acceptance_texts', function (Blueprint $table): void {
            $table->id();
            $table->char('text_hash', 64)->unique();
            $table->string('terms_version', 10);
            $table->string('processing_version', 10);
            $table->string('privacy_version', 10);
            $table->string('declaration_version', 10);
            // A string JSON exata cujo sha256 é `text_hash` (texto e não `json`: o MySQL reordena as chaves de uma
            // coluna JSON e o hash deixaria de bater com os bytes guardados).
            $table->longText('content');
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('legal_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            // Apagar uma conta (só possível sem dados) leva as suas aceitações; encerrar uma conta anonimiza a pessoa e
            // a prova fica ligada à conta anonimizada, sem dados pessoais.
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            // O contexto em que se aceitou: a organização em vista, o seu tipo e a qualidade da pessoa nela. Não é uma
            // declaração de poderes de representação: só regista onde a pessoa estava.
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('organization_type', 20)->nullable();
            $table->string('organization_role', 20)->nullable();
            // `registration` (no registo) ou `reconfirmation` (quem já tinha conta, na primeira utilização).
            $table->string('context', 20);
            $table->string('terms_version', 10);
            $table->string('processing_version', 10);
            $table->string('privacy_version', 10);
            $table->string('declaration_version', 10);
            $table->char('text_hash', 64);
            $table->timestamp('accepted_at')->useCurrent();

            // Uma aceitação por pessoa e por conjunto de versões que a pedem: dois pedidos simultâneos não criam duas.
            $table->unique(['user_id', 'declaration_version', 'terms_version', 'processing_version'], 'legal_acceptances_lookup');
            $table->foreign('text_hash')->references('text_hash')->on('legal_acceptance_texts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        foreach (['legal_acceptances', 'legal_acceptance_texts'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("Cannot drop {$table}: it contains records.");
            }
        }

        Schema::dropIfExists('legal_acceptances');
        Schema::dropIfExists('legal_acceptance_texts');
    }
};
