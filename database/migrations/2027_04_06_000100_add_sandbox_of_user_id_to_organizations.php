<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A organização de ensaio de uma pessoa do piloto (docs/organizacao-de-ensaio.md).
 *
 * A marca é da ORGANIZAÇÃO: diz de quem é o ensaio, e é única (uma por pessoa). Não é um atributo
 * da pessoa, e é distinta de `is_internal_demo` (a conta de demonstração, com as suas invariantes).
 * Fora do `#[Fillable]`: o único escritor é `ProvisionPilotSandbox`.
 *
 * ADITIVA E REVERSÍVEL. Coluna nova a NULL, sem backfill: nenhuma organização existente muda.
 *
 * SEM CHAVE ESTRANGEIRA: o valor é sempre o do `owner_id`, que já a tem, e com ela o `down()`
 * reconstruía a tabela `organizations` em SQLite, o que a reversão de outras migrações não aguenta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->unsignedBigInteger('sandbox_of_user_id')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('organizations', function (Blueprint $table): void {
            $table->dropUnique(['sandbox_of_user_id']);
            $table->dropColumn('sandbox_of_user_id');
        });
    }
};
