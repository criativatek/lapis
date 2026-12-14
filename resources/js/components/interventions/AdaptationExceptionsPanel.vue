<script setup lang="ts">
import { computed, ref } from 'vue';
import AdaptationExceptionDialog from '@/components/interventions/AdaptationExceptionDialog.vue';
import { exceptionKey, studentLabel } from '@/lib/assessmentAdaptations';
import type { AdaptationExceptions } from '@/lib/assessmentAdaptations';

/**
 * As exceções registadas num elemento e, a quem avalia a turma, o gesto de registar outra. Sem
 * exceções não diz nada sobre a aplicação — nem que correu bem, nem que falta registar.
 */
const props = defineProps<{ exceptions: AdaptationExceptions }>();

const open = ref(false);
const selected = ref<string | null>(null);

const registered = computed(() => props.exceptions.records.filter((record) => record.exception !== null));
const editing = computed(() => (selected.value === null ? props.exceptions.records.filter((record) => record.exception === null) : props.exceptions.records.filter((record) => exceptionKey(record) === selected.value)));
const canAdd = computed(() => props.exceptions.can_write && props.exceptions.can_add && props.exceptions.records.some((record) => record.exception === null));

function edit(key: string | null): void {
    selected.value = key;
    open.value = true;
}
</script>

<template>
    <div v-if="registered.length > 0 || canAdd" class="space-y-2 border-t border-border pt-3" data-testid="adaptation-exceptions">
        <template v-if="registered.length > 0">
            <p class="text-xs font-medium text-muted-foreground">Exceções registadas à aplicação</p>
            <ul class="space-y-1">
                <li v-for="record in registered" :key="exceptionKey(record)" class="flex flex-wrap items-center gap-x-3" data-testid="adaptation-exception">
                    <span class="min-w-0 break-words">
                        {{ studentLabel(record) }} · {{ record.label }} — <span class="font-medium">{{ record.exception!.outcome_label }}</span><template v-if="record.exception!.note">: {{ record.exception!.note }}</template>
                        <span v-if="!record.in_force" class="block text-xs text-muted-foreground">A medida já não está em vigor à data deste elemento.</span>
                    </span>
                    <button
                        v-if="exceptions.can_write"
                        type="button"
                        class="inline-flex min-h-11 items-center text-sm text-primary underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        :aria-label="`Alterar a exceção de ${record.name}: ${record.label}`"
                        @click="edit(exceptionKey(record))"
                    >Alterar</button>
                </li>
            </ul>
        </template>
        <button
            v-if="canAdd"
            type="button"
            class="inline-flex min-h-11 items-center text-sm text-primary underline underline-offset-4 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            data-testid="exception-add"
            @click="edit(null)"
        >Registar uma exceção à aplicação</button>

        <AdaptationExceptionDialog v-if="exceptions.can_write" v-model:open="open" :element-ulid="exceptions.element" :records="editing" :selected="selected" />
    </div>
</template>
