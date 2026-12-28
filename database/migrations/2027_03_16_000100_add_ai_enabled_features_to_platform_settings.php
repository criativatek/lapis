<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Que funcionalidades de IA estão ligadas, uma a uma (lista de valores de
 * `AiUseCase`). Null ou vazio é «tudo desligado», que é a predefinição: ligar o
 * interruptor global não liga nenhuma funcionalidade.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_settings', function (Blueprint $table): void {
            $table->json('ai_enabled_features')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('platform_settings', function (Blueprint $table): void {
            $table->dropColumn('ai_enabled_features');
        });
    }
};
