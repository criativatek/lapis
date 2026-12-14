<?php

namespace App\Support\Students;

use App\Models\Student;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * O PONTO ÚNICO onde um ulid de aluno se resolve para o aluno que HOJE existe.
 *
 * Um registo absorvido por MergeStudents já não existe, mas o seu ulid continua a aparecer em
 * cópias de segurança antigas e em ligações antigas: aqui encontra o aluno que ficou, em vez de
 * se recriar o registo que se uniu. Quem restaura (BuildImportPlan, BuildAccompanimentsPlan,
 * BuildPedagogicalProfilesPlan, BuildStudentNotebookEntriesPlan, SupportStudentResolver,
 * WriteAccompaniments) pergunta SEMPRE aqui — não consulta `students` nem `student_merges` por si.
 *
 * Só olha para a organização indicada: um ulid absorvido noutra organização não resolve nada.
 */
final class AbsorbedStudents
{
    private function __construct() {}

    /**
     * O id do aluno que tem (ou absorveu) cada ulid, na organização.
     *
     * @param  iterable<mixed>  $ulids
     * @return Collection<string, int> ulid pedido → id do aluno
     */
    public static function idsByUlid(int $organizationId, iterable $ulids): Collection
    {
        $wanted = collect($ulids)->filter(fn (mixed $ulid): bool => is_string($ulid) && $ulid !== '')->unique()->values();

        if ($wanted->isEmpty()) {
            return collect();
        }

        /** @var Collection<string, int> $found */
        $found = Student::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->whereIn('ulid', $wanted)
            ->pluck('id', 'ulid')
            ->map(fn (mixed $id): int => (int) $id);

        $missing = $wanted->reject(fn (string $ulid): bool => $found->has($ulid))->values();

        if ($missing->isEmpty()) {
            return $found;
        }

        foreach (DB::table('student_merges')
            ->where('organization_id', $organizationId)
            ->whereIn('absorbed_student_ulid', $missing)
            ->get(['absorbed_student_ulid', 'kept_student_id']) as $merge) {
            $found->put((string) $merge->absorbed_student_ulid, (int) $merge->kept_student_id);
        }

        return $found;
    }

    public static function idForUlid(int $organizationId, string $ulid): ?int
    {
        return self::idsByUlid($organizationId, [$ulid])->get($ulid);
    }

    /**
     * Os ulids absorvidos de um aluno que ficou (para quem precisa de reconhecer os dois).
     *
     * @return array<int, string>
     */
    public static function absorbedUlidsOf(int $organizationId, int $studentId): array
    {
        return DB::table('student_merges')
            ->where('organization_id', $organizationId)
            ->where('kept_student_id', $studentId)
            ->pluck('absorbed_student_ulid')
            ->map(fn (mixed $ulid): string => (string) $ulid)
            ->values()
            ->all();
    }
}
