<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O último contexto de quem leciona nos dois níveis (`school` | `higher`), para a entrada.
 * Só orienta: quem manda é o contexto da página, e o acesso é o da organização. Aditiva.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('last_teaching_context', 10)->nullable()->after('teaching_levels_prompt');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('last_teaching_context');
        });
    }
};
