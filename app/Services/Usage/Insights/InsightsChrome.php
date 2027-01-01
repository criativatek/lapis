<?php

namespace App\Services\Usage\Insights;

use App\Models\Organization;
use App\Models\OrganizationType;
use App\Models\Plan;
use App\Support\InternalDemo\InternalDemo;
use App\Support\Retention\RetentionPolicy;
use App\Support\Usage\UsageCoverage;
use App\Support\Usage\UsageSegment;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * As props que todas as páginas do painel partilham: filtros, opções dos
 * filtros, cobertura e definições.
 */
final class InsightsChrome
{
    public function __construct(
        private readonly UsageCoverage $coverage,
        private readonly RetentionPolicy $retention,
    ) {}

    /**
     * @return array{filters: array<string, mixed>, options: array<string, mixed>, coverage: array<string, mixed>, definitions: list<array{term: string, text: string}>}
     */
    public function common(UsageFilters $filters): array
    {
        return [
            'filters' => $filters->toArray(),
            'options' => $this->options(),
            'coverage' => $this->coverage($filters),
            'definitions' => $this->definitions(),
        ];
    }

    /**
     * @return array{plans: list<array{key: string, label: string}>, organizations: list<array{ulid: string, name: string, type: string, classification: string}>, segments: list<array{key: string, label: string, description: string}>, signal_options: list<array{key: string, label: string}>}
     */
    public function options(): array
    {
        return [
            'plans' => array_values(Plan::query()->orderBy('sort_order')->orderBy('id')->get(['key', 'name'])
                ->map(fn (Plan $plan): array => ['key' => $plan->key, 'label' => $plan->name])
                ->all()),
            'organizations' => $this->accountOptions(),
            'segments' => array_map(
                fn (UsageSegment $segment): array => ['key' => $segment->value, 'label' => $segment->label(), 'description' => $segment->description()],
                UsageSegment::cases(),
            ),
            'signal_options' => array_map(
                fn (string $key): array => ['key' => $key, 'label' => FollowUpSignals::label($key)],
                FollowUpSignals::enabledKeys(),
            ),
        ];
    }

    /**
     * As contas do filtro. Em produção cada conta é uma pessoa: o nome de uma
     * conta pessoal é o do professor (o da organização é um nome interno que
     * ninguém reconhece); uma instituição mantém o seu. `type` deixa a página
     * distinguir as duas.
     *
     * @return list<array{ulid: string, name: string, type: string, classification: string}>
     */
    private function accountOptions(): array
    {
        $accounts = Organization::query()
            // A conta de demonstração interna não é uma conta a acompanhar (`InternalDemo`).
            ->where('is_internal_demo', false)
            ->whereNull('sandbox_of_user_id')
            ->with('owner:id,name')
            ->get(['ulid', 'name', 'type', 'owner_id', 'usage_classification'])
            ->map(fn (Organization $organization): array => [
                'ulid' => $organization->ulid,
                'name' => $organization->type === OrganizationType::Personal
                    ? ($organization->owner->name !== '' ? $organization->owner->name : $organization->name)
                    : $organization->name,
                'type' => $organization->type->value,
                'classification' => (string) $organization->usage_classification,
            ])
            ->all();

        usort($accounts, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']) ?: strcmp($a['ulid'], $b['ulid']));

        return $accounts;
    }

    /**
     * @return array<string, mixed>
     */
    public function coverage(UsageFilters $filters): array
    {
        $startedAt = $this->coverage->startedAt();
        $startDay = $this->coverage->startDay();
        $cutoff = $filters->today->subDays($this->retention->usageRollupsDays());
        $aggregatedAt = DB::table('usage_aggregation_state')->where('id', 1)->value('aggregated_at');

        $days = UsageDates::eachDay($filters->from, $filters->to);
        $covered = array_values(array_filter($days, fn ($day): bool => $this->coverage->isDayCovered($day)));
        $fullyCovered = array_filter($days, fn ($day): bool => $this->coverage->isDayFullyCovered($day));

        $periodStatus = match (true) {
            $covered === [] => 'none',
            count($fullyCovered) === count($days) => 'complete',
            default => 'partial',
        };

        $notes = [];

        $unclassified = Organization::query()->where('usage_classification', 'unclassified')->where('is_internal_demo', false)->whereNull('sandbox_of_user_id')->count();

        if ($unclassified > 0) {
            $notes[] = $unclassified === 1
                ? '1 conta está por classificar e não entra na utilização real.'
                : $unclassified.' contas estão por classificar e não entram na utilização real.';
        }

        if ($startedAt !== null && $startDay !== null && $filters->from->lessThanOrEqualTo($startDay) && $filters->to->greaterThanOrEqualTo($startDay)) {
            $notes[] = 'A recolha de métricas começou a '.$startedAt->format('d/m/Y').' às '.$startedAt->format('H:i').'. Esse dia é parcial e não há dados de utilização anteriores.';
        }

        if ($startDay === null) {
            $notes[] = 'A recolha de métricas ainda não foi ativada: não há dados de utilização, todos os dias aparecem como «Sem recolha» (nunca como zero) e não há sinais.';
        } elseif ($filters->from->lessThan($startDay)) {
            $lastBefore = $startDay->subDay()->min($filters->to);
            $notes[] = 'O período começa antes da recolha: de '.UsageDates::short($filters->from).' a '.UsageDates::short($lastBefore).' não há recolha e os dias aparecem como «Sem recolha», nunca como zero.';
        }

        $fromIso = UsageDates::iso($filters->from);
        $toIso = UsageDates::iso($filters->to);
        $gapDays = array_values(array_filter($this->coverage->gaps(), fn (string $day): bool => $day >= $fromIso && $day <= $toIso));

        if ($startDay !== null && $filters->from->greaterThanOrEqualTo($startDay) && count($covered) + count($gapDays) < count($days)) {
            $notes[] = 'Há dias do período em que a recolha esteve desligada; aparecem como «Sem recolha».';
        }

        if ($gapDays !== []) {
            $notes[] = (count($gapDays) === 1 ? '1 dia do período ficou' : count($gapDays).' dias do período ficaram')
                .' sem dados ('.implode(', ', array_map(fn (string $day): string => UsageDates::short(UsageDates::day($day)), $gapDays)).')'
                .': a agregação esteve parada mais tempo do que o prazo dos eventos, e o que foi recolhido expirou antes de ser contado. Aparecem como «Sem recolha», nunca como zero, e não entram nos sinais.';
        }

        // Quem se opôs à recolha não entra em número nenhum — nem como inativo.
        $optedOut = DB::table('users')->whereNull('anonymized_at')->whereNotNull('usage_opted_out_at')->count();

        if ($optedOut > 0) {
            $notes[] = $optedOut === 1
                ? '1 pessoa opôs-se à recolha: não tem métricas e fica fora de todos os números, sem contar como inativa.'
                : $optedOut.' pessoas opuseram-se à recolha: não têm métricas e ficam fora de todos os números, sem contar como inativas.';
        }

        if ($filters->adjustedToRetention) {
            $notes[] = 'O período foi ajustado ao prazo de conservação dos agregados ('.$this->retention->usageRollupsDays().' dias): começa a '.UsageDates::short($filters->from).'.';
        }

        // Uma conta que a agregação ainda não viu não tem estado: não entra na
        // lista nem nos sinais. Diz-se, em vez de a deixar sumir.
        $unseen = DB::table('users')
            ->whereNull('anonymized_at')
            ->whereNull('usage_opted_out_at')
            ->whereNull('closure_requested_at')
            ->whereNotIn('id', InternalDemo::memberIds())
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('usage_user_states')->whereColumn('usage_user_states.user_id', 'users.id'))
            ->count();

        if ($unseen > 0) {
            $notes[] = $unseen === 1
                ? '1 conta ainda não foi vista pela agregação (é feita a cada 15 minutos) e por agora não aparece no acompanhamento nem nos sinais.'
                : $unseen.' contas ainda não foram vistas pela agregação (é feita a cada 15 minutos) e por agora não aparecem no acompanhamento nem nos sinais.';
        }

        // O fim real do último período, e não o corte de uma lacuna.
        $lastEnd = $this->coverage->lastEndedAt();

        // Sem nenhum período, a nota «ainda não foi ativada» acima já diz tudo.
        if ($startedAt !== null) {
            if (! $this->coverage->isActive()) {
                $notes[] = 'A recolha de métricas está desligada'.($lastEnd !== null ? ' desde '.$lastEnd->format('d/m/Y').' às '.$lastEnd->format('H:i') : '').': os dias seguintes aparecem como «sem recolha», nunca como zero, e os sinais que dependem da atividade ficam por avaliar.';
            } elseif ($aggregatedAt === null) {
                $notes[] = 'A agregação diária ainda não correu: os números de atividade podem estar vazios.';
            } elseif (! FollowUpSignals::aggregationIsFresh(CarbonImmutable::now((string) config('app.timezone')))) {
                $notes[] = 'A última agregação tem mais de '.(int) config('usage.max_staleness_minutes', 60).' minutos ('.substr((string) $aggregatedAt, 8, 2).'/'.substr((string) $aggregatedAt, 5, 2).' às '.substr((string) $aggregatedAt, 11, 5).'): pode estar parada. Os números param nessa hora e os sinais que dependem da atividade ficam por avaliar.';
            }
        }

        return [
            'collection_started_at' => $startedAt?->format('Y-m-d H:i'),
            'start_day' => $startDay === null ? null : UsageDates::iso($startDay),
            'retention_cutoff' => UsageDates::iso($cutoff),
            'aggregated_at' => is_string($aggregatedAt) ? substr($aggregatedAt, 0, 16) : null,
            'observed_from' => $covered === [] ? null : UsageDates::iso($covered[0]),
            'observed_to' => $covered === [] ? null : UsageDates::iso($covered[array_key_last($covered)]),
            'period_status' => $periodStatus,
            'notes' => $notes,
        ];
    }

    /**
     * @return list<array{term: string, text: string}>
     */
    public function definitions(): array
    {
        return [
            ['term' => 'Utilizador ativo', 'text' => 'Pessoa com pelo menos uma interação elegível no intervalo: consultou deliberadamente uma funcionalidade ou concluiu uma ação. Conta uma só vez, mesmo em várias contas. Uma falha técnica sozinha não torna ninguém ativo.'],
            ['term' => 'Dia ativo', 'text' => 'Dia (de calendário, no fuso da aplicação) com pelo menos uma interação elegível. As semanas vão de segunda a domingo.'],
            ['term' => 'Última atividade observada', 'text' => 'O dia da última interação elegível registada. Não é o último login: o Lapispro não guarda essa data e o painel não a deduz de nada.'],
            ['term' => 'Ação concluída', 'text' => 'Operação confirmada pelo servidor sobre um registo, contada uma vez por registo e por dia. Gravar sem alterar nada, uma tentativa falhada ou um erro de validação não contam.'],
            ['term' => 'Elementos afetados', 'text' => 'Quantos registos uma ação tocou (alunos importados, células alteradas). Mostra-se à parte e nunca se soma às ações.'],
            ['term' => 'Falha técnica', 'text' => 'Operação que terminou com erro do servidor. Erros de validação, recusas de permissão, sessões expiradas e limites de pedidos não são falhas técnicas.'],
            ['term' => 'Segmentos', 'text' => 'Toda a conta nova conta como utilização real até ser marcada como teste e demonstração ou interna; nada é inferido da atividade nem da marca comercial de conta de teste. «Por classificar» mostra as que um operador marcou assim, de propósito, e não entram na utilização real. O pessoal interno conta sempre como interno.'],
            ['term' => 'Sinais', 'text' => 'Sugestões de verificação para a equipa interna, não diagnósticos: não dizem que alguém abandonou ou precisa de formação. Com recolha insuficiente para a janela da regra não há sinal: a pessoa fica «por avaliar».'],
        ];
    }
}
