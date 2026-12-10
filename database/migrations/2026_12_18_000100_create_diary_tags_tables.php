<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Diário com etiquetas (E13, contributo 1 de docentes, decisão 4; docs/domain-model.md §10.16).
 *
 * UMA BIBLIOTECA PEQUENA E PRÓPRIA, NÃO A BIBLIOTECA PEDAGÓGICA. As etiquetas são o
 * vocabulário de trabalho de cada profissional — «Reeducação da leitura», «Exercícios com
 * dinheiro» —, pessoais por utilizador, com um conjunto do sistema (organization_id e user_id
 * NULL, `code` estável). `report_library_entries` é por organização (partilhada por todos os
 * membros de uma instituição) e alimenta os relatórios; aqui a etiqueta pessoal é PRIVADA do
 * seu dono e tem favoritos e etiquetas escondidas por pessoa.
 *
 *  - `diary_tags`: o rótulo (curto), a área (a mesma lista dos objetivos, `GoalArea`; nunca um
 *    diagnóstico) e uma frase opcional para o sumário gerado. O rótulo é nulo só depois do
 *    encerramento de uma conta pessoal (os textos saem, o esqueleto fica); a aplicação
 *    exige-o sempre. Arquivar não apaga: as sessões continuam a apontar para a etiqueta.
 *  - `diary_tag_preferences`: favorita / escondida, por pessoa e organização — também para as
 *    etiquetas do sistema, que não se editam.
 *  - `timetable_activity_session_tags`: as etiquetas de uma sessão (várias). A chave da sessão
 *    é `cascade` (uma sessão sem alunos ainda se apaga com a conta); a da etiqueta `restrict`.
 *  - `timetable_activity_session_goals`: os objetivos TRABALHADOS na sessão, por aluno (o
 *    aluno é o do objetivo). Sessão `cascade`, objetivo `restrict`.
 *  - `timetable_activity_session_participants.appraisal`: a apreciação qualitativa da sessão,
 *    por aluno — lista fechada e curta, opcional.
 *
 * O conjunto do sistema é dado de referência: entra aqui, em todos os ambientes, idempotente
 * pelo `code`. Exatamente os exemplos aprovados; sem frases inventadas.
 */
return new class extends Migration
{
    /**
     * As etiquetas do sistema: código estável → [rótulo, área].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const SYSTEM_TAGS = [
        'attention_maintenance' => ['Promoção da manutenção da atenção', 'self_regulation'],
        'notebook_organisation' => ['Organização de apontamentos no caderno diário', 'organisation'],
        'reading_reeducation' => ['Reeducação da leitura', 'reading'],
        'writing_reeducation' => ['Reeducação da escrita', 'writing'],
        'emotion_regulation' => ['Regulação de emoções', 'self_regulation'],
        'behaviour_regulation' => ['Regulação de comportamentos', 'self_regulation'],
        'calculation_exercises' => ['Exercícios de cálculo', 'mathematics'],
        'reading_practice' => ['Treino de leitura', 'reading'],
        'guided_interpretation' => ['Interpretação orientada', 'reading'],
        'everyday_problem_solving' => ['Resolução de problemas do quotidiano', 'functional_skills'],
        'goal_setting' => ['Definição de objetivos a curto e médio prazo', 'work_methods'],
        'money_exercises' => ['Exercícios com dinheiro', 'functional_skills'],
        'autonomous_study' => ['Estratégias de estudo autónomo', 'work_methods'],
        'social_communication' => ['Comunicação em sociedade', 'communication'],
        'self_knowledge' => ['Exercícios de autoconhecimento', 'self_regulation'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('diary_tags')) {
            Schema::create('diary_tags', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                // NULL nas duas = etiqueta do sistema (só leitura, global).
                $table->foreignId('organization_id')->nullable()->constrained()->restrictOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
                $table->string('code', 60)->nullable()->unique();
                $table->string('label', 80)->nullable();
                $table->string('area', 40)->nullable();
                $table->string('default_sentence', 300)->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();

                $table->index(['organization_id', 'user_id'], 'diary_tags_org_user_idx');
            });
        }

        if (! Schema::hasTable('diary_tag_preferences')) {
            Schema::create('diary_tag_preferences', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
                $table->foreignId('diary_tag_id')->constrained('diary_tags')->cascadeOnDelete();
                $table->boolean('favourite')->default(false);
                $table->boolean('hidden')->default(false);
                $table->timestamps();

                $table->unique(['organization_id', 'user_id', 'diary_tag_id'], 'diary_tag_preferences_unique');
            });
        }

        if (! Schema::hasTable('timetable_activity_session_tags')) {
            Schema::create('timetable_activity_session_tags', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('timetable_activity_session_id')->constrained('timetable_activity_sessions', 'id', 'tast_session_fk')->cascadeOnDelete();
                $table->foreignId('diary_tag_id')->constrained('diary_tags', 'id', 'tast_tag_fk')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['timetable_activity_session_id', 'diary_tag_id'], 'timetable_activity_session_tags_unique');
                $table->index('diary_tag_id', 'timetable_activity_session_tags_tag_idx');
            });
        }

        if (! Schema::hasTable('timetable_activity_session_goals')) {
            Schema::create('timetable_activity_session_goals', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('timetable_activity_session_id')->constrained('timetable_activity_sessions', 'id', 'tasg_session_fk')->cascadeOnDelete();
                $table->foreignId('student_goal_id')->constrained('student_goals', 'id', 'tasg_goal_fk')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['timetable_activity_session_id', 'student_goal_id'], 'timetable_activity_session_goals_unique');
                $table->index('student_goal_id', 'timetable_activity_session_goals_goal_idx');
            });
        }

        if (! Schema::hasColumn('timetable_activity_session_participants', 'appraisal')) {
            Schema::table('timetable_activity_session_participants', function (Blueprint $table): void {
                $table->string('appraisal', 30)->nullable()->after('presence');
            });
        }

        $now = now();

        foreach (array_keys(self::SYSTEM_TAGS) as $position => $code) {
            if (DB::table('diary_tags')->where('code', $code)->exists()) {
                continue;
            }

            [$label, $area] = self::SYSTEM_TAGS[$code];

            DB::table('diary_tags')->insert([
                'ulid' => (string) Str::ulid(),
                'organization_id' => null,
                'user_id' => null,
                'code' => $code,
                'label' => $label,
                'area' => $area,
                'default_sentence' => null,
                'sort_order' => $position + 1,
                'archived_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Listas fechadas e coerência, na base de produção. (O SQLite dos testes não as
        // aplica; os pedidos e as ações validam em qualquer motor.)
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE diary_tags ADD CONSTRAINT diary_tags_owner_check CHECK ((organization_id IS NULL AND user_id IS NULL AND code IS NOT NULL) OR (organization_id IS NOT NULL AND user_id IS NOT NULL AND code IS NULL))');
            DB::statement("ALTER TABLE diary_tags ADD CONSTRAINT diary_tags_area_check CHECK (area IS NULL OR area IN ('communication','language','reading','writing','mathematics','autonomy','organisation','work_methods','social_skills','self_regulation','participation','functional_skills','transition','other'))");
            DB::statement("ALTER TABLE timetable_activity_session_participants ADD CONSTRAINT tasp_appraisal_check CHECK (appraisal IS NULL OR appraisal IN ('with_difficulty','with_some_support','as_expected','above_expected'))");
        }
    }

    /**
     * Com etiquetas pessoais, ligações ou apreciações gravadas a reversão RECUSA-SE: são a
     * única cópia desse registo. O rollback é só de código.
     */
    public function down(): void
    {
        if (
            (Schema::hasTable('diary_tags') && DB::table('diary_tags')->whereNotNull('user_id')->exists())
            || (Schema::hasTable('timetable_activity_session_tags') && DB::table('timetable_activity_session_tags')->exists())
            || (Schema::hasTable('timetable_activity_session_goals') && DB::table('timetable_activity_session_goals')->exists())
            || (Schema::hasColumn('timetable_activity_session_participants', 'appraisal') && DB::table('timetable_activity_session_participants')->whereNotNull('appraisal')->exists())
        ) {
            throw new RuntimeException(
                'O diário com etiquetas tem registos: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) && Schema::hasColumn('timetable_activity_session_participants', 'appraisal')) {
            $clause = DB::connection()->getDriverName() === 'mariadb' ? 'DROP CONSTRAINT' : 'DROP CHECK';
            DB::statement("ALTER TABLE timetable_activity_session_participants {$clause} tasp_appraisal_check");
        }

        if (Schema::hasColumn('timetable_activity_session_participants', 'appraisal')) {
            Schema::table('timetable_activity_session_participants', function (Blueprint $table): void {
                $table->dropColumn('appraisal');
            });
        }

        Schema::dropIfExists('timetable_activity_session_goals');
        Schema::dropIfExists('timetable_activity_session_tags');
        Schema::dropIfExists('diary_tag_preferences');
        Schema::dropIfExists('diary_tags');
    }
};
