<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Apoios no horário e diário de intervenção (E13, incremento D; EE08 e EE09).
 *
 * ESTENDE, NÃO CRIA UM HORÁRIO PARALELO. Um apoio continua a ser uma «outra
 * atividade» do horário (`timetable_activities`, tipo `student_support`) e o
 * diário continua a nascer das suas sessões (`timetable_activity_sessions`):
 *
 *  - a atividade ganha a modalidade e o local, e os participantes (alunos com
 *    data de entrada e de saída: quem sai fica nas sessões anteriores);
 *  - a sessão ganha o estado «parcialmente realizada», a duração real, os
 *    próximos passos, o motivo de não realização, a ligação à sessão original
 *    quando foi reagendada, e as ligações às medidas ativas dos participantes;
 *  - cada sessão com participantes guarda, POR ALUNO, a presença e uma
 *    observação individual (cifrada) que o autor pode partilhar com os
 *    professores da turma.
 *
 * UMA SESSÃO COM PARTICIPANTES É HISTÓRIA DO ACOMPANHAMENTO, não nota pessoal
 * (D8). A chave `session_id` dos participantes é RESTRICT: apagar uma sessão —
 * em cascata com a conta do autor, que é CASCADE para as sessões sem alunos —
 * falha enquanto houver participantes. É o mesmo desenho de
 * `lesson_attendances` (RESTRICT para a história que não se apaga) aplicado
 * linha a linha: sem participantes tudo se comporta como antes. A chave do
 * aluno e a da organização são RESTRICT pela mesma razão.
 *
 * Os textos novos (`next_steps` e `observation`) guardam-se CIFRADOS. O
 * sumário já existente mantém a coluna: quando a sessão tem participantes passa
 * a escrever-se cifrado com um prefixo (`has_participants` decide), e as linhas
 * antigas continuam a ler-se tal como estão.
 *
 * Sem backfill: nenhuma sessão nem atividade existente muda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('timetable_activities', function (Blueprint $table): void {
            $table->string('modality', 40)->nullable()->after('kind');
            $table->string('location', 80)->nullable()->after('modality');
        });

        $this->addCheck(
            'timetable_activities',
            'timetable_activities_modality_check',
            "modality IS NULL OR modality IN ('individual_support','group_support','in_class_intervention','professional_collaboration','other')",
        );

        Schema::table('timetable_activity_sessions', function (Blueprint $table): void {
            $table->unsignedSmallInteger('duration_minutes')->nullable()->after('ends_at');
            $table->text('next_steps')->nullable()->after('summary');
            $table->boolean('share_next_steps')->default(false)->after('next_steps');
            $table->string('not_held_reason', 24)->nullable()->after('status');
            $table->boolean('has_participants')->default(false)->after('not_held_reason');
            $table->foreignId('rescheduled_from_id')->nullable()->after('has_participants')
                ->constrained('timetable_activity_sessions')->nullOnDelete();
        });

        $this->dropCheck('timetable_activity_sessions', 'timetable_activity_sessions_status_check');
        $this->addCheck('timetable_activity_sessions', 'timetable_activity_sessions_status_check', "status IN ('planned','done','partial','not_held')");
        $this->addCheck('timetable_activity_sessions', 'timetable_activity_sessions_duration_check', 'duration_minutes IS NULL OR duration_minutes BETWEEN 1 AND 1440');
        $this->addCheck(
            'timetable_activity_sessions',
            'timetable_activity_sessions_reason_check',
            "not_held_reason IS NULL OR not_held_reason IN ('students_absent','teacher_absent','school_activity','holiday_or_break','other')",
        );

        Schema::create('timetable_activity_participants', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('timetable_activity_id')->constrained('timetable_activities')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('students')->restrictOnDelete();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->timestamps();

            $table->index(['timetable_activity_id', 'student_id'], 'timetable_activity_participants_activity_student_idx');
            $table->index(['organization_id', 'student_id'], 'timetable_activity_participants_org_student_idx');
        });

        $this->addCheck('timetable_activity_participants', 'timetable_activity_participants_dates_check', 'ends_on IS NULL OR ends_on >= starts_on');

        Schema::create('timetable_activity_session_participants', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            // Nome da chave escolhido à mão: o automático passa os 64 caracteres do MySQL.
            $table->foreignId('timetable_activity_session_id')->constrained('timetable_activity_sessions', 'id', 'tasp_session_fk')->restrictOnDelete();
            $table->foreignId('student_id')->constrained('students')->restrictOnDelete();
            $table->string('presence', 16);
            $table->text('observation')->nullable();
            $table->boolean('share_with_class_teachers')->default(false);
            $table->timestamps();

            $table->unique(['timetable_activity_session_id', 'student_id'], 'timetable_activity_session_participants_unique');
            $table->index(['organization_id', 'student_id'], 'timetable_activity_session_participants_org_student_idx');
        });

        $this->addCheck('timetable_activity_session_participants', 'timetable_activity_session_participants_presence_check', "presence IN ('present','absent','partial')");

        Schema::create('timetable_activity_session_interventions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('timetable_activity_session_id')->constrained('timetable_activity_sessions', 'id', 'tasi_session_fk')->cascadeOnDelete();
            $table->foreignId('intervention_id')->constrained('interventions', 'id', 'tasi_intervention_fk')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['timetable_activity_session_id', 'intervention_id'], 'timetable_activity_session_interventions_unique');
        });
    }

    /**
     * Com participantes, registos de sessões ou apoios gravados a reversão
     * RECUSA-SE: as tabelas novas são a única cópia dessa história e dos
     * textos cifrados. O rollback é só de código (docs/activity-sessions-recovery.md).
     */
    public function down(): void
    {
        if (
            DB::table('timetable_activity_participants')->exists()
            || DB::table('timetable_activity_session_participants')->exists()
            || DB::table('timetable_activity_sessions')->where(fn ($query) => $query
                ->where('status', 'partial')
                ->orWhere('has_participants', true)
                ->orWhereNotNull('next_steps')
                ->orWhereNotNull('rescheduled_from_id')
                ->orWhereNotNull('not_held_reason'))->exists()
            || DB::table('timetable_activities')->where(fn ($query) => $query->whereNotNull('modality')->orWhereNotNull('location'))->exists()
        ) {
            throw new RuntimeException(
                'Há apoios com participantes ou diário de intervenção gravados: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        Schema::dropIfExists('timetable_activity_session_interventions');
        Schema::dropIfExists('timetable_activity_session_participants');
        Schema::dropIfExists('timetable_activity_participants');

        $this->dropCheck('timetable_activity_sessions', 'timetable_activity_sessions_reason_check');
        $this->dropCheck('timetable_activity_sessions', 'timetable_activity_sessions_duration_check');
        $this->dropCheck('timetable_activity_sessions', 'timetable_activity_sessions_status_check');
        $this->addCheck('timetable_activity_sessions', 'timetable_activity_sessions_status_check', "status IN ('planned','done','not_held')");

        Schema::table('timetable_activity_sessions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('rescheduled_from_id');
            $table->dropColumn(['duration_minutes', 'next_steps', 'share_next_steps', 'not_held_reason', 'has_participants']);
        });

        $this->dropCheck('timetable_activities', 'timetable_activities_modality_check');

        Schema::table('timetable_activities', function (Blueprint $table): void {
            $table->dropColumn(['modality', 'location']);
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
