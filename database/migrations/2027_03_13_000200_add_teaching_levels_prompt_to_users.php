<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A pergunta do primeiro acesso está por fazer a esta conta (DEC-RESP-20261226-P, ponto 3).
 * Nasce FALSA: quem já existe nunca a vê. Só a criação de uma conta, com a disponibilização
 * ligada, a põe a verdadeiro; responder ou «Decidir depois» apaga-a. Aditiva e reversível.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('teaching_levels_prompt')->default(false)->after('teaching_levels');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('teaching_levels_prompt');
        });
    }
};
