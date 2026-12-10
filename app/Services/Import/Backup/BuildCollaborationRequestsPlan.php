<?php

namespace App\Services\Import\Backup;

use App\Models\Accompaniment;
use App\Models\CollaborationRequest;
use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\User;
use App\Services\Import\Backup\Concerns\ResolvesBackupReferences;
use Illuminate\Support\Collection;

/**
 * Schema v42 (E14) — o plano dos `collaboration_requests`: os pedidos EXTERNOS que o
 * exportador preparou na sua conta pessoal.
 *
 * As mesmas regras dos outros dados do acompanhamento: numa INSTITUIÇÃO não se restauram
 * (`unsupported`, com o motivo); numa organização PESSOAL voltam só para a mesma conta. O
 * contexto tem de chegar ao destino — o acompanhamento que este restauro escreve ou encontra,
 * ou a turma e o aluno do ficheiro (novos ou já existentes) —, senão a linha é `invalid` e
 * nada se escreve com uma referência partida. NUNCA DUPLICA: o mesmo ulid já na conta é
 * `existing`, e o mesmo pedido sob outro ulid (restaurar duas vezes um ficheiro cujos ulids
 * tiveram de ser remapeados) reconhece-se pela chave natural — tipo, momento de criação e
 * finalidade —; um ulid que existe noutra organização restaura-se com um ulid novo.
 */
class BuildCollaborationRequestsPlan
{
    use ResolvesBackupReferences;

    /**
     * @param  array<int, array<string, mixed>>  $rowsIn
     * @param  array<int, array<string, mixed>>  $accompanimentRows  as linhas do plano dos acompanhamentos
     * @param  Collection<string, array<string, mixed>>  $classesByUlid  as linhas do plano das turmas
     * @param  Collection<string, array<string, mixed>>  $studentsByUlid  as linhas do plano dos alunos
     * @return array{rows: array{collaboration_requests: array<int, array<string, mixed>>}}
     */
    public function build(array $rowsIn, Organization $destination, User $actor, array $accompanimentRows, Collection $classesByUlid, Collection $studentsByUlid): array
    {
        if ($rowsIn === []) {
            return ['rows' => ['collaboration_requests' => []]];
        }

        if ($destination->type !== OrganizationType::Personal) {
            return ['rows' => ['collaboration_requests' => collect($rowsIn)->map(fn (array $row): array => [
                'ulid' => $row['ulid'],
                'classification' => 'unsupported',
                'reason' => $this->t('Numa instituição os pedidos preparados numa conta pessoal não se restauram: eram do seu contexto pessoal.'),
            ])->values()->all()]];
        }

        $ulids = collect($rowsIn)->pluck('ulid');
        $existingByUlid = CollaborationRequest::query()->where('organization_id', $destination->getKey())->whereIn('ulid', $ulids)->get(['id', 'ulid', 'requester_id'])->keyBy('ulid');
        $elsewhere = $this->ulidOrganizationsElsewhere(CollaborationRequest::class, $ulids, $destination->getKey());
        $accompanimentPlan = collect($accompanimentRows)->keyBy('ulid');
        $ownAccompaniments = Accompaniment::query()
            ->where('organization_id', $destination->getKey())
            ->where('user_id', $actor->getKey())
            ->whereIn('ulid', collect($rowsIn)->pluck('accompaniment_ulid')->filter())
            ->pluck('id', 'ulid');
        // A chave natural dos pedidos da própria conta (os textos decifram-se em memória).
        $existingByNaturalKey = CollaborationRequest::query()
            ->where('organization_id', $destination->getKey())
            ->where('requester_id', $actor->getKey())
            ->get()
            ->mapWithKeys(fn (CollaborationRequest $request): array => [
                $this->naturalKey($request->kind->value, $request->created_at->toIso8601String(), (string) $request->purpose) => (int) $request->getKey(),
            ]);

        $rows = collect($rowsIn)->map(function (array $row) use ($actor, $existingByUlid, $elsewhere, $accompanimentPlan, $ownAccompaniments, $classesByUlid, $studentsByUlid, $existingByNaturalKey): array {
            $ulid = $row['ulid'];

            if ($this->resolveAuthor($row['author_email'] ?? null, $actor) === null) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Este pedido foi preparado por outra conta e não é restaurado: cada profissional tem os seus.')];
            }

            $existing = $existingByUlid->get($ulid);

            if ($existing !== null) {
                return (int) $existing->requester_id === (int) $actor->getKey()
                    ? ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => $existing->getKey()]
                    : ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('Este pedido não pode ser restaurado nesta conta.')];
            }

            $match = is_string($row['created_at'] ?? null)
                ? $existingByNaturalKey->get($this->naturalKey((string) $row['kind'], (string) $row['created_at'], (string) $row['purpose']))
                : null;

            if ($match !== null) {
                return ['ulid' => $ulid, 'classification' => 'existing', 'reason' => null, 'existing_id' => $match];
            }

            $ready = fn (?array $plan): bool => $plan !== null && in_array($plan['classification'], ['new', 'existing'], true);

            if ($row['accompaniment_ulid'] !== null) {
                $anchorReady = $ready($accompanimentPlan->get($row['accompaniment_ulid'])) || $ownAccompaniments->has($row['accompaniment_ulid']);

                if (! $anchorReady) {
                    return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('O acompanhamento deste pedido não pôde ser restaurado: o pedido também não.')];
                }
            } elseif (! $ready($classesByUlid->get((string) $row['class_ulid'])) || ! $ready($studentsByUlid->get((string) $row['student_ulid']))) {
                return ['ulid' => $ulid, 'classification' => 'invalid', 'reason' => $this->t('A turma ou o aluno deste pedido não puderam ser restaurados: o pedido também não.')];
            }

            return [
                'ulid' => $ulid,
                'classification' => 'new',
                'reason' => null,
                'preserve_ulid' => ! $elsewhere->has($ulid),
                'accompaniment_ulid' => $row['accompaniment_ulid'],
                'class_ulid' => $row['class_ulid'],
                'student_ulid' => $row['student_ulid'],
            ];
        })->values()->all();

        return ['rows' => ['collaboration_requests' => $rows]];
    }

    private function naturalKey(string $kind, string $createdAt, string $purpose): string
    {
        $moment = strtotime($createdAt);

        return $kind.'|'.($moment === false ? $createdAt : gmdate('Y-m-d H:i:s', $moment)).'|'.hash('sha256', trim($purpose));
    }
}
