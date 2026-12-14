<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * UNIFICAÇÃO DE ALUNOS (docs/domain-model.md §10.25).
 *
 * `student_merges`: uma linha por registo de aluno absorvido noutro. O registo absorvido já
 * não existe (saiu, vazio, na mesma transação), mas o seu ulid continua a ser reconhecido —
 * um backup anterior ou uma ligação antiga encontram o aluno que ficou — e o suporte tem o
 * que precisa para reverter: o manifesto (tabela → ids movidos e removidos, sem conteúdo) e
 * os valores de identidade DESCARTADOS, cifrados (`encrypted:array`, por isso `text`).
 * Sem cascade: a história de uma unificação não desaparece por trás de outro apagar.
 *
 * `student_distinctions`: «são alunos diferentes». O par deixa de ser sugerido. O par
 * guarda-se ordenado (`student_low_id` < `student_high_id`) para existir uma só linha por par.
 *
 * ADITIVA E IDEMPOTENTE: não escreve em nenhuma linha existente.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('student_merges')) {
            Schema::create('student_merges', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('organization_id')->constrained('organizations', 'id', 'student_merges_organization_fk')->restrictOnDelete();
                $table->foreignId('kept_student_id')->constrained('students', 'id', 'student_merges_kept_student_fk')->restrictOnDelete();
                $table->char('absorbed_student_ulid', 26);
                $table->string('absorbed_pseudonym_code', 16);
                $table->foreignId('merged_by')->nullable()->constrained('users', 'id', 'student_merges_merged_by_fk')->restrictOnDelete();
                $table->timestamp('merged_at');
                // Só tabela → ids movidos / removidos. Nunca texto, nunca nomes.
                $table->json('manifest');
                // Os valores de identidade que a unificação descartou, cifrados.
                $table->text('discarded_identity')->nullable();
                $table->timestamps();

                $table->unique('absorbed_student_ulid', 'student_merges_absorbed_ulid_unique');
                $table->index(['organization_id', 'kept_student_id'], 'student_merges_org_kept_idx');
            });
        }

        if (! Schema::hasTable('student_distinctions')) {
            Schema::create('student_distinctions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('organization_id')->constrained('organizations', 'id', 'student_distinctions_organization_fk')->restrictOnDelete();
                $table->foreignId('student_low_id')->constrained('students', 'id', 'student_distinctions_low_fk')->restrictOnDelete();
                $table->foreignId('student_high_id')->constrained('students', 'id', 'student_distinctions_high_fk')->restrictOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'student_distinctions_created_by_fk')->restrictOnDelete();
                $table->timestamps();

                $table->unique(['student_low_id', 'student_high_id'], 'student_distinctions_pair_unique');
                $table->index('organization_id', 'student_distinctions_organization_idx');
            });
        }
    }

    /** Com unificações gravadas a reversão RECUSA-SE: são a única cópia do que se absorveu. */
    public function down(): void
    {
        if (Schema::hasTable('student_merges') && DB::table('student_merges')->exists()) {
            throw new RuntimeException('Há unificações de alunos gravadas: a migration não é reversível com dados. O rollback é só de código.');
        }

        Schema::dropIfExists('student_distinctions');
        Schema::dropIfExists('student_merges');
    }
};
