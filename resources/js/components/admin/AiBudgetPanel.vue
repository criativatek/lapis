<script setup lang="ts">
import { computed } from 'vue';

export type AiBudgetGroup = { key: string; calls: number; cents: number };

export type AiBudgetListed = {
    operation_id: string;
    month: string;
    capability: string;
    provider: string;
    model: string;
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

const tables = [
    {
        title: 'Por funcionalidade',
        heading: 'Funcionalidade',
        rows: 'by_capability',
        label: capabilityLabel,
    },
    {
        title: 'Por fornecedor',
        heading: 'Fornecedor',
        rows: 'by_provider',
        label: (key: string) => key,
    },
    {
        title: 'Por utilizador',
        heading: 'Identificador interno',
        rows: 'by_user',
        label: (key: string) => (key === '' ? 'Sem utilizador' : `#${key}`),
    },
    {
        title: 'Evolução diária',
        heading: 'Dia',
        rows: 'by_day',
        label: (key: string) => key.slice(0, 10),
    },
] as const;
</script>

<template>
    <section
        aria-labelledby="orcamento-ia"
        class="border-border rounded-lg border p-4"
    >
        <h2 id="orcamento-ia" class="text-sm font-medium">
            Orçamento global de {{ monthName }}
        </h2>
        <p class="text-muted-foreground mt-1 text-xs">
            Um só limite para toda a plataforma e todos os fornecedores. Só os
            administradores da plataforma veem estes valores.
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
            <div class="bg-muted/40 rounded-lg p-3">
                <dt class="text-muted-foreground text-xs">Orçamento</dt>
                <dd class="text-lg font-semibold" data-test="budget-total">
                    {{ euros(budget.budget_cents) }}
                </dd>
            </div>
            <div class="bg-muted/40 rounded-lg p-3">
                <dt class="text-muted-foreground text-xs">Consumido</dt>
                <dd class="text-lg font-semibold">
                    {{ euros(budget.consumed_cents) }}
                </dd>
            </div>
            <div class="bg-muted/40 rounded-lg p-3">
                <dt class="text-muted-foreground text-xs">Reservado</dt>
                <dd class="text-lg font-semibold">
                    {{ euros(budget.reserved_cents) }}
                </dd>
            </div>
            <div class="bg-muted/40 rounded-lg p-3">
                <dt class="text-muted-foreground text-xs">Saldo</dt>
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

        <template v-for="table in tables" :key="table.rows">
            <div
                v-if="(budget[table.rows] ?? []).length > 0"
                class="mt-4 overflow-x-auto"
            >
                <table class="w-full text-sm">
                    <caption
                        class="text-muted-foreground pb-1 text-left text-xs font-medium uppercase tracking-wide"
                    >
                        {{
                            table.title
                        }}
                    </caption>
                    <thead>
                        <tr
                            class="border-border text-muted-foreground border-b text-left text-xs"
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
                            v-for="row in budget[table.rows] ?? []"
                            :key="row.key"
                            class="border-border/50 border-b"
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
            class="border-border/60 mt-4 border-t pt-3"
        >
            <h3
                class="text-muted-foreground text-xs font-medium uppercase tracking-wide"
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
            class="border-border/60 mt-4 border-t pt-3"
        >
            <h3
                class="text-muted-foreground text-xs font-medium uppercase tracking-wide"
            >
                Pendentes de reconciliação
            </h3>
            <p class="text-muted-foreground mt-1 text-xs">
                Continuam a contar no saldo. Confirme na consola do fornecedor e
                feche cada um com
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
                    class="break-all text-sm"
                >
                    <code>{{ row.operation_id }}</code> · {{ row.provider }} /
                    {{ row.model }} · {{ euros(row.reserved_cents) }} ·
                    {{ monthInWords(row.month) }}
                </li>
            </ul>
        </div>

        <div
            v-if="budget.charged_at_maximum.length > 0"
            class="border-border/60 mt-4 border-t pt-3"
            data-test="budget-maximum"
        >
            <h3
                class="text-muted-foreground text-xs font-medium uppercase tracking-wide"
            >
                Cobradas pelo máximo por incerteza
            </h3>
            <p class="text-muted-foreground mt-1 text-xs">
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
                    class="break-all text-sm"
                >
                    <code>{{ row.operation_id }}</code> ·
                    {{ dateTime(row.created_at) }} ·
                    {{ capabilityLabel(row.capability) }} · {{ row.model }} ·
                    {{ euros(row.reserved_cents) }}
                </li>
            </ul>
        </div>
    </section>
</template>
