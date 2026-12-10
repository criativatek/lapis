<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Caderneta pedagógica do aluno (docs/domain-model.md §10.22): anotações rápidas ancoradas no
 * ALUNO — conquistas, dificuldades, estratégias úteis, evolução observada, participação,
 * autonomia, outras observações pedagógicas —, com autor, data, contexto e âmbito de partilha.
 *
 *  - `body` é texto curto CIFRADO em repouso (cast `encrypted`): a coluna é `text`.
 *  - `context` diz onde o autor trabalha com o aluno: `class` (com `class_id`), `accompaniment`
 *    (com `accompaniment_id`, o acompanhamento do autor) ou `general` (sem nenhum dos dois).
 *  - `scope` é a escolha de partilha do autor: `private`, `accompaniment` ou `student_teachers`.
 *  - `lock_version` e `edited_at`: o bloqueio otimista e a marca de edição do conteúdo (a regra
 *    do caderno da turma). `deleted_at`: eliminar é soft delete.
 *
 * ADITIVA: uma tabela nova, nenhuma linha reescrita. Tem chave para `accompaniments` (entra na
 * lista `$later` de AccompanimentMigrationTest). Com registos gravados — também eliminados —
 * a reversão RECUSA-SE: são a única cópia do que se escreveu. O rollback é só de código.
 */
return new class extends Migration
{
    public function up(): void
    {
        $creates = ! Schema::hasTable('student_notebook_entries');

        if ($creates) {
            Schema::create('student_notebook_entries', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                $table->foreignId('student_id')->constrained('students', 'id', 'sne_student_fk')->restrictOnDelete();
                $table->foreignId('author_id')->constrained('users', 'id', 'sne_author_fk')->restrictOnDelete();
                $table->string('kind', 40);
                $table->text('body');
                $table->date('occurred_on');
                $table->string('context', 20)->default('general');
                $table->foreignId('class_id')->nullable()->constrained('classes', 'id', 'sne_class_fk')->restrictOnDelete();
                $table->foreignId('accompaniment_id')->nullable()->constrained('accompaniments', 'id', 'sne_accompaniment_fk')->restrictOnDelete();
                $table->string('scope', 20)->default('private');
                $table->unsignedInteger('lock_version')->default(0);
                $table->timestamp('edited_at')->nullable();
                $table->timestamps();
                $table->softDeletes();

                // A leitura é sempre por aluno, a mais recente primeiro.
                $table->index(['student_id', 'occurred_on'], 'sne_student_occurred_idx');
                // O âmbito por omissão de cada autor (o último que escolheu) e a exportação pessoal.
                $table->index(['organization_id', 'author_id'], 'sne_organization_author_idx');
            });
        }

        // Listas fechadas e coerência do contexto, na base de produção. (O SQLite dos testes não as
        // aplica; o pedido e o restauro validam em qualquer motor.) Só com a tabela acabada de criar.
        if ($creates && in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE student_notebook_entries ADD CONSTRAINT sne_kind_check CHECK (kind IN ('achievement', 'difficulty', 'useful_strategy', 'observed_progress', 'participation', 'autonomy', 'other_observation'))");
            DB::statement("ALTER TABLE student_notebook_entries ADD CONSTRAINT sne_scope_check CHECK (scope IN ('private', 'accompaniment', 'student_teachers'))");
            DB::statement("ALTER TABLE student_notebook_entries ADD CONSTRAINT sne_context_check CHECK ((context = 'general' AND class_id IS NULL AND accompaniment_id IS NULL) OR (context = 'class' AND class_id IS NOT NULL AND accompaniment_id IS NULL) OR (context = 'accompaniment' AND accompaniment_id IS NOT NULL AND class_id IS NULL))");
        }
    }

    /**
     * Com registos gravados (eliminados incluídos) a reversão RECUSA-SE: são a única cópia.
     */
    public function down(): void
    {
        if (Schema::hasTable('student_notebook_entries') && DB::table('student_notebook_entries')->exists()) {
            throw new RuntimeException(
                'Há registos na caderneta pedagógica: a migration não é reversível com dados. O rollback é só de código.'
            );
        }

        Schema::dropIfExists('student_notebook_entries');
    }
};
