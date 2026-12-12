<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * RAZÕES NOVAS no histórico da responsabilidade pela turma (`class_teaching_periods`), para as
 * substituições e a passagem de titularidade (docs/domain-model.md §2.2):
 *  - início: `substitution` (começou a substituir), `ownership_transfer` (recebeu a
 *    titularidade), `handover` (ficou com acesso de consulta para a passagem de testemunho);
 *  - fim: `substitution_ended` (a substituição terminou), `ownership_transfer` (deixou de ser
 *    titular), `handover_ended` (a passagem de testemunho terminou).
 *
 * Só alarga duas CHECK (MySQL/MariaDB; o SQLite não as tem). Não escreve em nenhuma linha.
 *
 * REVERSÃO: volta às listas anteriores; recusa-se quando já há períodos com uma razão nova,
 * que as listas antigas não aceitariam.
 */
return new class extends Migration
{
    private const START = "'class_created','assigned','restored','role_changed','backfilled','other'";

    private const END = "'member_left','member_removed','role_changed','other'";

    private const NEW_START = ['substitution', 'ownership_transfer', 'handover'];

    private const NEW_END = ['substitution_ended', 'ownership_transfer', 'handover_ended'];

    public function up(): void
    {
        $this->replaceChecks(
            self::START.",'".implode("','", self::NEW_START)."'",
            self::END.",'".implode("','", self::NEW_END)."'",
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('class_teaching_periods')) {
            return;
        }

        $inUse = DB::table('class_teaching_periods')
            ->whereIn('start_reason', self::NEW_START)
            ->orWhereIn('end_reason', self::NEW_END)
            ->exists();

        if ($inUse) {
            throw new RuntimeException(
                'Há períodos de substituição ou de passagem de titularidade no histórico: a migration não é reversível com esses dados. O rollback é só de código.'
            );
        }

        $this->replaceChecks(self::START, self::END);
    }

    private function replaceChecks(string $start, string $end): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach ([
            'class_teaching_periods_start_reason_check' => "start_reason IN ({$start})",
            'class_teaching_periods_end_reason_check' => "end_reason IS NULL OR end_reason IN ({$end})",
        ] as $name => $expression) {
            if ($this->hasCheck($name)) {
                DB::statement("ALTER TABLE class_teaching_periods DROP CONSTRAINT {$name}");
            }

            DB::statement("ALTER TABLE class_teaching_periods ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }

    private function hasCheck(string $name): bool
    {
        return DB::table('information_schema.table_constraints')
            ->where('constraint_schema', DB::connection()->getDatabaseName())
            ->where('table_name', 'class_teaching_periods')
            ->where('constraint_name', $name)
            ->where('constraint_type', 'CHECK')
            ->exists();
    }
};
