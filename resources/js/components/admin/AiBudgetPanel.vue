<script setup lang="ts">
import { computed } from 'vue';

export type AiBudgetGroup = { key: string; calls: number; cents: number };

export type AiBudgetListed = {
    operation_id: string;
    month: string;
    capability: string;
    provider: string;
    model: string;
    exempt?: boolean;
    reserved_cents: number;
    created_at: string;
};

export type AiBudget = {
    month: string;
    configured: boolean;
    budget_cents: number | null;
    consumed_cents: number;
    reserved_cents: number;
    carried_over_cents: number;
    balance_cents: number | null;
    /** The administration workspace: its own totals, outside the budget above. */
    exempt: {
        accounts: number;
        consumed_cents: number;
        reserved_cents: number;
        carried_over_cents: number;
        alert_cents: number | null;
        /** Highest informative warning step reached this month. */
        alerted_cents: number | null;
        by_capability: AiBudgetGroup[];
        by_provider: AiBudgetGroup[];
    };
    /**
     * The internal demonstration account, told apart and NOT taken out: the same
     * operations are already in the regular users (and in the total).
     */
    internal_demo?: {
        organizations: number;
        calls: number;
        /** Should stay 0: the demonstration account is never an exempt one. */
        exempt_calls: number;
        consumed_cents: number;
        reserved_cents: number;
        by_capability: AiBudgetGroup[];
    };
    total: { consumed_cents: number; reserved_cents: number };
    by_capability: AiBudgetGroup[];
    by_provider: AiBudgetGroup[];
    /** Null for who may not see usage insights. */
    by_user: AiBudgetGroup[] | null;
    consumed_percent: number | null;
    committed_percent: number | null;
    alert_level: number;
    exhausted_at: string | null;
    by_day: AiBudgetGroup[];
    refusals: { reason: string; count: number }[];
    pending: AiBudgetListed[];
    charged_at_maximum: AiBudgetListed[];
};

const props = defineProps<{
    budget: AiBudget;
    capabilities: { value: string; label: string }[];
}>();

const euros = (cents: number | null) =>
    cents === null
        ? '—'
        : new Intl.NumberFormat('pt-PT', {
              style: 'currency',
              currency: 'EUR',
          }).format(cents / 100);

const capabilityLabel = (key: string) =>
    key === 'platform'
        ? 'Testes da plataforma'
        : (props.capabilities.find((capability) => capability.value === key)
              ?.label ?? key);

const monthInWords = (month: string) =>
    new Intl.DateTimeFormat('pt-PT', {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(`${month}-15T12:00:00Z`));

const monthName = computed(() => monthInWords(props.budget.month));

const dateTime = (iso: string) =>
    new Intl.DateTimeFormat('pt-PT', {
        dateStyle: 'long',
        timeStyle: 'short',
        timeZone: 'Europe/Lisbon',
    }).format(new Date(iso));

const reasons: Record<string, string> = {
    platform_budget: 'Saldo global insuficiente',
    budget_unconfigured: 'Orçamento não configurado',
    budget_price_unknown: 'Modelo sem preço conhecido',
    budget_busy: 'Saldo reservado por pedidos em curso',
    budget_concentration: 'Parte diária de um utilizador atingida',
};

const demo = computed(() =>
    props.budget.internal_demo !== undefined &&
    props.budget.internal_demo.organizations > 0
        ? props.budget.internal_demo
        : null,
);

const split = computed(() => [
    {
        label: 'Utilizadores regulares',
        consumed: props.budget.consumed_cents,
        reserved: props.budget.reserved_cents,
        total: false,
        part: false,
    },
    ...(demo.value === null
        ? []
        : [
              {
                  label: 'dos quais, conta de demonstração interna',
                  consumed: demo.value.consumed_cents,
                  reserved: demo.value.reserved_cents,
                  total: false,
                  part: true,
              },
          ]),
    {
        label: 'Contas de administração',
        consumed: props.budget.exempt.consumed_cents,
        reserved: props.budget.exempt.reserved_cents,
        total: false,
        part: false,
    },
    {
        label: 'Total da plataforma',
        consumed: props.budget.total.consumed_cents,
        reserved: props.budget.total.reserved_cents,
        total: true,
        part: false,
    },
]);

const userLabel = (key: string) => (key === '' ? 'Sem utilizador' : `#${key}`);

const tables = computed(() => [
    {
        title: 'Por funcionalidade',
        heading: 'Funcionalidade',
        rows: props.budget.by_capability,
        label: capabilityLabel,
    },
    {
        title: 'Por fornecedor',
        heading: 'Fornecedor',
        rows: props.budget.by_provider,
        label: (key: string) => key,
    },
    {
        title: 'Por utilizador',
        heading: 'Identificador interno',
        rows: props.budget.by_user ?? [],
        label: userLabel,
    },
    {
        title: 'Evolução diária',
        heading: 'Dia',
        rows: props.budget.by_day,
        label: (key: string) => key.slice(0, 10),
    },
    {
        title: 'Conta de demonstração interna, por funcionalidade',
        heading: 'Funcionalidade',
        rows: demo.value?.by_capability ?? [],
        label: capabilityLabel,
    },
    {
        title: 'Administração, por funcionalidade',
        heading: 'Funcionalidade',
        rows: props.budget.exempt.by_capability,
        label: capabilityLabel,
    },
    {
        title: 'Administração, por fornecedor',
        heading: 'Fornecedor',
        rows: props.budget.exempt.by_provider,
        label: (key: string) => key,
    },
]);
</script>

<template>
    <section
        aria-labelledby="orcamento-ia"
        class="rounded-lg border border-border p-4"
    >
        <h2 id="orcamento-ia" class="text-sm font-medium">
            Orçamento dos utilizadores regulares de {{ monthName }}
        </h2>
        <p class="mt-1 text-xs text-muted-foreground">
            Um só limite para os utilizadores regulares, em todos os
            fornecedores. As contas de administração são contadas à parte e não
            o reduzem. Só os administradores da plataforma veem estes valores.
        </p>

        <p
            v-if="!budget.configured"
            role="alert"
            class="mt-3 text-sm text-amber-800 dark:text-amber-300"
            data-test="budget-unconfigured"
        >
            O orçamento não está configurado no servidor: nenhum pedido
            faturável é enviado.
        </p>

        <dl class="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="rounded-lg bg-muted/40 p-3">
                <dt class="text-xs text-muted-foreground">Orçamento</dt>
                <dd class="text-lg font-semibold" data-test="budget-total">
                    {{ euros(budget.budget_cents) }}
                </dd>
            </div>
            <div class="rounded-lg bg-muted/40 p-3">
                <dt class="text-xs text-muted-foreground">Consumido</dt>
                <dd class="text-lg font-semibold">
                    {{ euros(budget.consumed_cents) }}
                </dd>
            </div>
            <div class="rounded-lg bg-muted/40 p-3">
                <dt class="text-xs text-muted-foreground">Reservado</dt>
                <dd class="text-lg font-semibold">
                    {{ euros(budget.reserved_cents) }}
                </dd>
            </div>
            <div class="rounded-lg bg-muted/40 p-3">
                <dt class="text-xs text-muted-foreground">Saldo</dt>
                <dd class="text-lg font-semibold" data-test="budget-balance">
                    {{ euros(budget.balance_cents) }}
                </dd>
            </div>
        </dl>

        <p
            v-if="budget.committed_percent !== null"
            class="mt-2 text-sm"
            data-test="budget-percent"
        >
            Consumido: {{ budget.consumed_percent }} %. Consumido e reservado:
            {{ budget.committed_percent }} %.
            {{
                budget.alert_level > 0
                    ? `Último alerta: ${budget.alert_level} %.`
                    : 'Sem alertas este mês.'
            }}
        </p>
        <p
            v-if="budget.exhausted_at"
            role="alert"
            class="mt-2 text-sm text-amber-800 dark:text-amber-300"
            data-test="budget-exhausted"
        >
            Há pedidos recusados por falta de saldo desde
            {{ dateTime(budget.exhausted_at) }}.
        </p>

        <p
            v-if="budget.carried_over_cents > 0"
            class="mt-2 text-xs text-amber-800 dark:text-amber-300"
        >
            O reservado inclui {{ euros(budget.carried_over_cents) }} de meses
            anteriores ainda por reconciliar.
        </p>

        <div class="mt-4 overflow-x-auto" data-test="budget-split">
            <table class="w-full text-sm">
                <caption
                    class="pb-1 text-left text-xs font-medium tracking-wide text-muted-foreground uppercase"
                >
                    Consumo total efetivo do mês
                </caption>
                <thead>
                    <tr
                        class="border-b border-border text-left text-xs text-muted-foreground"
                    >
                        <th scope="col" class="py-1.5 pr-3 font-medium">
                            Consumo
                        </th>
                        <th
                            scope="col"
                            class="py-1.5 pr-3 text-right font-medium"
                        >
                            Liquidado
                        </th>
                        <th scope="col" class="py-1.5 text-right font-medium">
                            Reservado
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="row in split"
                        :key="row.label"
                        class="border-b border-border/50"
                        :class="{
                            'font-semibold': row.total,
                            'text-muted-foreground': row.part,
                        }"
                        :data-test="
                            row.part ? 'budget-internal-demo' : undefined
                        "
                    >
                        <th
                            scope="row"
                            class="py-1.5 pr-3 text-left font-normal"
                            :class="{ 'pl-4': row.part }"
                        >
                            {{ row.label }}
                        </th>
                        <td class="py-1.5 pr-3 text-right tabular-nums">
                            {{ euros(row.consumed) }}
                        </td>
                        <td class="py-1.5 text-right tabular-nums">
                            {{ euros(row.reserved) }}
                        </td>
                    </tr>
                </tbody>
            </table>
            <p class="mt-1 text-xs text-muted-foreground">
                Cada grupo usa o seu workspace no fornecedor; os testes de
                ligação feitos por uma conta de administração usam o de
                produção. Valores estimados pela aplicação, com o preço de
                tabela e margens. Créditos promocionais e despesa faturada só se
                veem na consola do fornecedor.
                {{
                    budget.exempt.accounts === 0
                        ? 'Não há contas de administração configuradas.'
                        : `Contas de administração configuradas: ${budget.exempt.accounts}. Sem limite financeiro na aplicação.`
                }}
            </p>
            <p
                v-if="demo !== null"
                class="mt-1 text-xs text-muted-foreground"
                data-test="budget-internal-demo-note"
            >
                Conta de demonstração interna: {{ demo.calls }}
                {{ demo.calls === 1 ? 'operação' : 'operações' }}, já incluídas
                nos utilizadores regulares, no saldo e no total.
                <span
                    v-if="demo.exempt_calls > 0"
                    class="text-amber-800 dark:text-amber-300"
                    data-test="budget-internal-demo-exempt"
                >
                    Atenção:
                    {{
                        demo.exempt_calls === 1
                            ? '1 operação foi feita como conta de administração: não está nesta linha e conta nas contas de administração.'
                            : `${demo.exempt_calls} operações foram feitas como conta de administração: não estão nesta linha e contam nas contas de administração.`
                    }}
                </span>
            </p>
            <p
                v-if="budget.exempt.alerted_cents !== null"
                class="mt-1 text-sm text-amber-800 dark:text-amber-300"
                data-test="budget-exempt-alert"
            >
                Aviso informativo: o consumo das contas de administração passou
                {{ euros(budget.exempt.alerted_cents) }} este mês. Nada é
                bloqueado.
            </p>
        </div>

        <template v-for="table in tables" :key="table.title">
            <div v-if="table.rows.length > 0" class="mt-4 overflow-x-auto">
                <table class="w-full text-sm">
                    <caption
                        class="pb-1 text-left text-xs font-medium tracking-wide text-muted-foreground uppercase"
                    >
                        {{
                            table.title
                        }}
                    </caption>
                    <thead>
                        <tr
                            class="border-b border-border text-left text-xs text-muted-foreground"
                        >
                            <th scope="col" class="py-1.5 pr-3 font-medium">
                                {{ table.heading }}
                            </th>
                            <th
                                scope="col"
                                class="py-1.5 pr-3 text-right font-medium"
                            >
                                Operações
                            </th>
                            <th
                                scope="col"
                                class="py-1.5 text-right font-medium"
                            >
                                Valor
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in table.rows"
                            :key="row.key"
                            class="border-b border-border/50"
                        >
                            <th
                                scope="row"
                                class="py-1.5 pr-3 text-left font-normal"
                            >
                                {{ table.label(row.key) }}
                            </th>
                            <td class="py-1.5 pr-3 text-right tabular-nums">
                                {{ row.calls }}
                            </td>
                            <td class="py-1.5 text-right tabular-nums">
                                {{ euros(row.cents) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </template>

        <div
            v-if="budget.refusals.length > 0"
            class="mt-4 border-t border-border/60 pt-3"
        >
            <h3
                class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
            >
                Recusas pelo orçamento
            </h3>
            <ul class="mt-2 space-y-1">
                <li
                    v-for="row in budget.refusals"
                    :key="row.reason"
                    class="text-sm"
                >
                    {{ reasons[row.reason] ?? row.reason }}: {{ row.count }}
                </li>
            </ul>
        </div>

        <div
            v-if="budget.pending.length > 0"
            class="mt-4 border-t border-border/60 pt-3"
        >
            <h3
                class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
            >
                Pendentes de reconciliação
            </h3>
            <p class="mt-1 text-xs text-muted-foreground">
                Os dos utilizadores regulares continuam a contar no saldo; os
                assinalados «administração» contam apenas no total das contas de
                administração. Confirme na consola do fornecedor e feche cada um
                com
                <code
                    >php artisan lapis:ai-budget-reconcile {operação}
                    --charged</code
                >
                se foi cobrado, ou com <code>--not-charged</code> se não foi.
                Com as contagens do fornecedor, use
                <code>--input=N --output=N</code>.
            </p>
            <ul class="mt-2 space-y-1">
                <li
                    v-for="row in budget.pending"
                    :key="row.operation_id"
                    class="text-sm break-all"
                >
                    <code>{{ row.operation_id }}</code> · {{ row.provider }} /
                    {{ row.model }} · {{ euros(row.reserved_cents) }} ·
                    {{ monthInWords(row.month) }}
                    <template v-if="row.exempt">· administração</template>
                </li>
            </ul>
        </div>

        <div
            v-if="budget.charged_at_maximum.length > 0"
            class="mt-4 border-t border-border/60 pt-3"
            data-test="budget-maximum"
        >
            <h3
                class="text-xs font-medium tracking-wide text-muted-foreground uppercase"
            >
                Cobradas pelo máximo por incerteza
            </h3>
            <p class="mt-1 text-xs text-muted-foreground">
                Contam pelo valor máximo. Depois de confirmar na consola do
                fornecedor, corrija com
                <code
                    >php artisan lapis:ai-budget-reconcile {operação} --input=N
                    --output=N</code
                >, ou com <code>--not-charged</code> se nada foi cobrado.
            </p>
            <ul class="mt-2 space-y-1">
                <li
                    v-for="row in budget.charged_at_maximum"
                    :key="row.operation_id"
                    class="text-sm break-all"
                >
                    <code>{{ row.operation_id }}</code> ·
                    {{ dateTime(row.created_at) }} ·
                    {{ capabilityLabel(row.capability) }} · {{ row.model }} ·
                    {{ euros(row.reserved_cents) }}
                    <template v-if="row.exempt">· administração</template>
                </li>
            </ul>
        </div>
    </section>
</template>
