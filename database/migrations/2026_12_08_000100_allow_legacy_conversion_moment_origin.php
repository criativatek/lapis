<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nova origem dos momentos de consolidação: `legacy_conversion` (E08, conclusão).
 *
 * Uma Pauta guardada ou uma avaliação intercalar anterior à consolidação histórica
 * passa a ter um cabeçalho que aponta para o conteúdo que já existe, sem o tocar. Uma
 * pauta guardada sozinha é UMA leitura (a do período ou a acumulada): a outra nunca foi
 * capturada e não se reconstrói com o estado de hoje.
 *
 * O CHECK da origem aceita o valor novo. O do conteúdo passa a aceitar, SÓ com essa
 * origem, exatamente uma pauta e nenhuma intercalar; as duas pautas já não são
 * admitidas com essa origem, e os momentos das outras origens continuam a exigir as
 * duas pautas ou a intercalar. Os CHECKs só existem em MySQL/MariaDB, como nos restantes
 * da tabela; o SQLite dos testes não os aplica e o serviço e o validador do restauro
 * garantem as mesmas invariantes.
 *
 * `down()` recusa-se, sem alterar nada, se existir um momento convertido: reescrever-lhe
 * a origem ou o conteúdo seria falsificar o registo.
 */
return new class extends Migration
{
    private const ORIGINS_BEFORE = "origin IN ('evaluation_sheet', 'inovar_export', 'interim_assessment', 'classification_publish')";

    private const CONTENT_BEFORE = '(period_sheet_id IS NOT NULL AND accumulated_sheet_id IS NOT NULL AND interim_assessment_id IS NULL)'
        .' OR (period_sheet_id IS NULL AND accumulated_sheet_id IS NULL AND interim_assessment_id IS NOT NULL)';

    public function up(): void
    {
        $this->replaceChecks(
            "origin IN ('evaluation_sheet', 'inovar_export', 'interim_assessment', 'classification_publish', 'legacy_conversion')",
            "(period_sheet_id IS NOT NULL AND accumulated_sheet_id IS NOT NULL AND interim_assessment_id IS NULL AND origin <> 'legacy_conversion')"
            .' OR (period_sheet_id IS NULL AND accumulated_sheet_id IS NULL AND interim_assessment_id IS NOT NULL)'
            ." OR (origin = 'legacy_conversion' AND interim_assessment_id IS NULL"
            .' AND ((period_sheet_id IS NOT NULL AND accumulated_sheet_id IS NULL) OR (period_sheet_id IS NULL AND accumulated_sheet_id IS NOT NULL)))',
        );
    }

    public function down(): void
    {
        if (DB::table('assessment_moments')->where('origin', 'legacy_conversion')->exists()) {
            throw new RuntimeException(
                'Não é possível reverter: existem momentos de consolidação convertidos do histórico anterior. Nenhum é apagado nem alterado por esta migração.',
            );
        }

        $this->replaceChecks(self::ORIGINS_BEFORE, self::CONTENT_BEFORE);
    }

    protected function replaceChecks(string $origin, string $content): void
    {
        $drop = match (DB::connection()->getDriverName()) {
            'mysql' => 'DROP CHECK',
            'mariadb' => 'DROP CONSTRAINT',
            default => null,
        };

        if ($drop === null) {
            return;
        }

        foreach (['assessment_moments_origin_check' => $origin, 'assessment_moments_content_check' => $content] as $name => $expression) {
            DB::statement("ALTER TABLE assessment_moments {$drop} {$name}");
            DB::statement("ALTER TABLE assessment_moments ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }
};
