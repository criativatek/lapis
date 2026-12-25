<script setup lang="ts">
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';

/**
 * R7 — o que muda, aluno a aluno, ANTES de guardar uma correção de cotação ou de
 * configuração num elemento que já tem resultados. Calculado no servidor
 * (InstrumentChangeImpact), numa transação que se desfez: nada foi guardado.
 * Confirmar devolve a impressão digital, e o servidor só aplica exatamente isto.
 */
export type StructureImpact = {
    rows: {
        name: string;
        class_number: number | null;
        /** `domain` null: o resultado global da leitura; senão, o desse domínio. */
        cells: { reading: string; domain: string | null; before: string; after: string; decision_kept: boolean }[];
    }[];
    affected_enrollment_count: number;
    changed_result_count: number;
    moments: string[];
    fingerprint: string;
    /** Os dados mudaram desde o impacto que o professor confirmou: este é um impacto novo. */
    changed_since_shown?: boolean;
    notice?: string;
};

const props = defineProps<{ impact: StructureImpact | null; processing?: boolean }>();
const open = defineModel<boolean>('open', { default: false });
const emit = defineEmits<{ confirm: [fingerprint: string] }>();

const summary = computed(() => {
    const count = props.impact?.affected_enrollment_count ?? 0;

    return count === 1 ? 'Muda o resultado de 1 aluno.' : `Mudam os resultados de ${count} alunos.`;
});

type Cell = StructureImpact['rows'][number]['cells'][number];

/** Por aluno: o global de cada leitura e, à parte, as mudanças por domínio. */
const rows = computed(() =>
    (props.impact?.rows ?? []).map((row) => ({
        name: row.name,
        class_number: row.class_number,
        global: row.cells.filter((cell: Cell) => cell.domain === null),
        domains: row.cells.filter((cell: Cell) => cell.domain !== null),
    })),
);

const expanded = ref<Set<number>>(new Set());

function isExpanded(index: number): boolean {
    return expanded.value.has(index);
}

function toggle(index: number): void {
    const next = new Set(expanded.value);

    if (next.has(index)) {
        next.delete(index);
    } else {
        next.add(index);
    }

    expanded.value = next;
}

const anyDecisionKept = computed(() => props.impact?.rows.some((row) => row.cells.some((cell) => cell.decision_kept)) ?? false);

function confirm(): void {
    if (props.impact) {
        emit('confirm', props.impact.fingerprint);
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent v-if="impact" class="max-h-[90vh] overflow-y-auto sm:max-w-2xl" data-testid="structure-impact-dialog">
            <DialogHeader>
                <DialogTitle>Esta alteração muda resultados já lançados</DialogTitle>
                <DialogDescription>
                    Ainda nada foi guardado. {{ summary }} As classificações lançadas mantêm-se; muda o que se calcula a partir delas.
                </DialogDescription>
            </DialogHeader>

            <p
                v-if="impact.changed_since_shown && impact.notice"
                role="alert"
                class="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900"
                data-testid="structure-impact-changed"
            >
                {{ impact.notice }}
            </p>

            <!-- N3: uma linha por aluno com o resultado global; os domínios abrem-se a pedido.
                 Quem só muda nos domínios aparece na mesma, com esses domínios à vista. -->
            <ul class="divide-y text-sm" data-testid="structure-impact-table">
                <li v-for="(row, rowIndex) in rows" :key="`${row.class_number}-${row.name}-${rowIndex}`" class="py-2" data-testid="structure-impact-student">
                    <p class="font-medium">
                        <span v-if="row.class_number !== null" class="tabular-nums text-muted-foreground">{{ row.class_number }}.</span>
                        {{ row.name }}
                    </p>
                    <ul v-if="row.global.length" class="mt-1 space-y-0.5">
                        <li v-for="cell in row.global" :key="cell.reading" class="flex flex-wrap gap-x-2">
                            <span class="text-muted-foreground">{{ cell.reading }}:</span>
                            <span class="tabular-nums">{{ cell.before }} → {{ cell.after }}</span>
                            <span v-if="cell.decision_kept" class="text-xs text-muted-foreground">(a decisão já confirmada mantém-se)</span>
                        </li>
                    </ul>
                    <template v-if="row.domains.length">
                        <button
                            v-if="row.global.length"
                            type="button"
                            class="mt-1 text-xs font-medium underline"
                            :aria-expanded="isExpanded(rowIndex)"
                            data-testid="structure-impact-toggle-domains"
                            @click="toggle(rowIndex)"
                        >
                            {{ isExpanded(rowIndex) ? 'Esconder as mudanças por domínio' : `Ver as mudanças por domínio (${row.domains.length})` }}
                        </button>
                        <p v-else class="mt-1 text-xs text-muted-foreground">O resultado global não muda; mudam os domínios:</p>
                        <ul v-if="!row.global.length || isExpanded(rowIndex)" class="mt-1 space-y-0.5 pl-3">
                            <li v-for="cell in row.domains" :key="`${cell.reading}-${cell.domain}`" class="flex flex-wrap gap-x-2">
                                <span class="text-muted-foreground" data-testid="structure-impact-domain">{{ cell.reading }} · Domínio: {{ cell.domain }}:</span>
                                <span class="tabular-nums">{{ cell.before }} → {{ cell.after }}</span>
                            </li>
                        </ul>
                    </template>
                </li>
            </ul>

            <p v-if="anyDecisionKept" class="text-sm text-muted-foreground">
                Uma classificação já confirmada ou publicada não é recalculada: muda a leitura da pauta, não a decisão.
            </p>
            <p v-if="impact.moments.length" class="text-sm text-muted-foreground" data-testid="structure-impact-moments">
                {{ impact.moments.length === 1 ? 'O momento consolidado' : 'Os momentos consolidados' }}
                «{{ impact.moments.join('», «') }}»
                {{ impact.moments.length === 1 ? 'guardou o que leu e não muda.' : 'guardaram o que leram e não mudam.' }}
            </p>

            <DialogFooter class="gap-2">
                <Button type="button" variant="outline" class="min-h-11 sm:min-h-9" data-testid="structure-impact-cancel" @click="open = false">
                    Voltar e rever
                </Button>
                <Button type="button" class="min-h-11 sm:min-h-9" :disabled="processing" data-testid="structure-impact-confirm" @click="confirm">
                    Confirmar e guardar
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
