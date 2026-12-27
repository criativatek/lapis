<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A presença do «Lápis» escolhida pelo professor. Vazia = «Desligada», que é a omissão para
 * todos. No servidor, e não no browser, para nunca passar de um professor para outro no mesmo
 * computador. Aditiva e reversível.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('lapis_presence', 16)->nullable()->after('last_teaching_context');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('lapis_presence');
        });
    }
};
