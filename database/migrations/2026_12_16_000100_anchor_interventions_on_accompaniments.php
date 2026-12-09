<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Medidas independentes da turma (E13, incremento F; docs/domain-model.md §10.14).
 *
 * UM SÓ SISTEMA DE MEDIDAS. Uma medida (`interventions`) passa a ter UMA de duas
 * âncoras, nunca as duas nem nenhuma:
 *  - a TURMA, como sempre: `class_id` preenchido, alvo aluno/grupo/turma pelas
 *    inscrições. Nada muda nestas linhas: a migração não reescreve nenhuma;
 *  - o ALUNO NUM ACOMPANHAMENTO: `student_id` + `accompaniment_id` preenchidos,
 *    `class_id` nulo, alvo sempre «aluno» e sem inscrição (`enrollment_id` nulo).
 *
 * A coerência é uma CHECK em MySQL (como o resto do projeto: o SQLite dos testes
 * não as tem, e a aplicação garante-a por si). As chaves novas são `restrict`:
 * nem um aluno nem um acompanhamento desaparecem levando as medidas atrás.
 *
 * `application_context` é o «contexto» curto da medida («recreio», «em todas as
 * disciplinas»): texto livre escrito por uma pessoa sobre uma criança, por isso
 * CIFRADO (cast `encrypted`, em `text`).
 *
 * `class_guidance` («Adaptações necessárias em aula») é o resumo curto, em
 * linguagem simples, do que fazer em aula — o que os professores da turma leem
 * PRIMEIRO. Também cifrado.
 *
 * Duas tabelas novas, ambas só para medidas ancoradas no aluno:
 *  - `intervention_subjects`: as disciplinas da organização a que a medida se
 *    aplica (nenhuma = todas);
 *  - `intervention_responsibles`: os profissionais da organização, nomeados, que
 *    também a implementam (nunca nomes em texto livre).
 */
return new class extends Migration
{
    private const ANCHOR_CHECK = "(class_id IS NOT NULL AND student_id IS NULL AND accompaniment_id IS NULL) OR (class_id IS NULL AND student_id IS NOT NULL AND accompaniment_id IS NOT NULL AND enrollment_id IS NULL AND target_type = 'student')";

    public function up(): void
    {
        if (! Schema::hasColumn('interventions', 'accompaniment_id')) {
            Schema::table('interventions', function (Blueprint $table): void {
                $table->foreignId('student_id')->nullable()->after('class_id')->constrained('students')->restrictOnDelete();
                $table->foreignId('accompaniment_id')->nullable()->after('student_id')->constrained('accompaniments')->restrictOnDelete();
                $table->text('application_context')->nullable()->after('tracking_indicator');
                $table->text('class_guidance')->nullable()->after('application_context');
                $table->index(['organization_id', 'student_id'], 'interventions_org_student_idx');
            });

            Schema::table('interventions', function (Blueprint $table): void {
                $table->foreignId('class_id')->nullable()->change();
            });
        }

        if (! Schema::hasTable('intervention_subjects')) {
            Schema::create('intervention_subjects', function (Blueprint $table): void {
                $table->id();
                // Pivô puro: a organização chega-se pela medida (a mesma convenção de
                // `intervention_enrollment` e `class_teachers`).
                $table->foreignId('intervention_id')->constrained('interventions')->cascadeOnDelete();
                $table->foreignId('subject_id')->constrained('subjects')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['intervention_id', 'subject_id'], 'intervention_subjects_unique');
            });
        }

        if (! Schema::hasTable('intervention_responsibles')) {
            Schema::create('intervention_responsibles', function (Blueprint $table): void {
                $table->id();
                // Pivô puro: a organização chega-se pela medida (a mesma convenção de
                // `intervention_enrollment` e `class_teachers`).
                $table->foreignId('intervention_id')->constrained('interventions')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['intervention_id', 'user_id'], 'intervention_responsibles_unique');
            });
        }

        $this->addCheck('interventions', 'interventions_anchor_check', self::ANCHOR_CHECK);
    }

    /**
     * Com medidas ancoradas no aluno gravadas a reversão RECUSA-SE: são a única cópia
     * dessa história e dos textos cifrados. O rollback é só de código.
     */
    public function down(): void
    {
        if (DB::table('interventions')->whereNull('class_id')->exists()) {
            throw new RuntimeException(
                'Há medidas ancoradas no aluno (sem turma) gravadas: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        $this->dropCheck('interventions', 'interventions_anchor_check');

        Schema::dropIfExists('intervention_responsibles');
        Schema::dropIfExists('intervention_subjects');

        if (Schema::hasColumn('interventions', 'accompaniment_id')) {
            Schema::table('interventions', function (Blueprint $table): void {
                $table->dropIndex('interventions_org_student_idx');
            });

            Schema::table('interventions', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('accompaniment_id');
                $table->dropConstrainedForeignId('student_id');
                $table->dropColumn(['application_context', 'class_guidance']);
            });

            Schema::table('interventions', function (Blueprint $table): void {
                $table->foreignId('class_id')->nullable(false)->change();
            });
        }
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
