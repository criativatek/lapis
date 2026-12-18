<?php

namespace App\Actions\DataExports;

use App\Models\DirectCollaborationRequest;
use App\Models\DirectCollaborationRequestEvent;
use App\Models\User;

/**
 * Schema v47 — os PEDIDOS DIRETOS entre contas pessoais em que o exportador é parte
 * (docs/colaboracao-entre-contas-pessoais.md, secção 7): o que ele escreveu e a história dos
 * eventos; o texto escrito pela outra parte viaja enquanto conteúdo que lhe foi dirigido, e
 * cada evento diz se é dele (`by: self`) ou da outra parte (`by: counterpart`).
 *
 * SÓ LEITURA, NUNCA SE RESTAURA: o restauro noutra conta não recria relações nem envelopes (a
 * outra parte não está lá). A coleção fica no ficheiro como registo do exportador.
 *
 * Nunca `id`, nem ids de utilizadores, nem endereços: a outra parte viaja pelo NOME que tinha.
 *
 * Schema v49 (0.260.0) acrescenta o MOMENTO (`moment_on`, `moment_starts_at`, `moment_ends_at`). A
 * LIGAÇÃO LOCAL ao aluno, à medida e ao elemento de avaliação NÃO viaja — como as ligações dos
 * pedidos internos a uma medida ou a um elemento.
 */
class DirectCollaborationBackupRows
{
    /**
     * @return list<array<string, mixed>>
     */
    public function for(User $user): array
    {
        $id = (int) $user->getKey();

        $requests = DirectCollaborationRequest::query()
            ->where(fn ($query) => $query->where('requester_id', $id)->orWhere('recipient_id', $id))
            ->with([
                'requester:id,name', 'recipient:id,name',
                'events' => fn ($query) => $query->orderBy('occurred_at')->orderBy('id'),
            ])
            ->orderBy('id')
            ->get();

        return array_values($requests->map(function (DirectCollaborationRequest $request) use ($id): array {
            $isRequester = (int) $request->requester_id === $id;

            return [
                'ulid' => $request->ulid,
                'role' => $isRequester ? 'requester' : 'recipient',
                'counterpart_name' => $isRequester ? $request->recipient->name : $request->requester->name,
                'kind' => $request->kind->value,
                // v54 (0.303.0): a especificação de «Outros»; nula nos restantes tipos.
                'kind_other' => $request->kind_other,
                'student_label' => $request->student_label,
                'purpose' => $request->purpose,
                'observations' => $request->observations,
                'strategies_tried' => $request->strategies_tried,
                'due_on' => $request->due_on?->toDateString(),
                // v49 (0.260.0): o momento, escrito por quem pede para as duas partes lerem.
                'moment_on' => $request->moment()['on'] ?? null,
                'moment_starts_at' => $request->moment()['starts_at'] ?? null,
                'moment_ends_at' => $request->moment()['ends_at'] ?? null,
                'completed_on' => $request->completed_on?->toDateString(),
                'status' => $request->status->value,
                'status_changed_at' => $request->status_changed_at?->toIso8601String(),
                'created_at' => $request->created_at->toIso8601String(),
                'events' => $request->events->map(fn (DirectCollaborationRequestEvent $event): array => [
                    'type' => $event->type->value,
                    'from_status' => $event->from_status?->value,
                    'to_status' => $event->to_status?->value,
                    'by' => $event->actor_id === null ? null : ((int) $event->actor_id === $id ? 'self' : 'counterpart'),
                    'note' => $event->note,
                    'occurred_at' => $event->occurred_at->toIso8601String(),
                ])->values()->all(),
            ];
        })->all());
    }
}
