<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A revisão do regime de avaliação: sobe a cada alteração gravada. Identifica as regras
 * usadas num cálculo e recusa a gravação feita sobre uma versão que entretanto mudou.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('higher_education_regimes', function (Blueprint $table): void {
            $table->unsignedInteger('revision')->default(1)->after('criteria');
        });
    }

    public function down(): void
    {
        Schema::table('higher_education_regimes', function (Blueprint $table): void {
            $table->dropColumn('revision');
        });
    }
};
