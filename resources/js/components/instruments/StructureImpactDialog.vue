<script setup lang="ts">
import { computed } from 'vue';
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

            <div class="overflow-x-auto">
                <table class="w-full text-sm" data-testid="structure-impact-table">
                    <thead>
                        <tr class="border-b text-left text-muted-foreground">
                            <th class="py-1 pr-2 font-medium">N.º</th>
                            <th class="py-1 pr-2 font-medium">Aluno</th>
                            <th class="py-1 pr-2 font-medium">Leitura</th>
                            <th class="py-1 pr-2 font-medium">Antes</th>
                            <th class="py-1 font-medium">Depois</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="row in impact.rows" :key="`${row.class_number}-${row.name}`">
                            <tr v-for="(cell, index) in row.cells" :key="`${cell.reading}-${cell.domain ?? ''}`" class="border-b last:border-0 align-top">
                                <td class="py-1 pr-2 tabular-nums">{{ index === 0 ? (row.class_number ?? '') : '' }}</td>
                                <td class="py-1 pr-2">{{ index === 0 ? row.name : '' }}</td>
                                <td class="py-1 pr-2">
                                    {{ cell.reading }}
                                    <span v-if="cell.domain" class="block text-xs text-muted-foreground" data-testid="structure-impact-domain">Domínio: {{ cell.domain }}</span>
                                </td>
                                <td class="py-1 pr-2 tabular-nums">{{ cell.before }}</td>
                                <td class="py-1 tabular-nums">
                                    {{ cell.after }}
                                    <span v-if="cell.decision_kept" class="block text-xs text-muted-foreground">a decisão já confirmada mantém-se</span>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>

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
