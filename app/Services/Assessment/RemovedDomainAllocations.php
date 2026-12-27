<?php

namespace App\Services\Assessment;

use App\Models\Domain;
use App\Models\Instrument;
use App\Models\SchoolClass;

/**
 * A regra, num só sítio, para a edição de um elemento com questões em domínios
 * retirados do perfil (domain-model 9.6): a associação que a questão já tem
 * grava-se como está; nada de novo se associa nem se altera a esses domínios.
 *
 * Lida duas vezes: pelo InstrumentRequest (erro na linha certa) e pelo
 * InstrumentBuilder, já com o elemento bloqueado.
 */
class RemovedDomainAllocations
{
    /**
     * A primeira associação recusada de cada questão submetida.
     *
     * @param  array<array-key, mixed>  $items  as questões como foram submetidas
     * @return list<array{item: int|string, allocation: int|string, message: string}>
     */
    public function violations(Instrument $instrument, ?SchoolClass $class, array $items): array
    {
        $valid = $class?->profileVersion?->domains()->pluck('domain_id')->map(fn ($id): int => (int) $id)->all() ?? [];
        $kept = $this->stored($instrument, $valid);
        $violations = [];

        foreach ($items as $itemIndex => $item) {
            if (! is_array($item) || ! is_array($item['domains'] ?? null)) {
                continue;
            }

            $itemUlid = is_string($item['ulid'] ?? null) ? $item['ulid'] : '';
            $seen = [];

            foreach ($item['domains'] as $allocationIndex => $allocation) {
                if (! is_array($allocation) || ! isset($allocation['domain_id'])) {
                    continue;
                }

                $domainId = (int) $allocation['domain_id'];

                // Domínios repetidos na mesma questão são recusados por quem chama.
                if (isset($seen[$domainId]) || in_array($domainId, $valid, true)) {
                    continue;
                }

                $seen[$domainId] = true;
                $stored = $kept[$itemUlid][$domainId] ?? null;

                if ($stored !== null && $this->same($stored, $allocation['allocation_percent'] ?? null)) {
                    // Vale uma só vez: a mesma questão repetida no pedido não a herda.
                    unset($kept[$itemUlid][$domainId]);

                    continue;
                }

                $violations[] = [
                    'item' => $itemIndex,
                    'allocation' => $allocationIndex,
                    'message' => $stored === null
                        ? __('O domínio selecionado não pertence ao perfil ativo da turma.')
                        : __('«:domain» saiu do perfil: a parte desta questão nesse domínio não pode mudar. Desfaça a alteração nas outras linhas ou passe a questão para outro domínio.', [
                            'domain' => (string) Domain::query()->whereKey($domainId)->value('name'),
                        ]),
                ];

                break;
            }
        }

        return $violations;
    }

    /**
     * As associações a domínios fora do perfil ativo que as questões deste
     * elemento JÁ TÊM gravadas.
     *
     * @param  array<int, int>  $validDomainIds
     * @return array<string, array<int, array{percent: float, points: float}>> ulid da questão => domínio => associação
     */
    protected function stored(Instrument $instrument, array $validDomainIds): array
    {
        $kept = [];

        foreach ($instrument->items()->with('domainAllocations')->get() as $item) {
            foreach ($item->domainAllocations as $allocation) {
                if (! in_array((int) $allocation->domain_id, $validDomainIds, true)) {
                    $kept[(string) $item->ulid][(int) $allocation->domain_id] = [
                        'percent' => (float) $allocation->allocation_percent,
                        'points' => (float) $item->points_possible,
                    ];
                }
            }
        }

        return $kept;
    }

    /**
     * A mesma repartição, comparada como o formulário a escreve: em pontos, com
     * duas casas (uma percentagem guardada como 33,3333 volta como 33,3) — a
     * regra de InstrumentBuilder::changesAllocations().
     *
     * @param  array{percent: float, points: float}  $stored
     */
    protected function same(array $stored, mixed $submitted): bool
    {
        if (! is_numeric($submitted)) {
            return false;
        }

        $submitted = (float) $submitted;

        if (abs($submitted - $stored['percent']) <= 0.0001) {
            return true;
        }

        return $stored['points'] > 0.0
            && round($stored['points'] * $submitted / 100, 2) === round($stored['points'] * $stored['percent'] / 100, 2);
    }
}
