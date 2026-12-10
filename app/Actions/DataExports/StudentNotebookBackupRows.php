<?php

namespace App\Actions\DataExports;

use App\Models\Accompaniment;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\StudentNotebookContext;
use App\Models\StudentNotebookEntry;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Schema v41 (docs/domain-model.md §10.22) — os registos da CADERNETA PEDAGÓGICA QUE O
 * EXPORTADOR ESCREVEU, e só esses: nunca os de um colega, partilhados com ele ou não. Só os
 * vivos — um registo eliminado é uma decisão, não um facto a levar —, e só dos alunos que o
 * ficheiro já leva (os das turmas do exportador e os dos seus acompanhamentos).
 *
 * O aluno viaja pelo `student_ulid`; o contexto pelo ulid da turma (uma turma do exportador,
 * que viaja em `classes`) ou do acompanhamento (do exportador, em `accompaniments`); um
 * contexto que o ficheiro não leva sai como `general`. O autor viaja como o email do
 * exportador. Nunca `id`, `organization_id`, `student_id`, `author_id`, `class_id`,
 * `accompaniment_id` nem `lock_version`.
 *
 * O texto é do próprio e viaja em claro no ficheiro, como o resto da exportação pessoal.
 */
class StudentNotebookBackupRows
{
    /**
     * @param  Collection<int, Student>  $students  os alunos das turmas do exportador
     * @param  Collection<int, SchoolClass>  $classes  as turmas do exportador
     * @return list<array<string, mixed>>
     */
    public function for(User $user, Collection $students, Collection $classes): array
    {
        $accompaniments = Accompaniment::query()->where('user_id', $user->getKey())->get(['id', 'ulid', 'student_id']);
        $studentIds = $students->pluck('id')
            ->merge($accompaniments->pluck('student_id'))
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($studentIds === []) {
            return [];
        }

        $classUlids = $classes->pluck('ulid', 'id');
        $accompanimentUlids = $accompaniments->pluck('ulid', 'id');

        $entries = StudentNotebookEntry::query()
            ->where('author_id', $user->getKey())
            ->whereIn('student_id', $studentIds)
            ->with('student:id,ulid')
            ->orderBy('id')
            ->get();

        return array_values($entries->map(function (StudentNotebookEntry $entry) use ($user, $classUlids, $accompanimentUlids): array {
            $classUlid = $entry->context === StudentNotebookContext::SchoolClass ? $classUlids->get((int) $entry->class_id) : null;
            $accompanimentUlid = $entry->context === StudentNotebookContext::Accompaniment ? $accompanimentUlids->get((int) $entry->accompaniment_id) : null;
            $context = match (true) {
                $classUlid !== null => StudentNotebookContext::SchoolClass,
                $accompanimentUlid !== null => StudentNotebookContext::Accompaniment,
                default => StudentNotebookContext::General,
            };

            return [
                'ulid' => $entry->ulid,
                'student_ulid' => $entry->student->ulid,
                'author_email' => $user->email,
                'kind' => $entry->kind->value,
                'body' => $entry->body,
                'occurred_on' => $entry->occurred_on->toDateString(),
                'context' => $context->value,
                'class_ulid' => $classUlid,
                'accompaniment_ulid' => $accompanimentUlid,
                'scope' => $entry->scope->value,
                'created_at' => $entry->created_at?->toIso8601String(),
                'edited_at' => $entry->edited_at?->toIso8601String(),
            ];
        })->all());
    }
}
