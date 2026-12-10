<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Objetivos individuais (E13, contributo 1, decisão 3; EE10, EE11): o objetivo de UM
 * aluno, ancorado num acompanhamento VIGENTE de quem o cria, com observações datadas e
 * revisões fundamentadas. docs/domain-model.md §10.15.
 *
 * UM SÓ REGISTO, VÁRIOS LEITORES. O objetivo é do aluno, na organização; quem o
 * acompanha hoje lê-o e escreve-o, nunca uma cópia. A autoria (`created_by`) e a âncora
 * (`accompaniment_id`) ficam para sempre: terminar o acompanhamento torna o objetivo
 * história, não o apaga.
 *
 * SEM QUANTIFICAÇÃO ARTIFICIAL. O indicador é de uma lista curta (`indicator_type`): uma
 * observação só leva o valor que esse tipo permite. Autonomia/necessidade de apoio,
 * apreciação do desempenho e valor do indicador são colunas SEPARADAS — nunca uma
 * pontuação, nunca uma média entre objetivos.
 *
 * TEXTO CIFRADO. Descrição, situação inicial, resultado pretendido, estratégias,
 * critérios, notas das observações e fundamentos das revisões são escritos por uma
 * pessoa sobre uma criança: `text` cifrado (cast `encrypted`). Nenhum campo clínico,
 * nenhum anexo. A descrição é nula só depois do encerramento de uma conta pessoal (o
 * esqueleto fica, os textos saem); a aplicação exige-a sempre.
 *
 * CHAVES `restrict`: nada se apaga levando a história atrás. A referência opcional a
 * uma sessão do diário (`timetable_activity_session_id`) prepara o incremento seguinte;
 * também é `restrict`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('student_goals')) {
            Schema::create('student_goals', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                $table->foreignId('student_id')->constrained()->restrictOnDelete();
                $table->foreignId('accompaniment_id')->constrained()->restrictOnDelete();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->string('area', 40)->nullable();
                $table->text('description')->nullable();
                $table->text('initial_situation')->nullable();
                $table->text('expected_outcome')->nullable();
                $table->date('starts_on');
                $table->date('due_on')->nullable();
                $table->text('strategies')->nullable();
                $table->text('monitoring_criteria')->nullable();
                $table->string('indicator_type', 30)->default('narrative');
                $table->string('indicator_unit', 40)->nullable();
                $table->decimal('indicator_target', 8, 2)->nullable();
                $table->string('status', 30)->default('in_progress');
                $table->date('status_changed_on')->nullable();
                $table->foreignId('status_changed_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->boolean('share_with_class_teachers')->default(false);
                $table->foreignId('updated_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamps();

                $table->index(['organization_id', 'student_id', 'status'], 'student_goals_org_student_status_idx');
                $table->index(['organization_id', 'accompaniment_id'], 'student_goals_org_accompaniment_idx');
            });
        }

        if (! Schema::hasTable('student_goal_responsibles')) {
            // Os responsáveis: só utilizadores (nunca nomes em texto livre). A ligação ao
            // objetivo é `cascade` — é uma linha do objetivo —, a ao utilizador `restrict`.
            Schema::create('student_goal_responsibles', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('student_goal_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['student_goal_id', 'user_id'], 'student_goal_responsibles_unique');
            });
        }

        if (! Schema::hasTable('student_goal_observations')) {
            Schema::create('student_goal_observations', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                $table->foreignId('student_goal_id')->constrained()->restrictOnDelete();
                $table->date('observed_on');
                // O valor do indicador, só quando o tipo é numérico (frequência,
                // percentagem, duração em minutos). DECIMAL, nunca float.
                $table->decimal('value', 8, 2)->nullable();
                // O nível de uma escala qualitativa, só quando o indicador é essa escala.
                $table->string('scale_level', 30)->nullable();
                // Autonomia / necessidade de apoio — distinta do desempenho.
                $table->string('autonomy_level', 30)->nullable();
                // Apreciação do desempenho — distinta da autonomia e do valor.
                $table->string('performance', 30)->nullable();
                $table->text('note')->nullable();
                $table->foreignId('timetable_activity_session_id')->nullable()->constrained('timetable_activity_sessions')->restrictOnDelete();
                $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
                $table->timestamps();

                $table->index(['student_goal_id', 'observed_on'], 'student_goal_observations_goal_day_idx');
            });
        }

        if (! Schema::hasTable('student_goal_reviews')) {
            Schema::create('student_goal_reviews', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                $table->foreignId('student_goal_id')->constrained()->restrictOnDelete();
                $table->date('reviewed_on');
                $table->string('decision', 30);
                $table->text('grounds')->nullable();
                $table->foreignId('reviewed_by')->constrained('users')->restrictOnDelete();
                $table->timestamps();

                $table->index(['student_goal_id', 'reviewed_on'], 'student_goal_reviews_goal_day_idx');
            });
        }

        // Listas fechadas e coerência, na base de produção. (O SQLite dos testes não as
        // aplica; os pedidos e as ações validam em qualquer motor.)
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE student_goals ADD CONSTRAINT student_goals_indicator_check CHECK (indicator_type IN ('narrative','qualitative_scale','frequency','percentage','duration','autonomy_level'))");
            DB::statement("ALTER TABLE student_goals ADD CONSTRAINT student_goals_status_check CHECK (status IN ('in_progress','achieved','partially_achieved','not_achieved','suspended','replaced'))");
            DB::statement('ALTER TABLE student_goals ADD CONSTRAINT student_goals_dates_check CHECK (due_on IS NULL OR due_on >= starts_on)');
            DB::statement("ALTER TABLE student_goal_observations ADD CONSTRAINT student_goal_observations_autonomy_check CHECK (autonomy_level IS NULL OR autonomy_level IN ('independent','occasional_support','frequent_support','full_support'))");
            DB::statement("ALTER TABLE student_goal_observations ADD CONSTRAINT student_goal_observations_performance_check CHECK (performance IS NULL OR performance IN ('below_expected','as_expected','above_expected'))");
            DB::statement("ALTER TABLE student_goal_observations ADD CONSTRAINT student_goal_observations_scale_check CHECK (scale_level IS NULL OR scale_level IN ('not_started','emerging','developing','consolidated'))");
            DB::statement('ALTER TABLE student_goal_observations ADD CONSTRAINT student_goal_observations_value_check CHECK (value IS NULL OR value >= 0)');
            DB::statement("ALTER TABLE student_goal_reviews ADD CONSTRAINT student_goal_reviews_decision_check CHECK (decision IN ('keep','reformulate','conclude','suspend'))");
        }
    }

    /**
     * Com objetivos gravados a reversão RECUSA-SE: as tabelas são a única cópia dessa
     * história e dos textos cifrados. O rollback é só de código.
     */
    public function down(): void
    {
        foreach (['student_goal_reviews', 'student_goal_observations', 'student_goals'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException(
                    "{$table} tem registos: a migration não é reversível com dados. O rollback é só de código."
                );
            }
        }

        Schema::dropIfExists('student_goal_reviews');
        Schema::dropIfExists('student_goal_observations');
        Schema::dropIfExists('student_goal_responsibles');
        Schema::dropIfExists('student_goals');
    }
};
