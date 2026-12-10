<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Perfil pedagógico do aluno e atividades externas (E13, contributo 1, decisão 5;
 * docs/domain-model.md §10.20).
 *
 *  - `student_pedagogical_profiles`: UM perfil por aluno, da ORGANIZAÇÃO (não da turma):
 *    interesses e potencialidades, em texto opcional e cifrado em repouso. Cada parte guarda
 *    quem a mudou por último e quando (`*_updated_by`, `*_updated_at`) — sem história campo a
 *    campo. `lock_version` é o bloqueio otimista do registo inteiro (a mesma regra do caderno
 *    da turma e das classificações).
 *  - `student_external_activities`: a lista curta das atividades extraescolares
 *    pedagogicamente relevantes — rótulo (cifrado), dia da semana e horas opcionais e uma
 *    nota curta (cifrada). `kind` existe para que a representação aceite, um dia, outro tipo:
 *    HOJE só `extracurricular` (o CHECK em MySQL e a validação em qualquer motor). O tipo
 *    reservado `technical_intervention` está descrito no domain-model, com as salvaguardas
 *    que têm de existir antes de o abrir; não se aceita.
 *
 * ADITIVA: duas tabelas novas, nenhuma linha reescrita. Sem chave para `accompaniments`.
 * Com dados gravados a reversão RECUSA-SE: são a única cópia do que se escreveu. O rollback
 * é só de código.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('student_pedagogical_profiles')) {
            Schema::create('student_pedagogical_profiles', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                // Um perfil por aluno (o aluno é de uma organização só).
                $table->foreignId('student_id')->unique()->constrained('students')->restrictOnDelete();
                $table->text('interests')->nullable();
                $table->foreignId('interests_updated_by')->nullable()->constrained('users', 'id', 'spp_interests_by_fk')->restrictOnDelete();
                $table->timestamp('interests_updated_at')->nullable();
                $table->text('strengths')->nullable();
                $table->foreignId('strengths_updated_by')->nullable()->constrained('users', 'id', 'spp_strengths_by_fk')->restrictOnDelete();
                $table->timestamp('strengths_updated_at')->nullable();
                $table->foreignId('activities_updated_by')->nullable()->constrained('users', 'id', 'spp_activities_by_fk')->restrictOnDelete();
                $table->timestamp('activities_updated_at')->nullable();
                $table->unsignedInteger('lock_version')->default(0);
                $table->foreignId('created_by')->constrained('users', 'id', 'spp_created_by_fk')->restrictOnDelete();
                $table->timestamps();

                $table->index('organization_id', 'spp_organization_idx');
            });
        }

        $createsActivities = ! Schema::hasTable('student_external_activities');

        if ($createsActivities) {
            Schema::create('student_external_activities', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                $table->foreignId('student_pedagogical_profile_id')->constrained('student_pedagogical_profiles', 'id', 'sea_profile_fk')->restrictOnDelete();
                $table->string('kind', 40)->default('extracurricular');
                $table->text('label');
                // ISO: 1 = segunda-feira … 7 = domingo. Opcional.
                $table->unsignedTinyInteger('weekday')->nullable();
                $table->time('starts_at')->nullable();
                $table->time('ends_at')->nullable();
                $table->text('note')->nullable();
                $table->unsignedSmallInteger('position')->default(0);
                $table->foreignId('created_by')->constrained('users', 'id', 'sea_created_by_fk')->restrictOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users', 'id', 'sea_updated_by_fk')->restrictOnDelete();
                $table->timestamps();

                $table->index(['student_pedagogical_profile_id', 'position'], 'sea_profile_position_idx');
            });
        }

        // Listas fechadas e coerência, na base de produção. (O SQLite dos testes não as aplica;
        // o pedido e a ação validam em qualquer motor.) Só com a tabela acabada de criar: correr
        // `up()` outra vez não volta a acrescentar as restrições.
        if ($createsActivities && in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE student_external_activities ADD CONSTRAINT sea_kind_check CHECK (kind IN ('extracurricular'))");
            DB::statement('ALTER TABLE student_external_activities ADD CONSTRAINT sea_weekday_check CHECK (weekday IS NULL OR (weekday BETWEEN 1 AND 7))');
            DB::statement('ALTER TABLE student_external_activities ADD CONSTRAINT sea_times_check CHECK ((starts_at IS NULL AND ends_at IS NULL) OR (starts_at IS NOT NULL AND ends_at IS NOT NULL AND weekday IS NOT NULL AND starts_at < ends_at))');
        }
    }

    /**
     * Com perfis ou atividades gravados a reversão RECUSA-SE: são a única cópia desse registo.
     */
    public function down(): void
    {
        if (
            (Schema::hasTable('student_pedagogical_profiles') && DB::table('student_pedagogical_profiles')->exists())
            || (Schema::hasTable('student_external_activities') && DB::table('student_external_activities')->exists())
        ) {
            throw new RuntimeException(
                'Há perfis pedagógicos ou atividades externas gravados: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        Schema::dropIfExists('student_external_activities');
        Schema::dropIfExists('student_pedagogical_profiles');
    }
};
