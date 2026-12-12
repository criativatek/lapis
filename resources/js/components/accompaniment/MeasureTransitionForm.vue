<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import SensitiveTextHint from '@/components/accompaniment/SensitiveTextHint.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import type { ContinuityDecisionOption, ContinuityOption } from '@/lib/continuity';

/**
 * A DECISÃO DE TRANSIÇÃO sobre uma medida anterior (E13, EE19; §10.19): manter, ajustar ou
 * terminar — um gesto expresso, a revisão de sempre com uma decisão. Nada vem escolhido: sem
 * decisão o botão não envia. «Manter» e «Ajustar» continuam a medida neste acompanhamento;
 * «Terminar» deixa-a na história. Ajustar e terminar pedem o fundamento.
 *
 * O servidor valida tudo de novo (DecideMeasureTransition): esconder ou mostrar aqui não é
 * a regra. Alvos de 44 px no telemóvel.
 */
const props = defineProps<{
    measureUlid: string;
    decisions: ContinuityDecisionOption[];
    implementations: ContinuityOption[];
    adequacies: ContinuityOption[];
}>();

const form = useForm({
    decision: '',
    implementation: '',
    adequacy: '',
    notes: '',
});

const chosen = computed(() => props.decisions.find((option) => option.value === form.decision) ?? null);
const needsGrounds = computed(() => chosen.value?.requires_grounds === true);
const ready = computed(() => chosen.value !== null && (!needsGrounds.value || form.notes.trim() !== ''));

function submit(): void {
    if (!ready.value) {
        return;
    }

    form.post(`/acompanhamento/medidas/${props.measureUlid}/transicao`, { preserveScroll: true });
}

// ALTERAÇÕES POR GUARDAR: sair com o formulário mexido pergunta primeiro (a guarda única
// da aplicação, useUnsavedForms).
useUnsavedForm(form, { label: 'Decisão sobre a medida', submit });
</script>

<template>
    <form class="space-y-3" data-testid="measure-transition-form" @submit.prevent="submit">
        <fieldset class="space-y-2">
            <legend class="text-xs font-medium text-muted-foreground">Decisão</legend>
            <div class="flex flex-wrap gap-2" role="radiogroup">
                <button
                    v-for="option in decisions"
                    :key="option.value"
                    type="button"
                    role="radio"
                    :aria-checked="form.decision === option.value"
                    class="min-h-11 rounded-md border px-3 text-sm font-medium"
                    :class="form.decision === option.value ? 'border-primary bg-primary text-primary-foreground' : 'border-border hover:bg-muted'"
                    :data-testid="`transition-decision-${option.value}`"
                    @click="form.decision = option.value"
                >
                    {{ option.label }}
                </button>
            </div>
            <p v-if="chosen" class="text-xs text-muted-foreground">
                <template v-if="chosen.continues">A medida continua neste acompanhamento, com a autoria e as revisões que tinha.</template>
                <template v-else>A medida fica na história, com esta decisão. O estado não muda.</template>
            </p>
            <InputError :message="form.errors.decision" />
        </fieldset>

        <div class="grid gap-3 sm:grid-cols-2">
            <label class="grid gap-1 text-xs font-medium text-muted-foreground">
                Implementação (opcional)
                <NativeSelect v-model="form.implementation" class="min-h-11" data-testid="transition-implementation">
                    <option value="">Não avaliada</option>
                    <option v-for="option in implementations" :key="option.value" :value="option.value">{{ option.label }}</option>
                </NativeSelect>
            </label>
            <label class="grid gap-1 text-xs font-medium text-muted-foreground">
                Adequação (opcional)
                <NativeSelect v-model="form.adequacy" class="min-h-11" data-testid="transition-adequacy">
                    <option value="">Não avaliada</option>
                    <option v-for="option in adequacies" :key="option.value" :value="option.value">{{ option.label }}</option>
                </NativeSelect>
            </label>
        </div>

        <label class="grid gap-1 text-xs font-medium text-muted-foreground">
            {{ needsGrounds ? 'Fundamento (obrigatório)' : 'Fundamento (opcional)' }}
            <textarea
                v-model="form.notes"
                rows="3"
                maxlength="2000"
                class="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm text-foreground"
                data-testid="transition-notes"
            />
        </label>
        <SensitiveTextHint />
        <InputError :message="form.errors.notes" />

        <Button type="submit" class="min-h-11" :disabled="!ready || form.processing" data-testid="transition-submit">Registar decisão</Button>
    </form>
</template>
