<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed } from 'vue';
import TableShell from '@/components/TableShell.vue';
import { Button } from '@/components/ui/button';

/**
 * Admin → Inteligência Artificial → Consumo por utilizador (ADR-0019).
 *
 * Só para o operador da plataforma. A ordem da lista é por tokens; não há
 * posições nem comparações. O custo é sempre uma estimativa, e um modelo sem
 * preço mostra «—» em vez de zero.
 */
type Totals = {
    requests: number;
    succeeded: number;
    failed: number;
    blocked: number;
    input_tokens: number;
    output_tokens: number;
    cost: number | null;
    unpriced: boolean;
};

type Row = Totals & {
    key: string;
    user: string;
    account: string;
    capabilities: string[];
    last_used_at: string | null;
    /** Só no mês corrente: tokens da pessoa em todas as contas, contra o teto. */
    quota: { tokens: number; ceiling: number | null } | null;
};

type ModelRow = {
    model: string;
    requests: number;
    input_tokens: number;
    output_tokens: number;
    cost: number | null;
};

const props = defineProps<{
    month: string;
    months: string[];
    retention_months: number;
    rows: Row[];
    models: ModelRow[];
    totals: Totals & { users: number };
}>();

const numberFormat = new Intl.NumberFormat('pt-PT');
const costFormat = new Intl.NumberFormat('pt-PT', {
    style: 'currency',
    currency: 'USD',
    minimumFractionDigits: 2,
    maximumFractionDigits: 4,
});

const showsQuota = computed(() => props.rows.some((row) => row.quota !== null));

function isSpent(quota: Row['quota']): boolean {
    return quota !== null && quota.ceiling !== null && quota.tokens >= quota.ceiling;
}

const exportHref = computed(() => `/admin/ai/users/export?month=${props.month}`);

function formatNumber(value: number): string {
    return numberFormat.format(value);
}

function formatCost(cost: number | null): string {
    return cost === null ? '—' : costFormat.format(cost);
}

function monthLabel(month: string): string {
    return new Date(`${month}-01T00:00:00`).toLocaleDateString('pt-PT', { month: 'long', year: 'numeric' });
}

function formatLastUse(value: string | null): string {
    return value === null ? '—' : new Date(value).toLocaleString('pt-PT', { dateStyle: 'short', timeStyle: 'short' });
}

function changeMonth(event: Event): void {
    router.get('/admin/ai/users', { month: (event.target as HTMLSelectElement).value }, { preserveScroll: true });
}

const headCell = 'px-2 py-2 font-medium';
const numberCell = 'px-2 py-2 text-right tabular-nums';
</script>

<template>
    <Head title="Consumo de IA por utilizador — Backoffice" />

    <div class="space-y-5 p-4 md:p-6">
        <div class="flex flex-wrap items-end justify-between gap-3">
            <div>
                <Link href="/admin/ai" class="text-sm text-muted-foreground hover:underline">Inteligência Artificial</Link>
                <h1 class="text-xl font-semibold tracking-tight">Consumo de IA por utilizador</h1>
                <p class="text-sm text-muted-foreground">
                    Contagens e tokens — nunca perguntas, respostas ou conteúdo pedagógico. Os registos guardam-se
                    {{ retention_months }} meses de calendário.
                </p>
            </div>
            <div class="flex flex-wrap items-end gap-2">
                <label class="text-sm">
                    <span class="mb-1 block font-medium">Mês</span>
                    <select
                        :value="month"
                        class="h-9 rounded-md border border-border bg-background px-3 max-md:h-11"
                        data-test="month"
                        @change="changeMonth"
                    >
                        <option v-for="option in months" :key="option" :value="option">{{ monthLabel(option) }}</option>
                    </select>
                </label>
                <!-- Um descarregamento, não uma visita Inertia. -->
                <Button as-child variant="outline" class="max-md:h-11">
                    <a
                        :href="exportHref"
                        data-test="export"
                    >
                        Exportar CSV
                    </a>
                </Button>
            </div>
        </div>

        <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="rounded-lg bg-muted/40 p-3">
                <dt class="text-xs text-muted-foreground">Utilizadores</dt>
                <dd class="text-lg font-semibold">{{ formatNumber(totals.users) }}</dd>
            </div>
            <div class="rounded-lg bg-muted/40 p-3">
                <dt class="text-xs text-muted-foreground">Pedidos</dt>
                <dd class="text-lg font-semibold">{{ formatNumber(totals.requests) }}</dd>
                <dd class="text-xs text-muted-foreground">
                    {{ formatNumber(totals.succeeded) }} concluídos · {{ formatNumber(totals.failed) }} falhados ·
                    {{ formatNumber(totals.blocked) }} bloqueados
                </dd>
            </div>
            <div class="rounded-lg bg-muted/40 p-3">
                <dt class="text-xs text-muted-foreground">Tokens (entrada / saída)</dt>
                <dd class="text-lg font-semibold">{{ formatNumber(totals.input_tokens) }} / {{ formatNumber(totals.output_tokens) }}</dd>
            </div>
            <div class="rounded-lg bg-muted/40 p-3" data-test="total-cost">
                <dt class="text-xs text-muted-foreground">Custo estimado</dt>
                <dd class="text-lg font-semibold">{{ formatCost(totals.cost) }}</dd>
                <dd v-if="totals.unpriced" class="text-xs text-amber-600">Exclui o consumo de modelos sem preço.</dd>
            </div>
        </dl>

        <p class="text-xs text-muted-foreground">
            O custo é uma estimativa pelo preço de tabela de cada modelo, sobre os tokens registados. Não é a fatura.
        </p>

        <p v-if="showsQuota" class="text-xs text-muted-foreground" data-test="quota-note">
            A quota do mês é por pessoa: conta os tokens de entrada e de saída em todas as contas, contra o teto que se
            aplica na conta da linha.
        </p>

        <TableShell v-if="rows.length > 0">
            <template #head>
                <tr>
                    <th scope="col" :class="headCell">Utilizador</th>
                    <th scope="col" :class="headCell">Conta</th>
                    <th scope="col" :class="[headCell, 'text-right']">Pedidos</th>
                    <th scope="col" :class="[headCell, 'text-right']">Concluídos</th>
                    <th scope="col" :class="[headCell, 'text-right']">Falhados</th>
                    <th scope="col" :class="[headCell, 'text-right']">Bloqueados</th>
                    <th scope="col" :class="[headCell, 'text-right']">Tokens de entrada</th>
                    <th scope="col" :class="[headCell, 'text-right']">Tokens de saída</th>
                    <th v-if="showsQuota" scope="col" :class="[headCell, 'text-right']">Quota do mês</th>
                    <th scope="col" :class="[headCell, 'text-right']">Custo estimado</th>
                </tr>
            </template>
            <template #body>
                <tr v-for="row in rows" :key="row.key" class="align-top hover:bg-muted/20" data-test="usage-row">
                    <!-- Funcionalidades e último uso vivem aqui para a tabela caber sem deslizar. -->
                    <td class="min-w-40 px-2 py-2">
                        <span class="block font-medium">{{ row.user }}</span>
                        <span v-if="row.capabilities.length > 0" class="mt-0.5 block text-xs text-muted-foreground" data-test="capabilities">
                            {{ row.capabilities.join(', ') }}
                        </span>
                        <span class="mt-0.5 block text-xs text-muted-foreground" data-test="last-use">
                            Último uso: {{ formatLastUse(row.last_used_at) }}
                        </span>
                    </td>
                    <td class="min-w-28 px-2 py-2">{{ row.account }}</td>
                    <td :class="numberCell">{{ formatNumber(row.requests) }}</td>
                    <td :class="numberCell">{{ formatNumber(row.succeeded) }}</td>
                    <td :class="numberCell">{{ formatNumber(row.failed) }}</td>
                    <td :class="numberCell">{{ formatNumber(row.blocked) }}</td>
                    <td :class="numberCell">{{ formatNumber(row.input_tokens) }}</td>
                    <td :class="numberCell">{{ formatNumber(row.output_tokens) }}</td>
                    <td v-if="showsQuota" :class="numberCell" data-test="quota">
                        <template v-if="row.quota">
                            <span class="whitespace-nowrap">{{ formatNumber(row.quota.tokens) }} /</span>
                            {{ ' ' }}
                            <span class="whitespace-nowrap">{{ row.quota.ceiling === null ? 'sem teto' : formatNumber(row.quota.ceiling) }}</span>
                            <span v-if="isSpent(row.quota)" class="block text-xs text-amber-600">esgotada</span>
                        </template>
                        <template v-else>—</template>
                    </td>
                    <td :class="numberCell">
                        {{ formatCost(row.cost) }}
                        <span v-if="row.unpriced && row.cost !== null" class="block text-xs text-amber-600">parcial</span>
                    </td>
                </tr>
            </template>
        </TableShell>
        <p v-else class="rounded-xl border border-border px-3 py-8 text-center text-sm text-muted-foreground">
            Não há pedidos de IA registados neste mês.
        </p>

        <section v-if="models.length > 0" aria-labelledby="models-title" class="space-y-2">
            <h2 id="models-title" class="text-sm font-medium">Por modelo</h2>
            <TableShell>
                <template #head>
                    <tr>
                        <th scope="col" :class="headCell">Modelo</th>
                        <th scope="col" :class="[headCell, 'text-right']">Pedidos</th>
                        <th scope="col" :class="[headCell, 'text-right']">Tokens de entrada</th>
                        <th scope="col" :class="[headCell, 'text-right']">Tokens de saída</th>
                        <th scope="col" :class="[headCell, 'text-right']">Custo estimado</th>
                    </tr>
                </template>
                <template #body>
                    <tr v-for="row in models" :key="row.model" data-test="model-row">
                        <td class="px-3 py-2 whitespace-nowrap">{{ row.model }}</td>
                        <td :class="numberCell">{{ formatNumber(row.requests) }}</td>
                        <td :class="numberCell">{{ formatNumber(row.input_tokens) }}</td>
                        <td :class="numberCell">{{ formatNumber(row.output_tokens) }}</td>
                        <td :class="numberCell">{{ formatCost(row.cost) }}</td>
                    </tr>
                </template>
            </TableShell>
        </section>
    </div>
</template>
