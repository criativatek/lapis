<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Estende às Pautas guardadas e aos momentos de consolidação a mesma correção
 * de autoria que 2026_09_22_000100 e 2026_11_10_000500 já fizeram aos outros
 * registos pedagógicos (E08, terceira etapa: exportação e restauro dos momentos).
 *
 * `evaluation_sheet_exports.exported_by` e `assessment_moments.confirmed_by`
 * eram `NOT NULL` porque, dentro da aplicação, quem guarda uma pauta ou
 * consolida um momento é sempre uma conta viva. Num RESTAURO isso deixa de
 * valer: o autor original pode ter mudado de email, a turma de professor, ou os
 * dados estar a ser restaurados noutra conta autorizada. O restauro só tinha
 * duas saídas — inventar um autor ou recusar o registo — e nenhuma é aceitável
 * (docs/backup-schema.md, «Autoria»).
 *
 * `NULL` significa, portanto, UMA coisa: a autoria original não pôde ser
 * associada a uma conta desta instalação e o sistema recusou-se a adivinhar. Os
 * caminhos de criação da aplicação (`CaptureEvaluationSheet`,
 * `ConsolidateAssessmentMoment`, `RectifyAssessmentMoment`) continuam a gravar
 * sempre o utilizador autenticado. A interface diz «Autor original não
 * identificado» onde hoje diz quem confirmou. As CHECKs de `assessment_moments`
 * não olham para esta coluna.
 *
 * Só alarga: em MySQL, `NOT NULL` → `NULL` numa coluna com chave estrangeira
 * não toca na chave.
 */
return new class extends Migration
{
    /**
     * Tabela => coluna do autor; todas são `foreignId` para `users` com
     * `ON DELETE RESTRICT`.
     *
     * @var array<string, string>
     */
    private const AUTHOR_COLUMNS = [
        'evaluation_sheet_exports' => 'exported_by',
        'assessment_moments' => 'confirmed_by',
    ];

    public function up(): void
    {
        foreach (self::AUTHOR_COLUMNS as $table => $column) {
            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $blueprint->foreignId($column)->nullable()->change();
            });
        }
    }

    /**
     * Tudo ou nada, nas mesmas três fases de 2026_09_22_000100 (ver aí a razão
     * do erro 1832 do MySQL): proteção dos dados, verificação do esquema e só
     * depois a escrita, desfazendo o que já foi feito se uma tabela falhar.
     */
    public function down(): void
    {
        $this->refuseIfAnyAuthorIsUnresolved();
        $this->refuseIfSchemaIsNotAsExpected();

        /** @var array<string, string> $reverted */
        $reverted = [];

        try {
            foreach (self::AUTHOR_COLUMNS as $table => $column) {
                $this->restoreNotNull($table, $column);
                $reverted[$table] = $column;
            }
        } catch (Throwable $exception) {
            foreach ($reverted as $table => $column) {
                Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                    $blueprint->foreignId($column)->nullable()->change();
                });
            }

            Log::error('migration.rollback_reverted_partial_work', [
                'migration' => self::class,
                'undone' => array_keys($reverted),
                'exception' => $exception->getMessage(),
            ]);

            throw $exception;
        }
    }

    private function refuseIfAnyAuthorIsUnresolved(): void
    {
        $blocking = [];

        foreach (self::AUTHOR_COLUMNS as $table => $column) {
            $count = DB::table($table)->whereNull($column)->count();

            if ($count > 0) {
                $blocking[] = "{$table}.{$column} ({$count})";
            }
        }

        if ($blocking === []) {
            return;
        }

        $message = 'Não é possível reverter: existem registos restaurados sem autoria resolvida em '
            .implode(', ', $blocking)
            .'. Resolva a autoria desses registos antes de reverter — nenhum é apagado por esta migração.';

        Log::error('migration.rollback_blocked', ['migration' => self::class, 'blocking' => $blocking]);

        throw new RuntimeException($message);
    }

    private function refuseIfSchemaIsNotAsExpected(): void
    {
        $problems = [];

        foreach (self::AUTHOR_COLUMNS as $table => $column) {
            if (! Schema::hasTable($table)) {
                $problems[] = "{$table} (tabela inexistente)";

                continue;
            }

            if (! Schema::hasColumn($table, $column)) {
                $problems[] = "{$table}.{$column} (coluna inexistente)";

                continue;
            }

            if (! $this->isNullable($table, $column)) {
                $problems[] = "{$table}.{$column} (já é NOT NULL)";
            }
        }

        if ($problems === []) {
            return;
        }

        $message = 'Não é possível reverter: o esquema não está no estado que esta migração deixou — '
            .implode(', ', $problems)
            .'. Verifique se uma reversão anterior ficou a meio antes de tentar de novo.';

        Log::error('migration.rollback_schema_unexpected', ['migration' => self::class, 'problems' => $problems]);

        throw new RuntimeException($message);
    }

    private function restoreNotNull(string $table, string $column): void
    {
        Schema::table($table, function (Blueprint $blueprint) use ($column): void {
            $blueprint->dropForeign([$column]);
        });

        try {
            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $blueprint->foreignId($column)->nullable(false)->change();
            });
        } finally {
            Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                $blueprint->foreign($column)->references('id')->on('users')->restrictOnDelete();
            });
        }
    }

    private function isNullable(string $table, string $column): bool
    {
        foreach (Schema::getColumns($table) as $definition) {
            if ($definition['name'] === $column) {
                return (bool) $definition['nullable'];
            }
        }

        return false;
    }
};
