<?php

namespace App\Services\Import\Backup;

use App\Models\Accompaniment;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\StudentNotebookEntry;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use App\Support\Students\AbsorbedStudents;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Schema v41 (docs/domain-model.md §10.22) — o plano dos `student_notebook_entries`: os
 * registos da caderneta pedagógica que o exportador escreveu.
 *
 * As mesmas regras do perfil pedagógico: numa INSTITUIÇÃO não se restaura (a caderneta é de
 * quem trabalha hoje com o aluno na organização; um ficheiro pessoal não escreve lá) —
 * `unsupported`, com o motivo; numa organização PESSOAL volta só para a mesma conta. O aluno
 * resolve-se, por esta ordem:
 *   1. um aluno do ficheiro que este restauro escreve ou encontra (`students`);
 *   2. o aluno de um acompanhamento do ficheiro que este restauro escreve ou encontra;
 *   3. um aluno que já existe no destino com esse ulid.
 * Sem nenhum destes, a linha é `invalid`.
 *
 * NUNCA DUPLICA: o mesmo ulid no destino é `existing`. O contexto (turma ou acompanhamento)
 * resolve-se no escritor; um contexto que o destino não tem passa a «geral». As linhas do
 * plano não levam texto: o escritor lê-o do instantâneo canónico pelo ulid.
 */
class BuildStudentNotebookEntriesPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  Collection<string, array<string, mixed>>  $studentsByUlid  as linhas do plano dos alunos do ficheiro
     * @param  array<int, array<string, mixed>>  $canonicalAccompaniments  os acompanhamentos do instantâneo canónico
     * @param  array<int, array<string, mixed>>  $accompanimentRows  as linhas do plano dos acompanhamentos
     * @return array{rows: array{student_notebook_entries: array<int, array<string, mixed>>}}
     */
    public function build(array $rowsIn, Organization $destination, User $actor, Collection $studentsByUlid, array $canonicalAccompaniments, array $accompanimentRows): array
    {
        if ($rowsIn === []) {
            return ['rows' => ['student_notebook_entries' => []]];
        }

        if ($destination->type !== OrganizationType::Personal) {
            return ['rows' => ['student_notebook_entries' => collect($rowsIn)->map(fn (array $row): array => [
                'ulid' => $row['ulid'],
                'classification' => 'unsupported',
                'reason' => $this->t('Numa instituição os registos da caderneta pedagógica não se restauram: são de quem trabalha hoje com o aluno na organização.'),
            ])->values()->all()]];
        }

        $ulids = collect($rowsIn)->pluck('ulid');
        $existingByUlid = StudentNotebookEntry::withTrashed()->where('organization_id', $destination->getKey())->whereIn('ulid', $ulids)->pluck('id', 'ulid');
        $elsewhere = $this->ulidOrganizationsElsewhere(StudentNotebookEntry::class, $ulids, $destination->getKey());
        // Um aluno unido a outro entretanto (MergeStudents) resolve-se para o que ficou.
        $studentIdsByUlid = AbsorbedStudents::idsByUlid((int) $destination->getKey(), collect($rowsIn)->pluck('student_ulid'));

        // O aluno de cada acompanhamento do ficheiro, e o que o plano decidiu dele.
        $accompanimentPlan = collect($accompanimentRows)->keyBy('ulid');
        $existingAccompanimentStudents = Accompaniment::query()
            ->whereIn('id', $accompanimentPlan->whereIn('classification', ['existing', 'conflict'])->pluck('existing_id')->filter()->values())
            ->pluck('student_id', 'id');
        $viaAccompaniment = [];

        foreach ($canonicalAccompaniments as $accompaniment) {
            $studentUlid = $accompaniment['student']['ulid'] ?? null;
            $plan = $accompanimentPlan->get((string) ($accompaniment['ulid'] ?? ''));

            if (! is_string($studentUlid) || $plan === null || isset($viaAccompaniment[$studentUlid])) {
                continue;
            }

            if (in_array($plan['classification'], ['existing', 'conflict'], true) && isset($plan['existing_id'])) {
                $studentId = $existingAccompanimentStudents->get((int) $plan['existing_id']);

                if ($studentId !== null) {
                    $viaAccompaniment[$studentUlid] = ['source' => 'existing', 'student_id' => (int) $studentId];
                }
            } elseif ($plan['classification'] === 'new') {
                $known = $plan['existing_student_id'] ?? null;
                $viaAccompaniment[$studentUlid] = $known !== null
                    ? ['source' => 'existing', 'student_id' => (int) $known]
                    : ['source' => 'accompaniment', 'accompaniment_ulid' => (string) $plan['ulid']];
            }
        }

        // O mesmo registo restaurado antes com um ulid novo (o ulid do ficheiro era de outra
        // organização): reconhece-se pelo aluno, data, tipo, texto e instante de criação.
        $knownStudentIds = collect($studentsByUlid->where('classification', 'existing')->pluck('existing_id'))
            ->merge(collect($viaAccompaniment)->where('source', 'existing')->pluck('student_id'))
            ->merge($studentIdsByUlid->values())
            ->map(fn ($id): int => (int) $id)
            ->filter()
            ->unique()
            ->values()
            ->all();
        $clones = $this->cloneIndex($knownStudentIds, $actor);

        $rows = collect($rowsIn)->map(function (array $row) use ($actor, $existingByUlid, $elsewhere, $studentsByUlid, $studentIdsByUlid, $viaAccompaniment, $clones): array {
            $ulid = $row['ulid'];

            // 1. O autor primeiro — antes de qualquer coisa do destino.
            if ($this->resolveAuthor($row['author_email'] ?? null, $actor) === null) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Este registo da caderneta pedagógica foi escrito por outra conta e não é restaurado.')];
            }

            // 2. O mesmo ulid já nesta organização (também eliminado): fica o que lá está.
            if ($existingByUlid->has($ulid)) {
                return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $existingByUlid->get($ulid)];
            }

            // 3. O aluno.
            $studentUlid = (string) $row['student_ulid'];
            $file = $studentsByUlid->get($studentUlid);
            $student = match (true) {
                $file !== null && $file['classification'] === 'new' => ['source' => 'file'],
                $file !== null && $file['classification'] === 'existing' => ['source' => 'existing', 'student_id' => (int) ($file['existing_id'] ?? 0)],
                isset($viaAccompaniment[$studentUlid]) => $viaAccompaniment[$studentUlid],
                $studentIdsByUlid->has($studentUlid) => ['source' => 'existing', 'student_id' => (int) $studentIdsByUlid->get($studentUlid)],
                default => null,
            };

            if ($student === null || ($student['source'] === 'existing' && (int) $student['student_id'] === 0)) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('O aluno deste registo da caderneta pedagógica não pôde ser restaurado: o registo também não.')];
            }

            // 4. O mesmo registo, restaurado antes com outro ulid: fica o que lá está.
            if ($student['source'] === 'existing') {
                $clone = $clones->get($this->cloneKey((int) $student['student_id'], (string) $row['occurred_on'], (string) $row['kind'], (string) $row['body'], $row['created_at'] ?? null));

                if ($clone !== null) {
                    return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => (int) $clone];
                }
            }

            return [
                'ulid' => $ulid,
                'classification' => 'new',
                'reason' => null,
                'preserve_ulid' => ! $elsewhere->has($ulid),
                'student_source' => $student['source'],
                'student_ulid' => $studentUlid,
                'existing_student_id' => $student['student_id'] ?? null,
                'accompaniment_ulid' => $student['accompaniment_ulid'] ?? null,
            ];
        })->values()->all();

        return ['rows' => ['student_notebook_entries' => $rows]];
    }

    /**
     * Os registos da conta que restaura, nestes alunos do destino (eliminados incluídos), pela
     * chave natural. O texto é cifrado: compara-se em PHP, nunca numa consulta.
     *
     * @param  array<int, int>  $studentIds
     * @return Collection<string, int>
     */
    private function cloneIndex(array $studentIds, User $actor): Collection
    {
        if ($studentIds === []) {
            return collect();
        }

        return StudentNotebookEntry::withTrashed()
            ->where('author_id', $actor->getKey())
            ->whereIn('student_id', $studentIds)
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (StudentNotebookEntry $entry): array => [
                $this->cloneKey((int) $entry->student_id, $entry->occurred_on->toDateString(), $entry->kind->value, $entry->body, $entry->created_at?->toIso8601String()) => (int) $entry->getKey(),
            ]);
    }

    private function cloneKey(int $studentId, string $occurredOn, string $kind, string $body, mixed $createdAt): string
    {
        $second = is_string($createdAt) && $createdAt !== ''
            ? Carbon::parse($createdAt)->setTimezone((string) config('app.timezone'))->format('Y-m-d H:i:s')
            : '';

        return $studentId.'|'.substr($occurredOn, 0, 10).'|'.$kind.'|'.hash('sha256', trim($body)).'|'.$second;
    }
}
