<?php

namespace App\Actions\DataExports;

use App\Models\CollaborationRecipientType;
use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestEvent;
use App\Models\User;

/**
 * Schema v42 (E14) — os pedidos de colaboração EXTERNOS que o exportador preparou (só existem
 * numa conta pessoal): tudo o que lá está foi escrito por ele — o destinatário de fora, a
 * finalidade, as observações, as estratégias já tentadas, o prazo, o estado e os eventos com as
 * notas. Os pedidos INTERNOS de uma instituição não viajam: têm outras partes (quem recebeu, quem
 * respondeu) e as suas notas, que não são do exportador; são estado da organização.
 *
 * O contexto viaja pelo ulid: `accompaniment_ulid` (na coleção `accompaniments` do mesmo
 * ficheiro; o aluno resolve-se por ele) ou `class_ulid` + `student_ulid` (nas coleções `classes`
 * e `students`). A medida e o elemento de avaliação de onde o pedido partiu não viajam (v44:
 * os eventos podem ser `due_changed`). A v46 (E14-3, E14-5) acrescenta o momento (`moment_on`,
 * `moment_starts_at`, `moment_ends_at`), a data da concretização (`completed_on`) e eventos
 * `moment_changed`; a sessão de apoio referida na conclusão não viaja. Nunca `id`, `organization_id`,
 * `student_id` nem ids de utilizadores; o autor viaja como o email do exportador.
 */
class CollaborationRequestBackupRows
{
    /**
     * @return list<array<string, mixed>>
     */
    public function for(User $user): array
    {
        $requests = CollaborationRequest::query()
            ->where('requester_id', $user->getKey())
            ->where('recipient_type', CollaborationRecipientType::External->value)
            ->with([
                'student:id,ulid',
                'contextClass:id,ulid',
                'contextAccompaniment:id,ulid,user_id',
                'events' => fn ($query) => $query->orderBy('occurred_at')->orderBy('id'),
            ])
            ->orderBy('id')
            ->get();

        return array_values($requests
            // Um acompanhamento de contexto que não é do exportador nunca está no ficheiro.
            ->filter(fn (CollaborationRequest $request): bool => $request->context_accompaniment_id === null
                || ($request->contextAccompaniment !== null && (int) $request->contextAccompaniment->user_id === (int) $user->getKey()))
            ->map(fn (CollaborationRequest $request): array => [
                'ulid' => $request->ulid,
                'author_email' => $user->email,
                'accompaniment_ulid' => $request->contextAccompaniment?->ulid,
                'class_ulid' => $request->contextClass?->ulid,
                'student_ulid' => $request->student->ulid,
                'kind' => $request->kind->value,
                // v54 (0.303.0): a especificação de «Outros»; nula nos restantes tipos.
                'kind_other' => $request->kind_other,
                'external_recipient' => $request->external_recipient,
                'purpose' => $request->purpose,
                'observations' => $request->observations,
                'strategies_tried' => $request->strategies_tried,
                'due_on' => $request->due_on?->toDateString(),
                'moment_on' => $request->moment_on?->toDateString(),
                'moment_starts_at' => $request->moment()['starts_at'] ?? null,
                'moment_ends_at' => $request->moment()['ends_at'] ?? null,
                'completed_on' => $request->completed_on?->toDateString(),
                'status' => $request->status->value,
                'status_changed_at' => $request->status_changed_at?->toIso8601String(),
                'created_at' => $request->created_at->toIso8601String(),
                'events' => $request->events->map(fn (CollaborationRequestEvent $event): array => [
                    'type' => $event->type->value,
                    'from_status' => $event->from_status?->value,
                    'to_status' => $event->to_status?->value,
                    'note' => $event->note,
                    'occurred_at' => $event->occurred_at->toIso8601String(),
                ])->values()->all(),
            ])
            ->all());
    }
}
