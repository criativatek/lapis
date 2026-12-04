<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Anular um momento de consolidação (E08, conclusão): um terceiro estado,
 * `annulled`, que tira a versão VÁLIDA de uma cadeia de vigor sem apagar nada.
 *
 * Anulado não é substituído: não há versão seguinte. O conteúdo (pautas ou
 * fotografia), as versões anteriores e o próprio registo ficam consultáveis; só
 * deixam de contar como a história em vigor. Acrescenta quando, quem e porquê
 * (motivo obrigatório, escrito por uma pessoa).
 *
 * Os CHECKs só existem em MySQL/MariaDB, como nos restantes da tabela: o do
 * estado passa a aceitar o terceiro valor e o do estado/datas passa a cobrir os
 * três estados. O SQLite dos testes não os aplica; o guarda do modelo e o
 * serviço garantem as mesmas invariantes.
 *
 * `down()` recusa-se, sem alterar nada, se já existir um momento anulado:
 * reescrever-lhe o estado seria falsificar o registo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assessment_moments', function (Blueprint $table): void {
            $table->dateTime('annulled_at')->nullable()->after('superseded_at');
            $table->foreignId('annulled_by')->nullable()->after('annulled_at')->constrained('users')->restrictOnDelete();
            $table->text('annulment_reason')->nullable()->after('annulled_by');
        });

        $this->replaceChecks(
            "status IN ('valid', 'superseded', 'annulled')",
            "(status = 'valid' AND superseded_at IS NULL AND annulled_at IS NULL AND annulment_reason IS NULL)"
            ." OR (status = 'superseded' AND superseded_at IS NOT NULL AND annulled_at IS NULL AND annulment_reason IS NULL)"
            ." OR (status = 'annulled' AND annulled_at IS NOT NULL AND annulment_reason IS NOT NULL AND superseded_at IS NULL)",
        );
    }

    public function down(): void
    {
        if (DB::table('assessment_moments')->where('status', 'annulled')->exists()) {
            throw new RuntimeException(
                'Não é possível reverter: existem momentos de consolidação anulados. Nenhum é apagado nem alterado por esta migração.',
            );
        }

        $this->replaceChecks(
            "status IN ('valid', 'superseded')",
            "(status = 'valid' AND superseded_at IS NULL) OR (status = 'superseded' AND superseded_at IS NOT NULL)",
        );

        Schema::table('assessment_moments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('annulled_by');
            $table->dropColumn(['annulled_at', 'annulment_reason']);
        });
    }

    protected function replaceChecks(string $status, string $superseded): void
    {
        $driver = DB::connection()->getDriverName();

        $drop = match ($driver) {
            'mysql' => 'DROP CHECK',
            'mariadb' => 'DROP CONSTRAINT',
            default => null,
        };

        if ($drop === null) {
            return;
        }

        foreach (['assessment_moments_status_check' => $status, 'assessment_moments_superseded_check' => $superseded] as $name => $expression) {
            DB::statement("ALTER TABLE assessment_moments {$drop} {$name}");
            DB::statement("ALTER TABLE assessment_moments ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }
};
