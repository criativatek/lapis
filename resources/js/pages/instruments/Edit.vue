<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import DeleteInstrumentButton from '@/components/instruments/DeleteInstrumentButton.vue';
import ElementAdaptationsField from '@/components/instruments/ElementAdaptationsField.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import type { AssessmentAdaptations } from '@/lib/assessmentAdaptations';
import { REOPEN_CORRECTION_DESCRIPTION } from '@/lib/reopenCorrection';
import InstrumentForm from './InstrumentForm.vue';

type Option = { id: number; label: string; default_purpose?: string };

type ItemRow = {
    ulid: string;
    // Which section the question sits in, by position in `groups`.
    group_index: number;
    code: string;
    label: string;
    points_possible: number | null;
    is_bonus: boolean;
    has_scores: boolean;
    domains: { domain_id: number; allocation_percent: number }[];
};

// A group's identity is its ulid, and it has to survive the round trip. Leaving
// it out of `initial` made the form send a group with no ulid, which the server
// then read as a brand-new one and tried to insert at sequence 1 — colliding
// with the group already there.
type GroupRow = { ulid: string; label: string | null };

const props = defineProps<{
    /** Adaptações à avaliação dos alunos da turma (derivadas das medidas abertas); ausente quando não há. */
    assessmentAdaptations?: AssessmentAdaptations;
    instrument: {
        ulid: string;
        title: string;
        academic_period_id: number;
        instrument_type_id: number;
        applied_on: string;
        status: string;
        purpose: string;
        counts_toward_classification: boolean;
        total_points: number | null;
        allow_bonus: boolean;
        groups: GroupRow[];
        items: ItemRow[];
    };
    /** Sem resultados registados: o elemento pode eliminar-se (os rascunhos incluídos). */
    can_delete?: boolean;
    /** Correção concluída ou publicado: porque é que a cotação não pode mudar agora. */
    structure_lock?: string | null;
    /** Correção concluída: o professor pode reabri-la daqui, sem ir à grelha (T8). */
    can_reopen?: boolean;
    schoolClass: { ulid: string; label: string };
    periods: Option[];
    types: Option[];
    domains: Option[];
    // P8.1: conteúdos/aprendizagens já usados nesta turma e nas da mesma disciplina.
    contentSuggestions?: string[];
}>();

// Reactive on purpose: after a save is accepted Inertia keeps this page and
// hands it fresh props (new question and group identities). The form compares
// the new `initial` with what it holds and re-aligns itself.
const initial = computed(() => ({
    title: props.instrument.title,
    academic_period_id: props.instrument.academic_period_id,
    instrument_type_id: props.instrument.instrument_type_id,
    custom_instrument_type_name: '',
    applied_on: props.instrument.applied_on,
    purpose: props.instrument.purpose,
    counts_toward_classification: props.instrument.counts_toward_classification,
    total_points: props.instrument.total_points ?? '',
    allow_bonus: props.instrument.allow_bonus,
    submission_intent: 'prepare' as const,
    groups: props.instrument.groups,
    items: props.instrument.items,
}));

// T8: o fecho diz-se à entrada, com a saída ao lado — não só ao guardar.
const reopenDialogOpen = ref(false);
const reopening = ref(false);

function reopenCorrection(): void {
    router.post(`/instruments/${props.instrument.ulid}/reopen`, {}, {
        preserveScroll: true,
        onStart: () => (reopening.value = true),
        onFinish: () => {
            reopening.value = false;
            reopenDialogOpen.value = false;
        },
    });
}
</script>

<template>
    <Head :title="`Editar ${instrument.title}`" />

    <div class="mx-auto w-full max-w-3xl space-y-6 p-4">
        <Heading
            :title="`Elemento de Avaliação — ${instrument.title}`"
            description="Grelha de correção — Defina os domínios, questões e cotações deste Elemento de Avaliação."
        />
        <div
            v-if="structure_lock"
            class="rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-100"
            role="status"
            data-testid="structure-lock-notice"
        >
            <p>{{ structure_lock }}</p>
            <div class="mt-2 flex flex-wrap items-center gap-3">
                <Button v-if="can_reopen" type="button" size="sm" variant="outline" data-testid="structure-lock-reopen" @click="reopenDialogOpen = true">
                    Reabrir correção
                </Button>
                <Link :href="`/instruments/${instrument.ulid}`" class="font-medium underline">Ir para a grelha</Link>
            </div>
        </div>
        <Dialog v-model:open="reopenDialogOpen">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Reabrir a correção deste elemento de avaliação?</DialogTitle>
                    <DialogDescription data-testid="reopen-correction-description">
                        {{ REOPEN_CORRECTION_DESCRIPTION }}
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button type="button" variant="outline" @click="reopenDialogOpen = false">
                        Cancelar
                    </Button>
                    <Button type="button" :disabled="reopening" data-testid="structure-lock-reopen-confirm" @click="reopenCorrection">
                        Reabrir correção
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
        <div v-if="can_delete" class="flex justify-end">
            <DeleteInstrumentButton :ulid="instrument.ulid" :title="instrument.title" />
        </div>
        <InstrumentForm
            :periods="periods"
            :types="types"
            :domains="domains"
            :initial="initial"
            :school-class="schoolClass"
            :submit-url="`/instruments/${instrument.ulid}`"
            method="put"
            :already-prepared="instrument.status !== 'draft'"
            :content-suggestions="contentSuggestions ?? []"
        >
            <template #adaptations="{ date }">
                <ElementAdaptationsField
                    :class-ulid="schoolClass.ulid"
                    :date="date"
                    :element-ulid="instrument.ulid"
                    :initial="assessmentAdaptations"
                    :initial-date="instrument.applied_on"
                />
            </template>
        </InstrumentForm>
    </div>
</template>
