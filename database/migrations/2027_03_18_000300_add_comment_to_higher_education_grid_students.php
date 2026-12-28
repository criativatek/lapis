<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * O comentário privado do docente sobre um estudante numa grelha, cifrado. Tem versão própria, para
 * não entrar em conflito com o estado (faltou, dispensado). Nunca entra em cálculos. Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('higher_education_grid_students', function (Blueprint $table): void {
            $table->text('comment')->nullable()->after('status');
            $table->unsignedInteger('comment_version')->default(0)->after('comment');
        });
    }

    public function down(): void
    {
        if (DB::table('higher_education_grid_students')->whereNotNull('comment')->exists()) {
            throw new RuntimeException('Cannot drop higher_education_grid_students.comment: it is in use.');
        }

        Schema::table('higher_education_grid_students', function (Blueprint $table): void {
            $table->dropColumn(['comment', 'comment_version']);
        });
    }
};
