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
import { formatDecimal } from '@/lib/higherEducation';
import { cents, formatCents, formatPoints, partialText } from '@/lib/higherEducationGrid';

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
    action: 'create' | 'update' | 'replace' | 'same' | 'none';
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
}>();

const base = `/superior/grelhas/${props.grid.ulid}`;
const results = `/superior/unidades/${props.unit.ulid}?separador=resultados`;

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
    props.canEdit &&
    !props.closed &&
    ['create', 'update', 'replace'].includes(row.action);
const selected = computed(() =>
    props.rows.filter((row) => selectable(row) && chosen[row.enrollment]),
);

const counts = computed(() => ({
    complete: props.rows.filter((row) => row.status === 'complete').length,
    incomplete: props.rows.filter((row) => row.status === 'incomplete').length,
    notStarted: props.rows.filter((row) => row.status === 'not_started')
        .length,
    absent: props.rows.filter((row) => row.status === 'absent').length,
    excused: props.rows.filter((row) => row.status === 'excused').length,
}));

const onlyPending = ref(false);
const shown = computed(() =>
    onlyPending.value
        ? props.rows.filter(
              (row) => row.action !== 'same' && row.status !== 'complete',
          )
        : props.rows,
);

const page = usePage();
const error = computed(
    () => (page.props.errors as Record<string, string> | undefined)?.confirm,
);
const confirming = ref(false);

function confirm(): void {
    router.post(
        `${base}/confirmar`,
        {
            rows: selected.value.map((row) => ({
                enrollment: row.enrollment,
                key: row.key,
                revision: row.revision,
                replace: row.action === 'replace',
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
        : formatDecimal(row.current.value);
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
        <PageHeader
            :title="`Conferência · ${grid.title}`"
            :description="`${unit.name} · ${unit.label} · ${unit.year_label} · classificação em ${formatPoints(grid.scale)}`"
        />

        <p class="text-sm" data-test="review-summary">
            {{ counts.complete }} corrigidos · {{ counts.incomplete }} em curso ·
            {{ counts.notStarted }} por corrigir · {{ counts.absent }} faltaram
            · {{ counts.excused }} dispensados
        </p>
        <p
            v-if="closed"
            class="rounded-lg border border-amber-500/50 bg-amber-500/10 p-3 text-sm"
            role="note"
            data-test="review-closed"
        >
            {{ closed }} Em baixo vê o impacto proposto, sem nada ser aplicado.
        </p>
        <p
            v-if="error"
            class="rounded-lg border border-destructive p-3 text-sm"
            role="alert"
            data-test="review-error"
        >
            {{ error }}
        </p>
        <label class="flex min-h-11 items-center gap-2 text-sm">
            <input v-model="onlyPending" type="checkbox" class="size-4" />
            Mostrar só os incompletos e os estados
        </label>

        <div class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full min-w-[36rem] text-sm">
                <thead class="bg-muted text-left">
                    <tr>
                        <th class="px-3 py-2">Estudante</th>
                        <th class="px-3 py-2">Grelha</th>
                        <th class="px-3 py-2 text-right">Na pauta</th>
                        <th class="px-3 py-2 text-right">Da grelha</th>
                        <th class="px-3 py-2">O que acontece</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="row in shown"
                        :key="row.enrollment"
                        class="border-t border-border align-top"
                        :data-test="`review-row-${row.enrollment}`"
                    >
                        <td class="px-3 py-2">
                            <span class="font-medium">{{ row.name }}</span>
                            <span
                                class="block text-xs text-muted-foreground"
                                >{{ row.number ?? 'sem número' }}</span
                            >
                        </td>
                        <td class="px-3 py-2">{{ gridText(row) }}</td>
                        <td class="px-3 py-2 text-right tabular-nums">
                            {{ currentText(row) }}
                            <span
                                v-if="row.current"
                                class="block text-xs text-muted-foreground"
                                >{{ origin(row) }}</span
                            >
                        </td>
                        <td
                            class="px-3 py-2 text-right font-semibold tabular-nums"
                        >
                            {{ proposed(row) }}
                        </td>
                        <td class="px-3 py-2">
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
                                        'font-medium':
                                            row.action === 'replace',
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
                v-if="canEdit"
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
