<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A autorização PRÓPRIA de consultar, no backoffice, o registo das aceitações das condições de utilização de uma
 * conta. Ser administrador da plataforma não chega, e não é concedida por omissão (como `can_view_usage_insights`).
 * Concede-se e retira-se com `php artisan lapis:legal-acceptances-access`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('can_view_legal_acceptances')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('can_view_legal_acceptances');
        });
    }
};
