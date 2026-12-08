<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Arquivo de perfis de avaliação.
 *
 * Um perfil arquivado deixa de ser sugerido para novas utilizações; nada se
 * elimina e as turmas que já usam uma das suas versões mantêm-na. A versão
 * disponível arquiva-se pelo estado `retired`, que o esquema já permite.
 *
 * Só o instante: quem arquivou fica na trilha de auditoria. Uma chave estrangeira
 * para `users` obrigaria o SQLite a reconstruir a tabela dos perfis ao reverter, e
 * a reconstrução apagaria os anos de escolaridade que dependem dela.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_profiles', function (Blueprint $table): void {
            $table->timestamp('archived_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assessment_profiles', function (Blueprint $table): void {
            $table->dropColumn('archived_at');
        });
    }
};
