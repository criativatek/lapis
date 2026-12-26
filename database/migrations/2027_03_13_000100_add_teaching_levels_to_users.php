<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Níveis em que leciono» (DEC-RESP-20261226-P, ponto 2): preferência PESSOAL, anulável
 * («por definir»). Orienta a entrada e a navegação; não é regime, autorização nem plano, e
 * nenhum cálculo, permissão ou exportação a lê. Aditiva e reversível.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('teaching_levels', 10)->nullable()->after('onboarding_dismissed_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('teaching_levels');
        });
    }
};
