<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Uma exportação que, por exceder os limites de leitura do restauro, deixou de
 * fora o histórico das pautas guardadas e dos momentos de consolidação tem de o
 * dizer ao lado do ficheiro (lista de exportações e aviso ao gerar), e não só
 * dentro dele. `false` por omissão: as exportações anteriores levavam sempre as
 * duas coleções (ou ainda não as conheciam). Só alarga.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_exports', function (Blueprint $table): void {
            $table->boolean('evaluation_sheets_omitted')->default(false)->after('byte_size');
        });
    }

    public function down(): void
    {
        Schema::table('data_exports', function (Blueprint $table): void {
            $table->dropColumn('evaluation_sheets_omitted');
        });
    }
};
