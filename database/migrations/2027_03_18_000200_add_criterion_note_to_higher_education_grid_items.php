<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * O critério de correção de uma questão (ou de um critério de um trabalho ou apresentação): texto do
 * docente sobre a questão, nunca sobre um estudante. Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('higher_education_grid_items', function (Blueprint $table): void {
            $table->text('criterion_note')->nullable()->after('max_points');
        });
    }

    public function down(): void
    {
        if (DB::table('higher_education_grid_items')->whereNotNull('criterion_note')->exists()) {
            throw new RuntimeException('Cannot drop higher_education_grid_items.criterion_note: it is in use.');
        }

        Schema::table('higher_education_grid_items', function (Blueprint $table): void {
            $table->dropColumn('criterion_note');
        });
    }
};
