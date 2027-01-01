<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * P8.2 (D2) — A BIBLIOTECA PESSOAL DE DESCRITORES, NA BIBLIOTECA PEDAGÓGICA QUE JÁ EXISTE (§16).
 *
 * Não se cria uma quarta biblioteca: `report_library_entries` passa a aceitar entradas com DONO
 * (`user_id`), três tipos novos (`descriptor_consolidated`, `descriptor_difficulty`,
 * `descriptor_guidance`), a partilha com a escola (`shared_at`) e o arquivo que nunca apaga
 * (`archived_at`). O texto do descritor vai em `label` e não é sobre um aluno: não se cifra.
 *
 * NEGAR POR OMISSÃO. Os leitores atuais (relatórios, medidas, objetivos, recursos) filtram pelos
 * seus tipos (`difficulty`, `strategy`, `objective`, `phrase`) e nunca veem os tipos novos; as
 * linhas antigas ficam com `user_id` NULL, exatamente como eram.
 *
 * UM DESCRITOR POR TEXTO. `descriptor_key` é o texto normalizado (NFC, espaços colapsados,
 * minúsculas), preenchido pelo modelo só nas linhas de descritor; o índice único (organização, dono,
 * tipo, chave) impede o mesmo descritor duas vezes, também entre dois separadores. As linhas antigas
 * ficam com a chave NULL, que o índice não compara. Em MySQL a coluna é `utf8mb4_bin`: a comparação
 * é a da aplicação (com acentos), não a da collation da tabela.
 *
 * Aditiva e reversível, com sintaxe de MySQL 8.0. Reverter apaga as linhas de descritor (só elas). `user_id` em cascata: a biblioteca pessoal vai
 * com a conta; as cópias de texto já feitas nos comentários ficam onde estão.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_library_entries', function (Blueprint $table): void {
            $table->foreignId('user_id')->nullable()->after('organization_id')->constrained()->cascadeOnDelete();
            $table->timestamp('shared_at')->nullable()->after('active');
            $table->timestamp('archived_at')->nullable()->after('shared_at');

            $key = $table->string('descriptor_key', 200)->nullable()->after('label');

            if (in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $key->collation('utf8mb4_bin');
            }

            $table->index(['organization_id', 'user_id', 'kind'], 'report_library_owner_kind_idx');
            $table->unique(['organization_id', 'user_id', 'kind', 'descriptor_key'], 'report_library_descriptor_unique');
        });
    }

    public function down(): void
    {
        // Sem `user_id`, uma linha de descritor deixaria de ter dono e de estar fechada aos outros:
        // as linhas dos tipos de descritor saem antes das colunas. As restantes ficam como eram.
        DB::table('report_library_entries')
            ->whereIn('kind', ['descriptor_consolidated', 'descriptor_difficulty', 'descriptor_guidance'])
            ->delete();

        Schema::table('report_library_entries', function (Blueprint $table): void {
            $table->dropUnique('report_library_descriptor_unique');
            $table->dropForeign(['user_id']);
            $table->dropIndex('report_library_owner_kind_idx');
            $table->dropColumn(['user_id', 'shared_at', 'archived_at', 'descriptor_key']);
        });
    }
};
