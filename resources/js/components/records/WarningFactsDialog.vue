<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, ref } from 'vue';
import { Dialog, DialogDescription, DialogHeader, DialogScrollContent, DialogTitle } from '@/components/ui/dialog';
import { warningFactsUrl } from './warningFacts';
import type { WarningFact, WarningFactsResponse } from './warningFacts';

/**
 * «ASSOCIAR A REGISTOS ANTERIORES» — os factos elegíveis do mesmo aluno e da
 * mesma turma, até à data da advertência (EvidenceController::warningFacts).
 * NADA vem marcado: o professor escolhe os que motivaram a advertência. Os que
 * já lhe estão associados aparecem marcados e desativados; os que têm outra
 * advertência, desativados com o motivo. Só se envia o que se escolheu agora.
 */
const props = defineProps<{
    warningUlid: string;
    /** Só para o cabeçalho. */
    studentName?: string | null;
    /** Para onde volta o foco ao fechar — o botão que abriu o diálogo. */
    returnFocus?: HTMLElement | null;
}>();

const emit = defineEmits<{ close: [] }>();

const trigger = props.returnFocus ?? (typeof document !== 'undefined' && document.activeElement instanceof HTMLElement ? document.activeElement : null);

const facts = ref<WarningFact[] | null>(null);
const loading = ref(false);
const failed = ref(false);
const chosen = ref<string[]>([]);
const submitting = ref(false);
const submitError = ref<string | null>(null);

const choosable = computed(() => (facts.value ?? []).filter((fact) => !fact.linked && !fact.linked_elsewhere));

async function load(): Promise<void> {
    loading.value = true;
    failed.value = false;

    try {
        const response = await fetch(warningFactsUrl(props.warningUlid), {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        const payload = (await response.json()) as WarningFactsResponse;
        facts.value = payload.facts;
        // Nada pré-marcado, seja o que for que o servidor diga.
        chosen.value = [];
    } catch {
        failed.value = true;
    } finally {
        loading.value = false;
    }
}

onMounted(load);

function when(iso: string): string {
    return new Date(iso).toLocaleDateString('pt-PT', { day: 'numeric', month: 'short', year: 'numeric' });
}

function factLabel(fact: WarningFact): string {
    return fact.detail_label ? `${fact.kind_label} — ${fact.detail_label}` : fact.kind_label;
}

function submit(): void {
    if (chosen.value.length === 0 || submitting.value) {
        return;
    }

    submitting.value = true;
    submitError.value = null;

    // O servidor responde com `back()`: a página volta com os registos atualizados e o aviso.
    router.post(
        warningFactsUrl(props.warningUlid),
        { facts: [...chosen.value] },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                close();
                router.reload({ only: ['records'] });
            },
            onError: (errors) => {
                submitError.value = String(errors.facts ?? Object.values(errors)[0] ?? 'Não foi possível associar os registos.');
            },
            onFinish: () => {
                submitting.value = false;
            },
        },
    );
}

function close(): void {
    emit('close');
    void nextTick(() => trigger?.focus());
}

function onOpenChange(open: boolean): void {
    if (!open) {
        close();
    }
}

function onCloseAutoFocus(event: Event): void {
    event.preventDefault();
}
</script>

<template>
    <Dialog :open="true" @update:open="onOpenChange">
        <DialogScrollContent class="max-w-lg gap-4 p-4 sm:p-6" data-test="warning-facts-dialog" @close-auto-focus="onCloseAutoFocus">
            <DialogHeader class="pr-8 text-left">
                <DialogTitle class="text-lg">Associar a registos anteriores</DialogTitle>
                <DialogDescription>
                    Só aparecem registos de {{ studentName ?? 'este aluno' }} nesta turma, até à data da advertência. Nada vem marcado: escolha os registos que motivaram a advertência.
                </DialogDescription>
            </DialogHeader>

            <p v-if="loading && facts === null" class="text-sm text-muted-foreground" role="status" data-test="warning-facts-loading">A carregar os registos…</p>

            <div v-else-if="failed && facts === null" class="space-y-2" role="alert">
                <p class="text-sm text-red-600">Não foi possível carregar os registos.</p>
                <button type="button" class="min-h-11 rounded-md border border-border px-3 text-sm hover:bg-muted/40" @click="load">Tentar novamente</button>
            </div>

            <template v-else-if="facts !== null">
                <p v-if="facts.length === 0" class="text-sm text-muted-foreground" data-test="warning-facts-empty">
                    Não há registos anteriores deste aluno que possam motivar uma advertência.
                </p>

                <fieldset v-else class="space-y-1">
                    <legend class="sr-only">Registos que motivaram a advertência</legend>
                    <ul class="space-y-1">
                        <li v-for="fact in facts" :key="fact.ulid">
                            <label
                                class="flex min-h-11 items-start gap-3 rounded-md px-2 py-2 text-sm"
                                :class="fact.linked || fact.linked_elsewhere ? 'text-muted-foreground' : 'cursor-pointer hover:bg-muted/40'"
                            >
                                <input
                                    v-if="fact.linked"
                                    type="checkbox"
                                    class="mt-0.5 size-5 shrink-0 rounded border-border"
                                    checked
                                    disabled
                                    :aria-describedby="`warning-fact-why-${fact.ulid}`"
                                    :data-fact="fact.ulid"
                                />
                                <input
                                    v-else
                                    v-model="chosen"
                                    type="checkbox"
                                    class="mt-0.5 size-5 shrink-0 rounded border-border"
                                    :value="fact.ulid"
                                    :disabled="fact.linked_elsewhere"
                                    :aria-describedby="fact.linked_elsewhere ? `warning-fact-why-${fact.ulid}` : undefined"
                                    :data-fact="fact.ulid"
                                />
                                <span class="min-w-0">
                                    <span class="block break-words">{{ factLabel(fact) }} · <span class="tabular-nums">{{ when(fact.occurred_at) }}</span></span>
                                    <span v-if="fact.linked" :id="`warning-fact-why-${fact.ulid}`" class="block text-xs">Já associado</span>
                                    <span v-else-if="fact.linked_elsewhere" :id="`warning-fact-why-${fact.ulid}`" class="block text-xs">Associado a outra advertência</span>
                                </span>
                            </label>
                        </li>
                    </ul>
                </fieldset>

                <p v-if="submitError" class="text-xs text-red-600" role="alert" data-test="warning-facts-error">{{ submitError }}</p>

                <div class="flex flex-wrap items-center justify-end gap-2">
                    <button type="button" class="min-h-11 rounded-md border border-border px-3 text-sm hover:bg-muted/40" @click="close">Cancelar</button>
                    <button
                        v-if="choosable.length > 0"
                        type="button"
                        class="min-h-11 rounded-md bg-primary px-4 text-sm font-medium text-primary-foreground hover:opacity-90 disabled:opacity-50"
                        :disabled="chosen.length === 0 || submitting"
                        data-test="warning-facts-submit"
                        @click="submit"
                    >
                        Associar registos escolhidos
                    </button>
                </div>
            </template>
        </DialogScrollContent>
    </Dialog>
</template>
