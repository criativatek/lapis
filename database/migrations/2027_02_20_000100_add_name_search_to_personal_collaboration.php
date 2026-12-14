<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PROCURAR COLEGAS PELO NOME (docs/colaboracao-entre-contas-pessoais.md, secção 16).
 *
 *  - `personal_collaboration_settings`: a autorização para ser encontrado (`findable_by_name`,
 *    DESLIGADA por omissão), a informação profissional curta que a pessoa quis mostrar e
 *    `search_name`, o nome reduzido ao que se compara (minúsculas, sem acentos) — preenchido só
 *    enquanto a autorização está ligada.
 *  - `collaboration_invitations.by_name`: o convite partiu da pesquisa, e quem convidou conhece a
 *    pessoa pelo nome e não pelo endereço.
 *
 * NÃO ESCREVE EM DADOS EXISTENTES: ninguém passa a poder ser encontrado. Repetir `up()` não faz
 * nada de novo. A reversão RECUSA-SE com uma autorização, uma informação ou um convite destes
 * gravados. O rollback é só de código: o anterior lê estes convites como convites por endereço.
 */
return new class extends Migration
{
    private const INDEX = 'personal_collaboration_settings_findable_idx';

    public function up(): void
    {
        if (! Schema::hasColumn('personal_collaboration_settings', 'findable_by_name')) {
            Schema::table('personal_collaboration_settings', function (Blueprint $table): void {
                $table->boolean('findable_by_name')->default(false)->index(self::INDEX);
                $table->string('professional_info', 80)->nullable();
                $table->string('search_name', 300)->nullable();
            });
        }

        if (! Schema::hasColumn('collaboration_invitations', 'by_name')) {
            Schema::table('collaboration_invitations', function (Blueprint $table): void {
                $table->boolean('by_name')->default(false);
            });
        }
    }

    public function down(): void
    {
        $settings = Schema::hasColumn('personal_collaboration_settings', 'findable_by_name');
        $invitations = Schema::hasColumn('collaboration_invitations', 'by_name');

        if (($settings && DB::table('personal_collaboration_settings')->where('findable_by_name', true)->orWhereNotNull('professional_info')->exists())
            || ($invitations && DB::table('collaboration_invitations')->where('by_name', true)->exists())
        ) {
            throw new RuntimeException('Há preferências ou convites da pesquisa pelo nome: a migration não é reversível com dados. O rollback é só de código.');
        }

        if ($settings) {
            Schema::table('personal_collaboration_settings', function (Blueprint $table): void {
                $table->dropIndex(self::INDEX);
            });
            Schema::table('personal_collaboration_settings', function (Blueprint $table): void {
                $table->dropColumn(['findable_by_name', 'professional_info', 'search_name']);
            });
        }

        if ($invitations) {
            Schema::table('collaboration_invitations', function (Blueprint $table): void {
                $table->dropColumn('by_name');
            });
        }
    }
};
