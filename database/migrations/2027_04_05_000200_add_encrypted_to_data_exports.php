<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Se o ficheiro de uma exportação é uma cópia protegida com palavra-passe
 * (`App\Support\Backup\EncryptedBackup`). Só para a lista das exportações e o nome do ficheiro
 * descarregado: nunca a palavra-passe nem a chave de recuperação, que não se guardam. Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('data_exports', function (Blueprint $table): void {
            $table->boolean('encrypted')->default(false)->after('evaluation_sheets_omitted');
        });
    }

    public function down(): void
    {
        Schema::table('data_exports', function (Blueprint $table): void {
            $table->dropColumn('encrypted');
        });
    }
};
