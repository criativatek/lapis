<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * APOIOS POR AGENDAR numa reatribuição (E13, EE19; docs/domain-model.md §10.19).
 *
 * Quem reatribui um acompanhamento escolhe que apoios do profissional anterior passam com o
 * aluno. A participação do aluno nesse apoio termina (a linha fica, com a data de saída) e o
 * aluno fica À ESPERA de um apoio do novo profissional. Um apoio do horário é sempre um bloco
 * com dia e horas (`timetable_activities`: `day_of_week`, `starts_at`, `ends_at` são NOT NULL e
 * têm CHECK) — um apoio «sem horário» não é um estado válido, e copiar o dia, a hora ou o local
 * de quem saía transferiria um compromisso pessoal dele. Por isso a espera tem a sua linha, e
 * só ela: o aluno, o acompanhamento novo (de quem agenda), o anterior, o apoio de onde veio, a
 * modalidade (a natureza do apoio, não um compromisso) e desde quando.
 *
 * Nada mais se guarda: deixa de estar «por agendar» quando o aluno entra num apoio do novo
 * profissional (regra derivada em SupportHandover::scopePendingFor), sem escrita nenhuma.
 *
 * CHAVES `restrict` para o que é história (organização, aluno, acompanhamentos, autor); o
 * apoio de origem é do horário PESSOAL de quem saía (CASCADE com a conta dele) e por isso fica
 * nulo se for apagado. Só existe numa instituição (a reatribuição é institucional): não viaja
 * no backup pessoal.
 *
 * Com linhas gravadas, a reversão RECUSA-SE (são a única memória do que foi escolhido). O
 * rollback é só de código.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('support_handovers')) {
            return;
        }

        Schema::create('support_handovers', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('student_id')->constrained()->restrictOnDelete();
            $table->foreignId('accompaniment_id')->constrained()->restrictOnDelete();
            $table->foreignId('from_accompaniment_id')->constrained('accompaniments')->restrictOnDelete();
            $table->foreignId('from_activity_id')->nullable()->constrained('timetable_activities')->nullOnDelete();
            $table->string('modality', 40)->nullable();
            $table->date('starts_on');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'accompaniment_id'], 'support_handovers_org_accompaniment_idx');
        });

        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE support_handovers ADD CONSTRAINT support_handovers_modality_check CHECK (modality IS NULL OR modality IN ('individual_support','group_support','in_class_intervention','professional_collaboration','other'))");
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('support_handovers')) {
            return;
        }

        if (DB::table('support_handovers')->exists()) {
            throw new RuntimeException(
                'Há apoios por agendar gravados de reatribuições: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        Schema::dropIfExists('support_handovers');
    }
};
