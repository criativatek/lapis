<?php

namespace App\Services\Ai\Gateway;

use App\Models\AiUsageEvent;
use App\Models\Organization;
use App\Models\User;
use App\Services\Ai\Budget\AiExemptAccounts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * O consumo de um mês, por pessoa e conta — SÓ PARA O OPERADOR DA PLATAFORMA
 * (ADR-0019). Nenhum ecrã de uma organização lê daqui: esse é o `AiUsageSummary`,
 * que continua sem valores por pessoa.
 *
 * A SOMA É DO SQL. Agrupa por (utilizador, organização, modelo, funcionalidade,
 * estado), que é o que faz falta para contar, somar tokens e aplicar o preço de
 * cada modelo; o PHP só junta esses grupos, nunca as linhas. Todas as colunas
 * não agregadas estão no GROUP BY (ONLY_FULL_GROUP_BY).
 *
 * SEM UTILIZADOR NÃO É SEM CONSUMO. Uma linha de um utilizador eliminado, ou sem
 * organização, tem a sua própria linha e entra nos totais.
 *
 * A ordem é por tokens, por conveniência de leitura; não há posições.
 *
 * NO MÊS CORRENTE cada linha leva também a quota de tokens da pessoa: o que ela
 * gastou em TODAS as contas, contra o teto que se aplica na conta da linha
 * (`AiQuota`). Nos meses passados não leva: o teto de então não se guarda.
 */
class AiUsagePerUser
{
    public function __construct(
        protected AiPriceTable $prices,
        protected AiQuota $quota,
        protected AiExemptAccounts $exempt,
    ) {}

    /**
     * @return array{
     *     rows: list<array<string, mixed>>,
     *     models: list<array<string, mixed>>,
     *     totals: array<string, mixed>
     * }
     */
    public function forMonth(CarbonImmutable $month): array
    {
        $from = $month->startOfMonth();

        $groups = AiUsageEvent::query()
            ->platformFunded()
            ->toBase()
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $from->addMonth())
            ->selectRaw(
                'user_id, organization_id, model, capability, status, COUNT(*) as requests, '
                .'SUM(input_tokens) as input_tokens, SUM(output_tokens) as output_tokens, MAX(created_at) as last_at',
            )
            ->groupBy('user_id', 'organization_id', 'model', 'capability', 'status')
            ->get();

        $users = User::query()->whereIn('id', $groups->pluck('user_id')->filter()->unique())->pluck('name', 'id');
        $organizations = Organization::query()->whereIn('id', $groups->pluck('organization_id')->filter()->unique())->get()->keyBy('id');

        $isCurrentMonth = $from->isSameMonth(CarbonImmutable::now($from->getTimezone()));
        // Blocked calls record no tokens and failed ones record what was billed,
        // so summing every group is the same figure the quota counts.
        $tokensByUser = $groups->groupBy('user_id')->map(
            fn (Collection $userGroups): int => (int) $userGroups->sum('input_tokens') + (int) $userGroups->sum('output_tokens'),
        );
        $ceilings = [];

        $rows = [];

        foreach ($groups->groupBy(fn (object $group): string => $group->user_id.'|'.$group->organization_id) as $personGroups) {
            /** @var object{user_id: int|string|null, organization_id: int|string|null} $first */
            $first = $personGroups->first();

            $organization = $first->organization_id === null ? null : $organizations->get($first->organization_id);
            $quota = null;

            if ($isCurrentMonth && $first->user_id !== null) {
                $ceilingKey = (string) $organization?->getKey();

                if (! array_key_exists($ceilingKey, $ceilings)) {
                    $ceilings[$ceilingKey] = $this->quota->userMonthlyTokenLimit($organization);
                }

                $quota = [
                    'tokens' => $tokensByUser[$first->user_id],
                    'ceiling' => in_array((int) $first->user_id, $this->exempt->ids(), strict: true) ? null : $ceilings[$ceilingKey],
                ];
            }

            $rows[] = [
                'key' => ($first->user_id ?? '-').'|'.($first->organization_id ?? '-'),
                'user' => $first->user_id === null
                    ? 'Sem utilizador (eliminado ou sistema)'
                    : (string) ($users[$first->user_id] ?? 'Utilizador eliminado'),
                'account' => $first->organization_id === null
                    ? 'Sem conta (plataforma ou conta eliminada)'
                    : (string) ($organization->name ?? 'Conta eliminada'),
                'quota' => $quota,
                ...$this->totals($personGroups),
                'capabilities' => $this->capabilityLabels($personGroups),
                'last_used_at' => $this->lastUse($personGroups),
            ];
        }

        usort($rows, fn (array $a, array $b): int => [$b['input_tokens'] + $b['output_tokens'], $b['requests'], $a['user']]
            <=> [$a['input_tokens'] + $a['output_tokens'], $a['requests'], $b['user']]);

        return [
            'rows' => $rows,
            'models' => $this->models($groups),
            'totals' => [
                ...$this->totals($groups),
                'users' => $groups->pluck('user_id')->filter()->unique()->count(),
            ],
        ];
    }

    /**
     * @param  Collection<int, \stdClass>  $groups
     * @return array{requests: int, succeeded: int, failed: int, blocked: int, input_tokens: int, output_tokens: int, cost: float|null, unpriced: bool}
     */
    protected function totals(Collection $groups): array
    {
        $count = fn (string $status): int => (int) $groups->where('status', $status)->sum('requests');

        return [
            'requests' => (int) $groups->sum('requests'),
            'succeeded' => $count(AiUsageEvent::SUCCEEDED),
            'failed' => $count(AiUsageEvent::FAILED),
            'blocked' => $count(AiUsageEvent::BLOCKED),
            'input_tokens' => (int) $groups->sum('input_tokens'),
            'output_tokens' => (int) $groups->sum('output_tokens'),
            ...$this->cost($groups),
        ];
    }

    /**
     * `cost` soma só o que tem preço; `unpriced` diz que ficou consumo de fora.
     * Quando TUDO ficou de fora, o custo é null e não zero.
     *
     * @param  Collection<int, \stdClass>  $groups
     * @return array{cost: float|null, unpriced: bool}
     */
    protected function cost(Collection $groups): array
    {
        $cost = 0.0;
        $priced = false;
        $unpriced = false;

        foreach ($groups as $group) {
            $input = (int) $group->input_tokens;
            $output = (int) $group->output_tokens;

            // Sem tokens registados não há nada a preçar (um pedido bloqueado,
            // por exemplo, traz o modelo configurado e nenhum token).
            if ($input + $output === 0) {
                continue;
            }

            $estimate = $this->prices->estimate((string) $group->model, $input, $output);

            if ($estimate === null) {
                $unpriced = true;

                continue;
            }

            $priced = true;
            $cost += $estimate;
        }

        return [
            'cost' => $unpriced && ! $priced ? null : round($cost, 6),
            'unpriced' => $unpriced,
        ];
    }

    /**
     * Os pedidos bloqueados nunca chegaram a um modelo, por isso não entram.
     *
     * @param  Collection<int, \stdClass>  $groups
     * @return list<array<string, mixed>>
     */
    protected function models(Collection $groups): array
    {
        $rows = [];

        foreach ($groups->where('status', '!=', AiUsageEvent::BLOCKED)->groupBy('model') as $model => $modelGroups) {
            $totals = $this->totals($modelGroups);

            $rows[] = [
                'model' => (string) $model,
                'requests' => $totals['requests'],
                'input_tokens' => $totals['input_tokens'],
                'output_tokens' => $totals['output_tokens'],
                'cost' => $this->prices->estimate((string) $model, $totals['input_tokens'], $totals['output_tokens']),
            ];
        }

        usort($rows, fn (array $a, array $b): int => $a['model'] <=> $b['model']);

        return $rows;
    }

    /**
     * As funcionalidades USADAS: um pedido bloqueado não é utilização.
     *
     * @param  Collection<int, \stdClass>  $groups
     * @return list<string>
     */
    protected function capabilityLabels(Collection $groups): array
    {
        return array_values($groups
            ->where('status', '!=', AiUsageEvent::BLOCKED)
            ->pluck('capability')
            ->unique()
            ->map(fn (string $capability): string => AiCapability::tryFrom($capability)?->label()
                ?? ($capability === 'platform' ? 'Testes da plataforma' : $capability))
            ->sort()
            ->all());
    }

    /**
     * @param  Collection<int, \stdClass>  $groups
     */
    protected function lastUse(Collection $groups): ?string
    {
        $last = $groups->where('status', '!=', AiUsageEvent::BLOCKED)->max('last_at');

        return $last === null ? null : CarbonImmutable::parse((string) $last, (string) config('app.timezone'))->toIso8601String();
    }
}
