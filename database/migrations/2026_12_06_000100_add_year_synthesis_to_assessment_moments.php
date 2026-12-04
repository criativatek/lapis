<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * O Quadro Síntese no momento do final do ano (E08, conclusão): a avaliação
 * contínua, com a sua fundamentação, congelada junto das duas pautas.
 *
 * `synthesis` é um documento autossuficiente e versionado (JSON) e
 * `synthesis_hash` o seu hash canónico, para a verificação de integridade ao
 * abrir. Só os momentos `year_final` o levam, e só quando a síntese pôde ser
 * construída: os dois nulos, ou os dois preenchidos.
 *
 * O CHECK só existe em MySQL/MariaDB, como nos restantes da tabela; o SQLite
 * dos testes não o aplica e o serviço garante a mesma invariante.
 *
 * `down()` recusa-se, sem alterar nada, se algum momento tiver síntese: apagá-la
 * seria destruir história.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_moments', function (Blueprint $table): void {
            $table->json('synthesis')->nullable()->after('basis_hash');
            $table->char('synthesis_hash', 64)->nullable()->after('synthesis');
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(
                'ALTER TABLE assessment_moments ADD CONSTRAINT assessment_moments_synthesis_check '
                .'CHECK ((synthesis IS NULL AND synthesis_hash IS NULL) OR (synthesis IS NOT NULL AND synthesis_hash IS NOT NULL))',
            );
        }
    }

    public function down(): void
    {
        if (DB::table('assessment_moments')->whereNotNull('synthesis')->exists()) {
            throw new RuntimeException(
                'Não é possível reverter: existem momentos de consolidação com a avaliação contínua do Quadro Síntese. Nenhum é apagado nem alterado por esta migração.',
            );
        }

        $driver = DB::connection()->getDriverName();

        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $drop = $driver === 'mysql' ? 'DROP CHECK' : 'DROP CONSTRAINT';
            DB::statement("ALTER TABLE assessment_moments {$drop} assessment_moments_synthesis_check");
        }

        Schema::table('assessment_moments', function (Blueprint $table): void {
            $table->dropColumn(['synthesis', 'synthesis_hash']);
        });
    }
};
