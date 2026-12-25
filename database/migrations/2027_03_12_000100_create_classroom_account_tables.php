<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sala de Aula — persistência híbrida (opção C).
 *
 * Os recursos reutilizáveis do professor passam do navegador para a CONTA; o navegador fica só
 * com a configuração do dispositivo que não é texto. O âmbito é a PESSOA, não a organização:
 * nenhuma das tabelas tem `organization_id` nem o âmbito global — seguem a pessoa, como `users`.
 *
 *  - `classroom_settings`: uma linha por pessoa (`user_id` único) com as preferências do ecrã
 *    (`preferences`, uma lista fechada de chaves validada no pedido) e a `revision` com que se
 *    deteta uma gravação de outra janela ou dispositivo.
 *  - `classroom_items`: as frases próprias, as atividades, a leitura e a mensagem de fecho que o
 *    professor escreveu. Nunca dados de alunos.
 *
 * Configuração pessoal: fica fora das cópias da organização e sai com a conta
 * (AnonymiseClosedAccount). `cascadeOnDelete` porque não há história a proteger.
 *
 * Aditiva: nenhuma tabela existente muda. Com dados gravados a reversão RECUSA-SE (são textos
 * do professor); vazia, reverte sem resto.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('classroom_settings')) {
            Schema::create('classroom_settings', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
                $table->json('preferences');
                $table->unsignedInteger('revision')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('classroom_items')) {
            Schema::create('classroom_items', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('kind', 16);
                $table->string('title', 120)->nullable();
                $table->text('body')->nullable();
                $table->unsignedSmallInteger('duration_minutes')->nullable();
                $table->string('ambient', 16)->nullable();
                $table->unsignedInteger('position')->default(0);
                $table->unsignedInteger('revision')->default(1);
                // A chave que o navegador gera para cada criação: repetir o mesmo pedido
                // (a resposta perdeu-se) devolve o item já criado, sem o duplicar.
                $table->string('client_key', 36)->nullable();
                $table->timestamps();

                $table->index(['user_id', 'kind', 'position'], 'classroom_items_user_kind_position_idx');
                $table->unique(['user_id', 'client_key'], 'classroom_items_user_client_key_unique');
            });
        }
    }

    public function down(): void
    {
        foreach (['classroom_settings', 'classroom_items'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException(
                    'A Sala de Aula tem preferências ou itens gravados: a migration não é reversível com dados. O rollback é só de código.'
                );
            }
        }

        Schema::dropIfExists('classroom_items');
        Schema::dropIfExists('classroom_settings');
    }
};
