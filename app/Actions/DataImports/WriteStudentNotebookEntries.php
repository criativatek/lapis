<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\Accompaniment;
use App\Models\StudentNotebookContext;
use App\Models\StudentNotebookEntry;
use App\Models\StudentNotebookEntryKind;
use App\Models\StudentNotebookScope;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Escreve os `student_notebook_entries` que o plano classificou como `new` (schema v41), DEPOIS
 * dos alunos, das turmas e dos acompanhamentos. Só numa organização pessoal (o plano já o
 * garantiu) e sempre em nome da conta que confirma: é ela a autora dos registos restaurados.
 *
 * O CONTEXTO volta como estava quando a turma (das que este restauro escreveu ou encontrou) ou
 * o acompanhamento (do próprio, deste aluno) existem no destino; senão o registo fica «geral» —
 * o texto não se perde por causa do contexto. `lock_version` recomeça em 0; `deleted_at` fica
 * vazio. Nunca duplica: um ulid que entretanto exista fica por escrever.
 */
class WriteStudentNotebookEntries
{
    use ResolvesWrittenReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rows  the plan rows
     * @param  array<int, array<string, mixed>>  $canonical  the snapshot's entries
     * @param  array<string, int>  $studentsByUlid  the file's students this restore wrote or found, by the file's ulid
     * @param  array<string, int>  $classesByUlid  the classes this restore wrote or found, by the file's ulid
     * @param  array<string, int>  $accompanimentsByUlid  the accompaniments this restore wrote or found, by the file's ulid
     */
    public function write(array $rows, array $canonical, array $studentsByUlid, array $classesByUlid, array $accompanimentsByUlid, User $actor): int
    {
        $details = collect($canonical)->keyBy('ulid');
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $detail = $details->get($row['ulid']);
            $studentId = $detail === null ? null : $this->studentId($row, $studentsByUlid, $accompanimentsByUlid, $actor);

            if ($detail === null || $studentId === null) {
                continue;
            }

            $ulid = $this->writableUlid($row);

            if ($ulid !== null && StudentNotebookEntry::withTrashed()->where('ulid', $ulid)->exists()) {
                continue;
            }

            $classId = ($detail['context'] ?? null) === StudentNotebookContext::SchoolClass->value
                ? $this->resolveId($detail['class_ulid'] ?? null, $classesByUlid)
                : null;
            $accompanimentId = ($detail['context'] ?? null) === StudentNotebookContext::Accompaniment->value
                ? $this->ownAccompaniment($detail['accompaniment_ulid'] ?? null, $accompanimentsByUlid, $actor, $studentId)
                : null;
            $context = match (true) {
                $classId !== null => StudentNotebookContext::SchoolClass,
                $accompanimentId !== null => StudentNotebookContext::Accompaniment,
                default => StudentNotebookContext::General,
            };

            $createdAt = $this->instant($detail['created_at'] ?? null) ?? Carbon::now();

            $entry = new StudentNotebookEntry;
            $entry->forceFill([
                'ulid' => $ulid,
                'student_id' => $studentId,
                'author_id' => $actor->getKey(),
                'kind' => StudentNotebookEntryKind::from((string) $detail['kind']),
                'body' => (string) $detail['body'],
                'occurred_on' => (string) $detail['occurred_on'],
                'context' => $context,
                'class_id' => $classId,
                'accompaniment_id' => $accompanimentId,
                'scope' => StudentNotebookScope::from((string) $detail['scope']),
                'lock_version' => 0,
                'edited_at' => $this->instant($detail['edited_at'] ?? null),
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ])->save();

            $created++;
        }

        return $created;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $studentsByUlid
     * @param  array<string, int>  $accompanimentsByUlid
     */
    private function studentId(array $row, array $studentsByUlid, array $accompanimentsByUlid, User $actor): ?int
    {
        return match ($row['student_source'] ?? null) {
            'file' => $studentsByUlid[(string) $row['student_ulid']] ?? null,
            'existing' => isset($row['existing_student_id']) ? (int) $row['existing_student_id'] : null,
            'accompaniment' => $this->viaAccompaniment((string) $row['accompaniment_ulid'], $accompanimentsByUlid, $actor),
            default => null,
        };
    }

    /**
     * @param  array<string, int>  $accompanimentsByUlid
     */
    private function viaAccompaniment(string $ulid, array $accompanimentsByUlid, User $actor): ?int
    {
        $id = $accompanimentsByUlid[$ulid] ?? null;

        if ($id === null) {
            return null;
        }

        $studentId = Accompaniment::query()->whereKey($id)->where('user_id', $actor->getKey())->value('student_id');

        return $studentId === null ? null : (int) $studentId;
    }

    /**
     * O acompanhamento do contexto, só se for da conta que restaura e deste aluno.
     *
     * @param  array<string, int>  $accompanimentsByUlid
     */
    private function ownAccompaniment(?string $ulid, array $accompanimentsByUlid, User $actor, int $studentId): ?int
    {
        $id = $this->resolveId($ulid, $accompanimentsByUlid);

        if ($id === null) {
            return null;
        }

        return Accompaniment::query()->whereKey($id)->where('user_id', $actor->getKey())->where('student_id', $studentId)->exists() ? $id : null;
    }

    /**
     * No fuso da aplicação: o Eloquent formata a data sem converter o fuso, e um ISO 8601 com
     * outro desvio ficaria uma hora ao lado (a mesma regra de WriteClassNotebookEntries).
     */
    private function instant(mixed $value): ?Carbon
    {
        return is_string($value) && $value !== '' ? Carbon::parse($value)->setTimezone((string) config('app.timezone')) : null;
    }
}
