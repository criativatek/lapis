<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, ref, useId, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { exceptionKey, studentLabel } from '@/lib/assessmentAdaptations';
import type { AdaptationExceptionRecord } from '@/lib/assessmentAdaptations';

/**
 * Registar, corrigir ou retirar UMA exceção à aplicação de uma adaptação num elemento. Só o que
 * não correu como previsto: não há confirmação do resto, e o diálogo diz que a falta de registo
 * não quer dizer que a adaptação foi aplicada.
 */
const props = defineProps<{
    elementUlid: string;
    /** As adaptações por onde escolher (todas as do elemento, ou só as de um aluno). */
    records: AdaptationExceptionRecord[];
    /** A que já vem escolhida. */
    selected?: string | null;
}>();

const open = defineModel<boolean>('open', { required: true });

const OUTCOMES = [
    { value: 'not_applied', label: 'Não foi aplicada' },
    { value: 'applied_differently', label: 'Aplicada de outra forma' },
] as const;

const ids = useId();
const key = ref('');
const outcome = ref<string | null>(null);
const note = ref('');
const busy = ref(false);
const error = ref<string | null>(null);

const record = computed(() => props.records.find((candidate) => exceptionKey(candidate) === key.value) ?? null);
const students = computed(() => {
    const byStudent = new Map<string, AdaptationExceptionRecord[]>();

    for (const candidate of props.records) {
        byStudent.set(candidate.enrollment_ulid, [...(byStudent.get(candidate.enrollment_ulid) ?? []), candidate]);
    }

    return [...byStudent.values()];
});

function fill(): void {
    outcome.value = record.value?.exception?.outcome ?? null;
    note.value = record.value?.exception?.note ?? '';
    error.value = null;
}

watch(open, (value) => {
    if (value) {
        key.value = props.selected ?? (props.records.length === 1 ? exceptionKey(props.records[0]) : '');
        fill();
    }
}, { immediate: true });

function save(value: string | null): void {
    if (busy.value || record.value === null) {
        return;
    }

    busy.value = true;
    error.value = null;

    router.put(`/instruments/${props.elementUlid}/students/${record.value.enrollment_ulid}/adaptation-exception`, {
        measure: record.value.measure,
        code: record.value.code,
        outcome: value,
        note: value === null ? null : note.value.trim(),
        lock_version: record.value.exception?.lock_version ?? 0,
    }, {
        preserveScroll: true,
        preserveState: true,
        // Só a leitura das adaptações volta: as células por gravar da grelha ficam como estão.
        only: ['assessmentAdaptations'],
        onSuccess: () => {
            open.value = false;
        },
        onError: (errors) => {
            error.value = Object.values(errors)[0] ?? 'Não foi possível guardar a exceção.';
        },
        onFinish: () => {
            busy.value = false;
        },
    });
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent class="sm:max-w-md">
            <form class="space-y-4" @submit.prevent="save(outcome)">
                <DialogHeader>
                    <DialogTitle>Exceção à aplicação</DialogTitle>
                    <DialogDescription>
                        Só para o que não correu como previsto. Sem registo, nada se diz sobre a aplicação da adaptação. Não entra em nenhum cálculo nem documento da turma.
                    </DialogDescription>
                </DialogHeader>

                <div v-if="records.length > 1" class="grid gap-1.5">
                    <label :for="`${ids}-record`" class="text-sm font-medium">Aluno e adaptação</label>
                    <select :id="`${ids}-record`" v-model="key" class="min-h-11 w-full min-w-0 rounded-md border border-input bg-background px-3 text-sm" data-testid="exception-record" @change="fill">
                        <option value="" disabled>Escolher…</option>
                        <optgroup v-for="group in students" :key="group[0].enrollment_ulid" :label="studentLabel(group[0])">
                            <option v-for="candidate in group" :key="exceptionKey(candidate)" :value="exceptionKey(candidate)">{{ candidate.label }}</option>
                        </optgroup>
                    </select>
                </div>
                <p v-else-if="record" class="text-sm break-words"><span class="font-medium">{{ studentLabel(record) }}</span> · {{ record.label }}</p>

                <fieldset class="space-y-1" :disabled="record === null">
                    <legend class="text-sm font-medium">O que aconteceu</legend>
                    <label v-for="option in OUTCOMES" :key="option.value" class="flex min-h-11 items-center gap-2 text-sm">
                        <input v-model="outcome" type="radio" class="size-4" :name="`${ids}-outcome`" :value="option.value" :data-testid="`exception-${option.value}`">
                        {{ option.label }}
                    </label>
                </fieldset>

                <div class="grid gap-1.5">
                    <label :for="`${ids}-note`" class="text-sm font-medium">Nota <span class="font-normal text-muted-foreground">(opcional)</span></label>
                    <textarea :id="`${ids}-note`" v-model="note" rows="2" maxlength="300" :disabled="record === null" class="w-full rounded-md border border-input bg-background px-3 py-2 text-sm" data-testid="exception-note" />
                </div>
                <InputError :message="error ?? undefined" />

                <DialogFooter class="gap-2 sm:justify-between">
                    <Button v-if="record?.exception" type="button" variant="outline" class="min-h-11" :disabled="busy" data-testid="exception-remove" @click="save(null)">Retirar exceção</Button>
                    <Button type="submit" class="min-h-11 sm:ml-auto" :disabled="busy || record === null || outcome === null" data-testid="exception-save">Guardar</Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
