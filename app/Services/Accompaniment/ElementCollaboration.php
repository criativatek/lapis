<?php

namespace App\Services\Accompaniment;

use App\Models\CollaborationRequest;
use App\Models\Instrument;
use App\Models\User;
use App\Support\Accompaniment\CollaborationRequestAccess;
use App\Support\Entitlements\Entitlements;

/**
 * A ARTICULAÇÃO DOS PEDIDOS COM A AVALIAÇÃO (E14; docs/domain-model.md §10.23): no aviso de
 * adaptações de um elemento de avaliação, por aluno com adaptações individuais, a ligação
 * «Pedir colaboração» e o estado dos pedidos que QUEM VÊ já fez a partir desse elemento.
 *
 * É UMA SUGESTÃO, NUNCA UMA CONDIÇÃO: a adaptação aplica-se haja ou não pedido, e seja qual
 * for a resposta. Aqui não se cria nada nem se envia nada.
 *
 * O SERVIDOR DECIDE. Sem a capacidade «Colaboração» (`collaboration`; desde a 0.242.0 já não
 * a área «Educação Especial e Inclusão») não se devolve nada, e o aviso fica exatamente como
 * era — nenhuma identificação nova de aluno é servida. A ligação para pedir só existe para
 * quem pode pedir com ESTA turma como contexto (a regra única de
 * CollaborationRequestAccess: leciona-a sem ser observador, turma não arquivada; os alunos
 * que chegam aqui já têm inscrição ativa nela) e pode criar pedidos nesta organização
 * (`mayCreateRequests`). Dos pedidos só se lê
 * o que é de quem vê: a etiqueta do estado, a fase e a ligação — nunca texto livre, nunca os
 * pedidos de outros.
 *
 * Duas consultas, qualquer que seja o tamanho da turma.
 */
final class ElementCollaboration
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly CollaborationRequestAccess $access,
    ) {}

    /**
     * @param  list<array{enrollment_id: int, student_id: int, student_ulid: string}>  $students  as linhas do aviso (alunos com adaptações individuais)
     * @return array<int, array{request_href: string|null, requests: list<array{href: string, status_label: string, phase: string}>}> por id de inscrição; só os alunos com algo a mostrar
     */
    public function forElement(Instrument $instrument, User $user, array $students): array
    {
        if ($students === [] || ! $this->entitlements->canRead('collaboration')) {
            return [];
        }

        $class = $instrument->schoolClass;
        $mayRequest = $this->access->mayCreateRequests() && $this->access->mayRequestInClass($user, $class);

        $own = CollaborationRequest::query()
            ->where('requester_id', $user->getKey())
            ->where('instrument_id', $instrument->getKey())
            ->whereIn('student_id', array_column($students, 'student_id'))
            ->orderBy('id')
            ->get(['id', 'ulid', 'student_id', 'status'])
            ->groupBy('student_id');

        $byEnrollment = [];

        foreach ($students as $student) {
            $requests = $own->get($student['student_id'], collect());
            $hasOpen = $requests->contains(fn (CollaborationRequest $request): bool => ! $request->status->isClosed());

            $entry = [
                // Com um pedido seu ainda aberto, a ligação para pedir dá lugar a «Ver pedido».
                'request_href' => $mayRequest && ! $hasOpen
                    ? route('collaboration.requests.create', ['student' => $student['student_ulid'], 'turma' => $class->ulid, 'elemento' => $instrument->ulid])
                    : null,
                'requests' => array_values($requests->map(fn (CollaborationRequest $request): array => [
                    'href' => route('collaboration.requests.show', $request->ulid),
                    'status_label' => $request->status->label(),
                    'phase' => $request->status->phase(),
                ])->all()),
            ];

            if ($entry['request_href'] !== null || $entry['requests'] !== []) {
                $byEnrollment[$student['enrollment_id']] = $entry;
            }
        }

        return $byEnrollment;
    }
}
