<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * HISTÓRICO DA RESPONSABILIDADE POR UMA TURMA (docs/product-direction.md §2.1, ponto 8;
 * docs/domain-model.md §2.2).
 *
 * `class_teachers` diz quem leciona a turma HOJE e é a única fonte de todas as permissões:
 * quando alguém sai ou é removido da organização, a linha é apagada. Esta tabela guarda o que
 * essa linha não guarda — que a pessoa lecionou a turma, com que papel, desde quando e até
 * quando. Uma linha é um período: `ended_at` nulo significa «em vigor», e corresponde sempre a
 * uma linha de `class_teachers`; um período terminado nunca dá acesso a nada.
 *
 * É REGISTO, NÃO REGRA. Nenhuma política lê esta tabela. Quem a escreve é o modelo pivot
 * `ClassTeacher` (um só sítio), com a razão e o autor do ato dados por `ClassTeachingHistory`.
 *
 * SEM NOMES: só identificadores. Sem `organization_id`: a organização resolve-se pela turma,
 * como em `class_teachers`.
 *
 * CHAVES, como em `class_teachers`: a turma é CASCADE (a eliminação definitiva de uma turma
 * leva a arrumação organizativa dela; `SchoolClassHistory` explica o que a impede) e as
 * pessoas são RESTRICT (uma conta com história não se apaga, anonimiza-se — e a linha fica,
 * sem identificar ninguém).
 *
 * PREENCHIMENTO INICIAL: um período em vigor por cada ligação existente, a contar da criação
 * da ligação (ou da turma, se a ligação não tiver data), com a razão `backfilled`. O que
 * aconteceu antes desta migração — quem saiu e de que turmas — não é reconstruído.
 *
 * REVERSÃO: os períodos em vigor reconstroem-se de `class_teachers`; os terminados não. Com
 * períodos terminados gravados, a reversão recusa-se e o rollback é só de código.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('class_teaching_periods')) {
            Schema::create('class_teaching_periods', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('class_id')->constrained('classes')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained()->restrictOnDelete();
                $table->string('role', 16);
                $table->dateTime('started_at');
                $table->dateTime('ended_at')->nullable();
                $table->string('start_reason', 24);
                $table->string('end_reason', 24)->nullable();
                $table->foreignId('started_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->foreignId('ended_by')->nullable()->constrained('users')->restrictOnDelete();
                $table->timestamps();

                $table->index(['class_id', 'ended_at'], 'class_teaching_periods_class_ended_idx');
                $table->index(['user_id', 'class_id'], 'class_teaching_periods_user_class_idx');
            });

            $this->addCheck('class_teaching_periods_role_check', "role IN ('owner','co_teacher','observer')");
            $this->addCheck('class_teaching_periods_start_reason_check', "start_reason IN ('class_created','assigned','restored','role_changed','backfilled','other')");
            $this->addCheck('class_teaching_periods_end_reason_check', "end_reason IS NULL OR end_reason IN ('member_left','member_removed','role_changed','other')");
            // Em vigor = sem fim, sem razão de fim e sem autor do fim; terminado = com fim e com razão.
            $this->addCheck('class_teaching_periods_end_check', '(ended_at IS NULL AND end_reason IS NULL AND ended_by IS NULL) OR (ended_at IS NOT NULL AND end_reason IS NOT NULL)');
            $this->addCheck('class_teaching_periods_interval_check', 'ended_at IS NULL OR ended_at >= started_at');
        }

        $this->backfill();
    }

    public function down(): void
    {
        if (! Schema::hasTable('class_teaching_periods')) {
            return;
        }

        if (DB::table('class_teaching_periods')->whereNotNull('ended_at')->exists()) {
            throw new RuntimeException(
                'Há períodos terminados no histórico da responsabilidade pelas turmas: a migration não é reversível com esses dados. O rollback é só de código.'
            );
        }

        Schema::dropIfExists('class_teaching_periods');
    }

    /**
     * Um período em vigor por cada ligação de `class_teachers` que ainda não o tenha. Pode
     * correr mais do que uma vez: só acrescenta o que falta.
     */
    protected function backfill(): void
    {
        $now = now();

        DB::table('class_teachers')
            ->join('classes', 'classes.id', '=', 'class_teachers.class_id')
            ->whereNotExists(fn ($query) => $query
                ->from('class_teaching_periods')
                ->whereColumn('class_teaching_periods.class_id', 'class_teachers.class_id')
                ->whereColumn('class_teaching_periods.user_id', 'class_teachers.user_id')
                ->whereNull('class_teaching_periods.ended_at'))
            ->orderBy('class_teachers.id')
            ->select([
                'class_teachers.id',
                'class_teachers.class_id',
                'class_teachers.user_id',
                'class_teachers.role',
                'class_teachers.created_at as linked_at',
                'classes.created_at as class_created_at',
            ])
            ->chunkById(500, function ($links) use ($now): void {
                $rows = [];

                foreach ($links as $link) {
                    $rows[] = [
                        'class_id' => $link->class_id,
                        'user_id' => $link->user_id,
                        'role' => $link->role,
                        'started_at' => $link->linked_at ?? $link->class_created_at ?? $now,
                        'ended_at' => null,
                        'start_reason' => 'backfilled',
                        'end_reason' => null,
                        'started_by' => null,
                        'ended_by' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                DB::table('class_teaching_periods')->insert($rows);
            }, 'class_teachers.id', 'id');
    }

    protected function addCheck(string $name, string $expression): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE class_teaching_periods ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }
};
