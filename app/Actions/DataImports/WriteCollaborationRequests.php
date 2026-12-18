<?php

namespace App\Actions\DataImports;

use App\Actions\DataImports\Concerns\ResolvesWrittenReferences;
use App\Models\Accompaniment;
use App\Models\CollaborationRecipientType;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestEvent;
use App\Models\Enrollment;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Escreve os `collaboration_requests` que o plano classificou como `new` (schema v42), DEPOIS
 * dos acompanhamentos, das turmas e dos alunos. Só numa organização pessoal (o plano já o
 * garantiu) e sempre em nome da conta que confirma: o pedido externo e todos os seus eventos
 * são dela.
 *
 * NENHUMA REFERÊNCIA PARTIDA: o contexto resolve-se pelos mapas que este restauro construiu (o
 * acompanhamento escrito ou encontrado, ou a turma e o aluno), e o aluno de uma turma tem de
 * lá estar inscrito. Uma linha que não se resolve não se escreve. Os eventos ganham ulids novos
 * (não são referidos por nada); o pedido mantém o seu, salvo se existir noutra organização.
 */
class WriteCollaborationRequests
{
    use ResolvesWrittenReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rows  the plan rows
     * @param  array<int, array<string, mixed>>  $canonical  the snapshot's requests
     * @param  array<string, int>  $accompanimentsByUlid  the accompaniments this restore wrote or found, by the file's ulid
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $studentsByUlid
     */
    public function write(array $rows, array $canonical, array $accompanimentsByUlid, array $classesByUlid, array $studentsByUlid, Organization $organization, User $actor): int
    {
        $details = collect($canonical)->keyBy('ulid');
        $created = 0;

        foreach ($rows as $row) {
            if ($row['classification'] !== 'new') {
                continue;
            }

            $detail = $details->get($row['ulid']);

            if ($detail === null) {
                continue;
            }

            $context = $this->context($detail, $accompanimentsByUlid, $classesByUlid, $studentsByUlid, $actor);

            if ($context === null) {
                continue;
            }

            [$studentId, $classId, $accompanimentId] = $context;

            $request = new CollaborationRequest;
            $request->forceFill([
                'ulid' => $this->writableUlid($row),
                'organization_id' => $organization->getKey(),
                'student_id' => $studentId,
                'requester_id' => $actor->getKey(),
                'context_class_id' => $classId,
                'context_accompaniment_id' => $accompanimentId,
                'kind' => $detail['kind'],
                'kind_other' => $detail['kind_other'] ?? null,
                'recipient_type' => CollaborationRecipientType::External,
                'external_recipient' => $detail['external_recipient'],
                'purpose' => $detail['purpose'],
                'observations' => $detail['observations'],
                'strategies_tried' => $detail['strategies_tried'],
                'due_on' => $detail['due_on'],
                'moment_on' => $detail['moment_on'] ?? null,
                'moment_starts_at' => $detail['moment_starts_at'] ?? null,
                'moment_ends_at' => $detail['moment_ends_at'] ?? null,
                'completed_on' => $detail['completed_on'] ?? null,
                'status' => $detail['status'],
                'status_changed_at' => $detail['status_changed_at'] !== null ? Carbon::parse($detail['status_changed_at']) : now(),
            ]);

            if ($detail['created_at'] !== null) {
                $request->created_at = Carbon::parse($detail['created_at']);
            }

            $request->save();

            foreach ($detail['events'] as $event) {
                (new CollaborationRequestEvent)->forceFill([
                    'organization_id' => $organization->getKey(),
                    'collaboration_request_id' => $request->getKey(),
                    'type' => $event['type'],
                    'from_status' => $event['from_status'],
                    'to_status' => $event['to_status'],
                    'actor_id' => $actor->getKey(),
                    'note' => $event['note'],
                    'occurred_at' => Carbon::parse($event['occurred_at']),
                ])->save();
            }

            $created++;
        }

        return $created;
    }

    /**
     * @param  array<string, mixed>  $detail
     * @param  array<string, int>  $accompanimentsByUlid
     * @param  array<string, int>  $classesByUlid
     * @param  array<string, int>  $studentsByUlid
     * @return array{0: int, 1: int|null, 2: int|null}|null
     */
    private function context(array $detail, array $accompanimentsByUlid, array $classesByUlid, array $studentsByUlid, User $actor): ?array
    {
        if ($detail['accompaniment_ulid'] !== null) {
            $anchorId = $accompanimentsByUlid[(string) $detail['accompaniment_ulid']]
                ?? Accompaniment::query()->where('ulid', $detail['accompaniment_ulid'])->where('user_id', $actor->getKey())->value('id');
            $anchor = $anchorId === null ? null : Accompaniment::query()->whereKey((int) $anchorId)->first();

            return $anchor === null || (int) $anchor->user_id !== (int) $actor->getKey()
                ? null
                : [(int) $anchor->student_id, null, (int) $anchor->getKey()];
        }

        $classId = $this->resolveId($detail['class_ulid'], $classesByUlid);
        $studentId = $this->resolveId($detail['student_ulid'], $studentsByUlid);

        if ($classId === null || $studentId === null) {
            return null;
        }

        $enrolled = Enrollment::query()->where('class_id', $classId)->where('student_id', $studentId)->exists();

        return $enrolled ? [$studentId, $classId, null] : null;
    }
}
