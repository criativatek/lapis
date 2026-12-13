<?php

namespace App\Services\Calendar;

use App\Models\CollaborationRequest;
use App\Models\User;
use App\Support\Accompaniment\CollaborationRequestAccess;
use App\Support\Entitlements\Entitlements;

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
 * Só com a capacidade `collaboration` (a entrada «Colaboração» do menu).
 */
final class CollaborationCalendarItems
{
    public function __construct(
        private readonly CollaborationRequestAccess $access,
        private readonly Entitlements $entitlements,
    ) {}

    /**
     * @return list<array{ulid: string, date: string, starts_at: string|null, ends_at: string|null, role: 'commitment'|'own', basis: 'moment'|'due', label: string, href: string}>
     */
    public function between(User $user, string $from, string $to): array
    {
        if (! $this->entitlements->canRead('collaboration')) {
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

        usort($items, fn (array $a, array $b): int => [$a['date'], $a['starts_at'] ?? '', $a['label'], $a['ulid']] <=> [$b['date'], $b['starts_at'] ?? '', $b['label'], $b['ulid']]);

        return $items;
    }

    /**
     * @param  'commitment'|'own'  $role
     * @return array{ulid: string, date: string, starts_at: string|null, ends_at: string|null, role: 'commitment'|'own', basis: 'moment'|'due', label: string, href: string}
     */
    private function item(CollaborationRequest $request, string $role): array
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
            'href' => route('collaboration.requests.show', $request->ulid, false),
        ];
    }
}
