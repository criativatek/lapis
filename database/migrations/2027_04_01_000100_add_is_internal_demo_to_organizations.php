<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A conta de demonstração interna (docs/conta-demonstracao-interna.md).
 *
 * Uma organização criada pela plataforma, só com dados fictícios, para ensaiar
 * funcionalidades em produção sem tocar em dados de ninguém. A marca é
 * EXPLÍCITA e persistida: nada se deduz do nome, do email, do domínio nem do
 * plano. É por esta coluna — e só por ela — que a organização fica fora dos
 * indicadores comerciais, das métricas de utilização e das comunicações
 * automáticas, e isolada da colaboração e da partilha entre contas.
 *
 * Fora do `#[Fillable]` do modelo: um registo público nunca se pode declarar
 * demonstração. O único escritor é `ProvisionInternalDemoAccount`, chamado pelo
 * comando `lapis:demo-account:create`, que exige um administrador da plataforma
 * e deixa rasto.
 *
 * ADITIVA E REVERSÍVEL. Coluna nova com valor por omissão `false`, sem backfill:
 * nenhuma organização existente muda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->boolean('is_internal_demo')->default(false)->after('is_test_account');
            $table->index('is_internal_demo');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropIndex(['is_internal_demo']);
            $table->dropColumn('is_internal_demo');
        });
    }
};
