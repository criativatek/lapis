<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * `higher_education_score_events.action` nasceu com 24 caracteres, mas a ação do fecho coletivo
 * das melhorias — `improvement_concluded_zero` — tem 26: em MySQL (modo estrito) o fecho coletivo
 * falhava com «Data too long for column 'action'» (em SQLite o limite não se impõe e passava).
 * Passa a 40, com folga para as ações seguintes.
 *
 * `down()` volta a 24, mas recusa se alguma linha já tiver uma ação mais longa: nunca corta
 * histórico (que só se acrescenta).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('higher_education_score_events', function (Blueprint $table): void {
            $table->string('action', 40)->change();
        });
    }

    public function down(): void
    {
        $tooLong = DB::table('higher_education_score_events')->whereRaw('LENGTH(action) > 24')->exists();

        if ($tooLong) {
            throw new RuntimeException('Não é possível encurtar higher_education_score_events.action: há ações mais longas do que 24 caracteres no histórico.');
        }

        Schema::table('higher_education_score_events', function (Blueprint $table): void {
            $table->string('action', 24)->change();
        });
    }
};
