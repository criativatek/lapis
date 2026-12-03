<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * «Lembretes pessoais das aulas» (issue #76): um lembrete POR PROFESSOR e POR
 * AULA, privado do seu titular.
 *
 * `lesson_summaries.private_notes` era uma coluna partilhada — uma por aula,
 * sem titular —, e qualquer professor da turma a recebia e podia substituí-la.
 * Passa a viver aqui, com o titular na linha.
 *
 * `user_id` NULL quer dizer «lembrete legado sem titular determinável»: o texto
 * é preservado (nunca se perde), mas nunca é servido a ninguém. Só a migração
 * dos dados antigos o produz. Um lembrete COM titular é texto pessoal dele:
 * `user_id` é `cascadeOnDelete`, e o encerramento da conta apaga-o
 * (AnonymiseClosedAccount) — nunca fica sem titular por a conta ter saído.
 *
 * A COLUNA `lesson_summaries.private_notes` FICA nesta versão, vazia e
 * obsoleta, para que um rollback só de código não rebente; nenhum código novo a
 * lê nem escreve, e sai numa versão posterior.
 *
 * MIGRAÇÃO DOS DADOS: o titular de um lembrete antigo é o ÚNICO professor
 * `owner` da turma da aula; com zero ou mais de um `owner` não há titular
 * determinável e o lembrete fica sem titular. Feita com o query builder (sem
 * modelos nem âmbito de organização) e sem tocar em `updated_at` do sumário
 * nem em `lessons.summary_version`.
 */
return new class extends Migration
{
    private const CHUNK = 200;

    public function up(): void
    {
        if (! Schema::hasTable('lesson_reminders')) {
            Schema::create('lesson_reminders', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('organization_id')->constrained()->restrictOnDelete();
                $table->foreignId('lesson_id')->constrained()->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->cascadeOnDelete();
                $table->text('body');
                $table->timestamps();

                $table->unique(['lesson_id', 'user_id']);
                $table->index(['organization_id', 'lesson_id'], 'lesson_reminders_org_lesson_idx');
            });
        }

        DB::table('lesson_summaries')
            ->whereNotNull('private_notes')
            ->chunkById(self::CHUNK, function ($summaries): void {
                foreach ($summaries as $summary) {
                    $this->moveToReminder($summary);
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasTable('lesson_reminders')) {
            $lessonIds = DB::table('lesson_reminders')->distinct()->pluck('lesson_id');

            foreach ($lessonIds->chunk(self::CHUNK) as $chunk) {
                foreach ($chunk as $lessonId) {
                    $this->restoreIntoSummary((int) $lessonId);
                }
            }
        }

        Schema::dropIfExists('lesson_reminders');
    }

    private function moveToReminder(object $row): void
    {
        /** @var array{id: int, organization_id: int, lesson_id: int, private_notes: string|null, created_at: string|null, updated_at: string|null} $summary */
        $summary = (array) $row;
        $lessonId = (int) $summary['lesson_id'];

        if (trim((string) $summary['private_notes']) !== '') {
            $classId = DB::table('lessons')->where('id', $lessonId)->value('class_id');
            $owners = $classId === null
                ? collect()
                : DB::table('class_teachers')->where('class_id', $classId)->where('role', 'owner')->pluck('user_id');
            $holder = $owners->count() === 1 ? (int) $owners->first() : null;

            $existing = DB::table('lesson_reminders')
                ->where('lesson_id', $lessonId)
                ->when($holder === null, fn ($query) => $query->whereNull('user_id'), fn ($query) => $query->where('user_id', $holder))
                ->first(['id', 'body']);

            if ($existing === null) {
                DB::table('lesson_reminders')->insert([
                    'ulid' => (string) Str::ulid(),
                    'organization_id' => $summary['organization_id'],
                    'lesson_id' => $lessonId,
                    'user_id' => $holder,
                    'body' => $summary['private_notes'],
                    'created_at' => $summary['created_at'],
                    'updated_at' => $summary['updated_at'],
                ]);
            } else {
                // Nunca perder texto nem violar o unique: junta.
                DB::table('lesson_reminders')->where('id', (int) ((array) $existing)['id'])->update([
                    'body' => ((array) $existing)['body']."\n\n".$summary['private_notes'],
                ]);
            }
        }

        DB::table('lesson_summaries')->where('id', $summary['id'])->update(['private_notes' => null]);
    }

    private function restoreIntoSummary(int $lessonId): void
    {
        $reminders = DB::table('lesson_reminders')
            ->where('lesson_id', $lessonId)
            // Os titulares primeiro (por id), os sem titular no fim.
            ->orderByRaw('user_id IS NULL')
            ->orderBy('user_id')
            ->orderBy('id')
            ->get();

        if ($reminders->isEmpty()) {
            return;
        }

        $text = $reminders->pluck('body')->implode("\n\n");
        $found = DB::table('lesson_summaries')->where('lesson_id', $lessonId)->first(['id', 'private_notes']);
        $summary = $found === null ? null : (array) $found;

        if ($summary === null) {
            $now = now();

            DB::table('lesson_summaries')->insert([
                'ulid' => (string) Str::ulid(),
                'organization_id' => DB::table('lesson_reminders')->where('lesson_id', $lessonId)->value('organization_id'),
                'lesson_id' => $lessonId,
                'content' => '',
                'private_notes' => $text,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return;
        }

        DB::table('lesson_summaries')->where('id', $summary['id'])->update([
            'private_notes' => $summary['private_notes'] === null || trim((string) $summary['private_notes']) === ''
                ? $text
                : $summary['private_notes']."\n\n".$text,
        ]);
    }
};
