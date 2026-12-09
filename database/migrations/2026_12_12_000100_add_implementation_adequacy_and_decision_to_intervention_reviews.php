<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Três elementos opcionais e independentes numa revisão de medida (D11):
 * a implementação (a medida está a ser executada como previsto?), a
 * adequação (continua a responder às necessidades do aluno?) e a decisão
 * fundamentada (manter, reformular, reforçar, reduzir, cessar, propor outra).
 *
 * ADITIVA: três colunas nulas. Nada do que já está guardado muda — a
 * apreciação `effectiveness` e as notas ficam como estão, e uma revisão antiga
 * lê-se com os três elementos em branco («não avaliada», nunca um valor
 * negativo). A decisão não altera o estado da medida: é um registo, não uma
 * ação.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intervention_reviews', function (Blueprint $table): void {
            $table->string('implementation', 24)->nullable()->after('effectiveness');
            $table->string('adequacy', 24)->nullable()->after('implementation');
            $table->string('decision', 24)->nullable()->after('adequacy');
        });

        $this->addCheck('intervention_reviews', 'intervention_reviews_implementation_check', "implementation IS NULL OR implementation IN ('as_planned','partially','not_implemented','undetermined')");
        $this->addCheck('intervention_reviews', 'intervention_reviews_adequacy_check', "adequacy IS NULL OR adequacy IN ('adequate','partly_adequate','no_longer_adequate','undetermined')");
        $this->addCheck('intervention_reviews', 'intervention_reviews_decision_check', "decision IS NULL OR decision IN ('maintain','reformulate','reinforce','reduce','cease','propose_another')");
    }

    public function down(): void
    {
        foreach (['implementation', 'adequacy', 'decision'] as $column) {
            $this->dropCheck('intervention_reviews', "intervention_reviews_{$column}_check");
        }

        Schema::table('intervention_reviews', function (Blueprint $table): void {
            $table->dropColumn(['implementation', 'adequacy', 'decision']);
        });
    }

    protected function addCheck(string $table, string $name, string $expression): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }

    protected function dropCheck(string $table, string $name): void
    {
        $driver = DB::connection()->getDriverName();

        if (! in_array($driver, ['mysql', 'mariadb'], true)) {
            return;
        }

        $clause = $driver === 'mariadb' ? 'DROP CONSTRAINT' : 'DROP CHECK';

        try {
            DB::statement("ALTER TABLE {$table} {$clause} {$name}");
        } catch (QueryException $exception) {
            if (! str_contains($exception->getMessage(), $name)) {
                throw $exception;
            }
        }
    }
};
