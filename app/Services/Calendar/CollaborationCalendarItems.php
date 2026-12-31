<?php

namespace App\Services\Calendar;

use App\Models\CollaborationRequest;
use App\Models\CollaborationRequestStatus;
use App\Models\DirectCollaborationRequest;
use App\Models\User;
use App\Support\Accompaniment\CollaborationRequestAccess;
use App\Support\Collaboration\PersonalCollaboration;
use App\Support\Entitlements\Entitlements;
use App\Support\SupportSessions\ReservedAreas;
use App\Support\Tenancy\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * OS PEDIDOS DE COLABORAÇÃO NO CALENDÁRIO, COMO INFORMAÇÃO DERIVADA (decisão E14-4;
 * docs/domain-model.md §10.9 e §10.23).
 *
 * Lê-se dos pedidos a cada pedido — NUNCA se cria um acontecimento (`calendar_events`), por
 * isso nada fica duplicado nem desatualizado: um pedido que fecha, muda de prazo ou de
 * momento deixa de aparecer (ou muda de dia) no pedido seguinte.
 *
 * Dois tipos de item, só do próprio (CollaborationRequestAccess::datedBetween):
 * - os COMPROMISSOS que assumiu e em que ainda pode agir — «Colaboração: compromisso»;
 * - os PEDIDOS SEUS ainda abertos — «Prazo de pedido» (no dia do prazo) ou «Momento de
 *   pedido» (no dia do momento).
 * O dia é o do momento (E14-3), se existir, e senão o do prazo.
 *
 * O CALENDÁRIO PODE SER PROJETADO OU PARTILHADO: cada item leva só a etiqueta curta, as horas
 * do momento (se houver) e a ligação ao pedido — nunca o nome do aluno, o tipo, a outra parte
 * nem texto livre. Abrir o pedido continua a passar por CollaborationRequestAccess.
 *
 * Os PEDIDOS DIRETOS entre contas pessoais (0.260.0) entram com as mesmas etiquetas, só na conta
 * pessoal e com a chave ligada (directBetween).
 *
 * Só com a capacidade `collaboration` (a entrada «Colaboração» do menu).
 */
final class CollaborationCalendarItems
{
    public function __construct(
        private readonly CollaborationRequestAccess $access,
        private readonly Entitlements $entitlements,
        private readonly PersonalCollaboration $collaboration,
        private readonly CurrentOrganization $currentOrganization,
    ) {}

    /**
     * @return list<array{ulid: string, date: string, starts_at: string|null, ends_at: string|null, role: 'commitment'|'own', basis: 'moment'|'due', label: string, href: string}>
     */
    public function between(User $user, string $from, string $to): array
    {
        // Numa sessão de suporte, os pedidos de colaboração não aparecem no calendário (reservados).
        if (! $this->entitlements->canRead('collaboration') || ! ReservedAreas::canRead(ReservedAreas::COLLABORATION)) {
            return [];
        }

        $dated = $this->access->datedBetween($user, $from, $to);
        $items = [];

        foreach ($dated['commitments'] as $request) {
            $items[] = $this->item($request, 'commitment');
        }

        foreach ($dated['own'] as $request) {
            $items[] = $this->item($request, 'own');
        }

        foreach ($this->directBetween($user, $from, $to) as $request) {
            $items[] = $this->item($request, (int) $request->requester_id === (int) $user->getKey() ? 'own' : 'commitment');
        }

        usort($items, fn (array $a, array $b): int => [$a['date'], $a['starts_at'] ?? '', $a['label'], $a['ulid']] <=> [$b['date'], $b['starts_at'] ?? '', $b['label'], $b['ulid']]);

        return $items;
    }

    /**
     * OS PEDIDOS DIRETOS ENTRE CONTAS PESSOAIS (0.260.0), com as mesmas duas espécies: o
     * compromisso que quem lê assumiu (aceite ou respondido) e os pedidos seus ainda abertos, com a
     * relação em vigor. Só a trabalhar na conta pessoal e com a chave ligada — como a lista
     * «Colaboração», onde os pedidos diretos só aparecem na conta pessoal. Sem a chave, nenhuma
     * consulta.
     *
     * @return Collection<int, DirectCollaborationRequest>
     */
    private function directBetween(User $user, string $from, string $to): Collection
    {
        if (! $this->currentOrganization->isResolved() || ! $this->currentOrganization->get()->isPersonal() || ! $this->collaboration->participates($user)) {
            return new Collection;
        }

        $closed = array_map(
            fn (CollaborationRequestStatus $status): string => $status->value,
            array_values(array_filter(CollaborationRequestStatus::cases(), fn (CollaborationRequestStatus $status): bool => $status->isClosed())),
        );

        return DirectCollaborationRequest::query()
            ->whereHas('relationship', fn (Builder $relationship) => $relationship->whereNull('ended_at'))
            ->where(fn (Builder $either) => $either
                ->where(fn (Builder $commitment) => $commitment
                    ->where('recipient_id', $user->getKey())
                    ->whereIn('status', [CollaborationRequestStatus::Accepted->value, CollaborationRequestStatus::Answered->value]))
                ->orWhere(fn (Builder $own) => $own
                    ->where('requester_id', $user->getKey())
                    ->whereNotIn('status', $closed)))
            ->where(fn (Builder $dated) => $dated
                ->where(fn (Builder $moment) => $moment
                    ->whereNotNull('moment_on')
                    ->whereDate('moment_on', '>=', $from)
                    ->whereDate('moment_on', '<=', $to))
                ->orWhere(fn (Builder $due) => $due
                    ->whereNull('moment_on')
                    ->whereNotNull('due_on')
                    ->whereDate('due_on', '>=', $from)
                    ->whereDate('due_on', '<=', $to)))
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  'commitment'|'own'  $role
     * @return array{ulid: string, date: string, starts_at: string|null, ends_at: string|null, role: 'commitment'|'own', basis: 'moment'|'due', label: string, href: string}
     */
    private function item(CollaborationRequest|DirectCollaborationRequest $request, string $role): array
    {
        $moment = $request->moment();
        $basis = $moment === null ? 'due' : 'moment';

        return [
            'ulid' => $request->ulid,
            'date' => $moment['on'] ?? (string) $request->due_on?->toDateString(),
            'starts_at' => $moment['starts_at'] ?? null,
            'ends_at' => $moment['ends_at'] ?? null,
            'role' => $role,
            'basis' => $basis,
            'label' => (string) match (true) {
                $role === 'commitment' => __('Colaboração: compromisso'),
                $basis === 'moment' => __('Momento de pedido'),
                default => __('Prazo de pedido'),
            },
            'href' => $request instanceof DirectCollaborationRequest
                ? route('personal-collaboration.requests.show', $request->ulid, false)
                : route('collaboration.requests.show', $request->ulid, false),
        ];
    }
}
