<?php

namespace App\Services\Accompaniment;

use App\Models\CollaborationRequest;
use App\Models\Instrument;
use App\Models\User;
use App\Services\Collaboration\DirectCollaborationOrigins;
use App\Support\Accompaniment\CollaborationRequestAccess;
use App\Support\Entitlements\Entitlements;
use App\Support\SupportSessions\ReservedAreas;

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
 * Os PEDIDOS DIRETOS a colegas noutra conta (0.260.0) ligados a este elemento entram na mesma
 * lista, com o nome do colega (DirectCollaborationOrigins; só com a chave ligada).
 *
 * Duas consultas (três com a chave), qualquer que seja o tamanho da turma.
 */
final class ElementCollaboration
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly CollaborationRequestAccess $access,
        private readonly DirectCollaborationOrigins $direct,
    ) {}

    /**
     * @param  list<array{enrollment_id: int, student_id: int, student_ulid: string}>  $students  as linhas do aviso (alunos com adaptações individuais)
     * @return array<int, array{request_href: string|null, requests: list<array{href: string, status_label: string, phase: string, counterpart?: string}>}> por id de inscrição; só os alunos com algo a mostrar
     */
    public function forElement(Instrument $instrument, User $user, array $students): array
    {
        if ($students === [] || ! $this->entitlements->canRead('collaboration')
            || ! ReservedAreas::canRead(ReservedAreas::COLLABORATION)) {
            // Em acesso técnico, os pedidos de colaboração são reservados: nem estados nem «Pedir colaboração».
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

        // Os pedidos DIRETOS a colegas (0.260.0) que quem vê fez a partir deste elemento — pela
        // ligação local, na organização em uso. Sem a chave, nenhum (e nenhuma consulta).
        $direct = $this->direct->forInstrument($user, $instrument, array_column($students, 'student_id'));

        $byEnrollment = [];

        foreach ($students as $student) {
            $requests = $own->get($student['student_id'], collect());
            $directRows = $direct[$student['student_id']] ?? [];
            $hasOpen = $requests->contains(fn (CollaborationRequest $request): bool => ! $request->status->isClosed())
                || array_filter($directRows, fn (array $row): bool => ! in_array($row['phase'], ['completed', 'closed'], true)) !== [];

            $entry = [
                // Com um pedido seu ainda aberto, a ligação para pedir dá lugar a «Ver pedido».
                'request_href' => $mayRequest && ! $hasOpen
                    ? route('collaboration.requests.create', ['student' => $student['student_ulid'], 'turma' => $class->ulid, 'elemento' => $instrument->ulid])
                    : null,
                'requests' => [
                    ...array_values($requests->map(fn (CollaborationRequest $request): array => [
                        'href' => route('collaboration.requests.show', $request->ulid),
                        'status_label' => $request->status->label(),
                        'phase' => $request->status->phase(),
                    ])->all()),
                    ...array_map(fn (array $row): array => [
                        'href' => $row['href'],
                        'status_label' => $row['status_label'],
                        'phase' => $row['phase'],
                        'counterpart' => $row['counterpart'],
                    ], $directRows),
                ],
            ];

            if ($entry['request_href'] !== null || $entry['requests'] !== []) {
                $byEnrollment[$student['enrollment_id']] = $entry;
            }
        }

        return $byEnrollment;
    }
}
