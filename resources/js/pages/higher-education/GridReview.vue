<script setup lang="ts">
/**
 * Conferência: o que a grelha dá, o que está na pauta e o que a confirmação faz. Só o que o docente
 * deixar marcado passa para a pauta; substituir um valor lançado à mão pede marca expressa.
 */
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';
import PageHeader from '@/components/PageHeader.vue';
import SyntheticDataNotice from '@/components/teaching-levels/SyntheticDataNotice.vue';
import { Button } from '@/components/ui/button';
import { useHigherEducationConditionsLink } from '@/composables/useHigherEducationConditionsLink';
import {
    cents,
    formatCents,
    formatPoints,
    partialText,
} from '@/lib/higherEducationGrid';

type ReviewRow = {
    enrollment: string;
    name: string;
    number: string | null;
    status: string;
    obtained: string;
    applicable: string;
    corrected: string;
    pending: string;
    value: string | null;
    key: string;
    current: {
        status: string;
        value: string | null;
        origin: 'grid' | 'manual';
        by: string | null;
        at: string | null;
    } | null;
    revision: number | null;
    action: 'create' | 'update' | 'replace' | 'relaunch' | 'same' | 'none';
    reason: string | null;
};

const props = defineProps<{
    unit: { ulid: string; name: string; label: string; year_label: string };
    grid: {
        ulid: string;
        title: string;
        scale: string;
        total: string;
        confirmed_at: string | null;
    };
    rows: ReviewRow[];
    closed: string | null;
    canEdit: boolean;
    conditionsNotice?: string | null;
}>();

// Sem 2FA, o aviso do portão leva a Configurações › Segurança; senão, às condições.
const conditionsLink = useHigherEducationConditionsLink();

const base = `/superior/grelhas/${props.grid.ulid}`;
const results = `/superior/unidades/${props.unit.ulid}?separador=resultados`;

const CHANGES = ['create', 'update', 'replace', 'relaunch'];

/** Marcadas por omissão: as novas e as atualizações desta grelha. Nunca as substituições. */
const chosen = reactive<Record<string, boolean>>({});

watch(
    () => props.rows,
    (rows) => {
        for (const row of rows) {
            chosen[row.enrollment] =
                row.action === 'create' || row.action === 'update';
        }
    },
    { immediate: true },
);

const selectable = (row: ReviewRow) =>
    props.canEdit && !props.closed && CHANGES.includes(row.action);
/** Só o que está à vista se confirma: nunca uma linha escondida pelo filtro. */
const selected = computed(() =>
    shown.value.filter((row) => selectable(row) && chosen[row.enrollment]),
);

const count = (test: (row: ReviewRow) => boolean) =>
    props.rows.filter(test).length;
/** Um só «por corrigir»: tudo o que ainda não está completo, com ou sem pontuações. */
const counts = computed(() => ({
    complete: count((row) => row.status === 'complete'),
    pending: count(
        (row) => row.status === 'incomplete' || row.status === 'not_started',
    ),
    started: count((row) => row.status === 'incomplete'),
    absent: count((row) => row.status === 'absent'),
    excused: count((row) => row.status === 'excused'),
    same: count((row) => row.action === 'same'),
}));

/** Por omissão só o que muda (ou precisa de atenção). */
const view = ref<'changes' | 'pending' | 'all'>('changes');
const attention = (row: ReviewRow) =>
    CHANGES.includes(row.action) ||
    (row.action === 'none' &&
        (row.status === 'complete' ||
            row.status === 'absent' ||
            // Dispensado com uma nota que fica na pauta: tem de se ver.
            (row.status === 'excused' && row.current !== null)));
const shown = computed(() =>
    props.rows.filter((row) => {
        if (view.value === 'all') {
            return true;
        }

        return view.value === 'pending'
            ? row.status !== 'complete'
            : attention(row);
    }),
);
const anySelectable = computed(() => shown.value.some(selectable));

const page = usePage();
/** Todos os erros da confirmação, também os que a gravação das classificações dá por célula. */
const errors = computed(() => [
    ...new Set(
        Object.values((page.props.errors ?? {}) as Record<string, string>),
    ),
]);
const confirming = ref(false);

function confirm(): void {
    router.post(
        `${base}/confirmar`,
        {
            rows: selected.value.map((row) => ({
                enrollment: row.enrollment,
                key: row.key,
                revision: row.revision,
                replace: ['replace', 'relaunch'].includes(row.action),
            })),
        },
        {
            preserveScroll: true,
            onStart: () => (confirming.value = true),
            onFinish: () => (confirming.value = false),
        },
    );
}

function gridText(row: ReviewRow): string {
    if (row.status === 'absent') {
        return 'Faltou';
    }

    if (row.status === 'excused') {
        return 'Dispensado';
    }

    if (row.status === 'complete') {
        return `${formatPoints(row.obtained)} / ${formatPoints(row.applicable)}`;
    }

    if (row.status === 'not_started') {
        return 'Por corrigir';
    }

    return partialText({
        obtained: cents(row.obtained),
        applicable: cents(row.applicable),
        corrected: cents(row.corrected),
        pending: cents(row.pending),
        complete: false,
        started: true,
    });
}

function proposed(row: ReviewRow): string {
    if (row.status === 'absent') {
        return 'Falta';
    }

    return row.value === null ? '—' : formatCents(cents(row.value));
}

function currentText(row: ReviewRow): string {
    if (row.current === null) {
        return '—';
    }

    return row.current.status === 'absent'
        ? 'Falta'
        : row.current.value === null
          ? '—'
          : formatCents(cents(row.current.value));
}

function origin(row: ReviewRow): string {
    if (row.current === null) {
        return '';
    }

    const when = row.current.at
        ? new Date(row.current.at).toLocaleDateString('pt-PT')
        : '';

    return `${row.current.origin === 'grid' ? 'desta grelha' : 'lançada à mão'}${row.current.by ? ` por ${row.current.by}` : ''}${when ? ` em ${when}` : ''}`;
}

const ACTIONS: Record<string, string> = {
    create: 'Lançar',
    update: 'Atualizar',
    replace: 'Substituir o valor lançado à mão',
    relaunch: 'Voltar a lançar (foi apagada à mão)',
    same: 'Já coincide',
};
</script>

<template>
    <Head :title="`Conferência — ${grid.title}`" />

    <div class="mx-auto w-full max-w-5xl space-y-4 p-4">
        <p>
            <Link
                :href="base"
                class="inline-flex min-h-11 items-center text-sm text-primary underline-offset-4 hover:underline"
                >← Voltar à correção</Link
            >
        </p>
        <SyntheticDataNotice />
        <p
            v-if="conditionsNotice"
            class="rounded-lg border border-amber-500/50 bg-amber-500/10 p-3 text-sm"
            role="note"
            data-test="conditions-notice"
        >
            {{ conditionsNotice }}
            <a
                v-if="conditionsLink"
                :href="conditionsLink.href"
                target="_blank"
                rel="noopener"
                class="text-primary underline"
                data-test="conditions-notice-link"
                >{{ conditionsLink.label }}</a
            >
        </p>
        <PageHeader
            :title="`Conferência · ${grid.title}`"
            :description="`${unit.name} · ${unit.label} · ${unit.year_label} · classificação em ${formatPoints(grid.scale)}`"
        />

        <p class="text-sm" data-test="review-summary">
            {{ counts.complete }} corrigidos · {{ counts.pending }} por corrigir
            ({{ counts.started }} em curso) · {{ counts.absent }} com falta ·
            {{ counts.excused }} com dispensa · {{ counts.same }} já coincidem
        </p>
        <p
            v-if="closed"
            class="rounded-lg border border-amber-500/50 bg-amber-500/10 p-3 text-sm"
            role="note"
            data-test="review-closed"
        >
            {{ closed }} Em baixo vê o impacto proposto, sem nada ser aplicado.
        </p>
        <ul
            v-if="errors.length > 0"
            class="space-y-1 rounded-lg border border-destructive p-3 text-sm"
            role="alert"
            data-test="review-error"
        >
            <li v-for="message in errors" :key="message">{{ message }}</li>
        </ul>
        <label class="flex min-h-11 items-center gap-2 text-sm">
            Mostrar
            <select
                v-model="view"
                class="h-9 rounded-md border border-input bg-background px-2 pointer-coarse:h-11"
                data-test="review-view"
            >
                <option value="changes">O que muda</option>
                <option value="pending">Incompletos e estados</option>
                <option value="all">Todos os estudantes</option>
            </select>
        </label>

        <p
            v-if="shown.length === 0"
            class="rounded-lg border border-border p-4 text-sm"
            data-test="review-empty"
        >
            {{
                view === 'changes'
                    ? 'Não há nada por transferir: a pauta está de acordo com o que já foi corrigido.'
                    : 'Nada a mostrar nesta vista.'
            }}
        </p>
        <!-- No telemóvel cada linha é um cartão: o valor da grelha e o que acontece ficam à vista. -->
        <div v-else class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-sm sm:min-w-[36rem]">
                <thead class="bg-muted text-left max-sm:sr-only">
                    <tr>
                        <th class="px-3 py-2">Estudante</th>
                        <th class="px-3 py-2">Grelha</th>
                        <th class="px-3 py-2 text-right">Na pauta</th>
                        <th class="px-3 py-2 text-right">Da grelha</th>
                        <th class="px-3 py-2">O que acontece</th>
                    </tr>
                </thead>
                <tbody class="max-sm:block">
                    <tr
                        v-for="row in shown"
                        :key="row.enrollment"
                        class="border-t border-border align-top max-sm:grid max-sm:grid-cols-2 max-sm:py-2"
                        :data-test="`review-row-${row.enrollment}`"
                    >
                        <td class="px-3 py-1 max-sm:col-span-2 sm:py-2">
                            <span class="font-medium">{{ row.name }}</span>
                            <span class="block text-xs text-muted-foreground">{{
                                row.number ?? 'sem número'
                            }}</span>
                        </td>
                        <td class="px-3 py-1 max-sm:col-span-2 sm:py-2">
                            <span class="text-muted-foreground sm:hidden"
                                >Grelha:
                            </span>
                            {{ gridText(row) }}
                        </td>
                        <td
                            class="px-3 py-1 tabular-nums sm:py-2 sm:text-right"
                        >
                            <span
                                class="block text-xs text-muted-foreground sm:hidden"
                                >Na pauta</span
                            >
                            {{ currentText(row) }}
                            <span
                                v-if="row.current"
                                class="block text-xs text-muted-foreground"
                                >{{ origin(row) }}</span
                            >
                        </td>
                        <td
                            class="px-3 py-1 font-semibold tabular-nums sm:py-2 sm:text-right"
                        >
                            <span
                                class="block text-xs font-normal text-muted-foreground sm:hidden"
                                >Da grelha</span
                            >
                            {{ proposed(row) }}
                        </td>
                        <td class="px-3 py-1 max-sm:col-span-2 sm:py-2">
                            <label
                                v-if="selectable(row)"
                                class="flex min-h-11 items-start gap-2"
                            >
                                <input
                                    v-model="chosen[row.enrollment]"
                                    type="checkbox"
                                    class="mt-0.5 size-4"
                                    :data-test="`choose-${row.enrollment}`"
                                />
                                <span
                                    :class="{
                                        'font-medium': [
                                            'replace',
                                            'relaunch',
                                        ].includes(row.action),
                                    }"
                                    >{{ ACTIONS[row.action] }}</span
                                >
                            </label>
                            <span v-else-if="row.action === 'none'">{{
                                row.reason
                            }}</span>
                            <span v-else>{{ ACTIONS[row.action] }}</span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <Button
                v-if="canEdit && anySelectable"
                type="button"
                :disabled="
                    closed !== null || selected.length === 0 || confirming
                "
                :aria-busy="confirming"
                data-test="confirm-grid"
                @click="confirm"
                >Confirmar {{ selected.length }}
                {{
                    selected.length === 1 ? 'classificação' : 'classificações'
                }}</Button
            >
            <Button as-child variant="outline">
                <Link :href="results" data-test="open-results"
                    >Ver resultados e pauta</Link
                >
            </Button>
        </div>
    </div>
</template>
