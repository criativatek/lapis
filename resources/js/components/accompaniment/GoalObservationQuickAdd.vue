<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { useUnsavedForm } from '@/composables/useUnsavedForms';
import { isNumericIndicator } from '@/lib/studentGoals';
import type { GoalIndicator, ObservationOptions } from '@/lib/studentGoals';

/**
 * Registar uma observação num objetivo em DOIS TOQUES: escolher um nível e «Registar»
 * (E13, EE11). Três leituras separadas, nunca somadas: o valor do indicador (só o que o
 * tipo do objetivo permite), a autonomia / necessidade de apoio e a apreciação do
 * desempenho. A nota e outra data são opcionais e ficam em «Mais».
 *
 * O servidor valida tudo de novo (StudentGoalRules::observation): esconder um campo
 * aqui não é a regra, é só não o oferecer.
 */
const props = defineProps<{
    goalUlid: string;
    indicator: GoalIndicator;
    options: ObservationOptions;
}>();

const form = useForm({
    value: '',
    scale_level: '',
    autonomy_level: '',
    performance: '',
    note: '',
    observed_on: '',
});

const more = ref(false);
const numeric = computed(() => isNumericIndicator(props.indicator.type));
const unit = computed(() => {
    if (props.indicator.type === 'percentage') {
        return '%';
    }

    if (props.indicator.type === 'duration') {
        return 'minutos';
    }

    return props.indicator.unit ?? '';
});
const autonomyIsIndicator = computed(() => props.indicator.type === 'autonomy_level');

const ready = computed(
    () =>
        form.value !== '' ||
        form.scale_level !== '' ||
        form.autonomy_level !== '' ||
        form.performance !== '' ||
        form.note.trim() !== '',
);

function toggle(field: 'scale_level' | 'autonomy_level' | 'performance', value: string): void {
    form[field] = form[field] === value ? '' : value;
}

function submit(): void {
    if (!ready.value) {
        return;
    }

    form.post(`/acompanhamento/objetivos/${props.goalUlid}/observacoes`, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            more.value = false;
        },
    });
}

// ALTERAÇÕES POR GUARDAR: sair com o formulário mexido pergunta primeiro (a guarda única
// da aplicação, useUnsavedForms).
useUnsavedForm(form, { label: 'Observação do objetivo', submit });
</script>

<template>
    <form class="rounded-lg border border-dashed border-border p-3" data-testid="goal-quick-add" @submit.prevent="submit">
        <!-- Enquanto grava, nada se mexe: o que se escrevesse agora perdia-se ao repor o formulário. -->
        <fieldset :disabled="form.processing" class="min-w-0 space-y-3">
        <p class="text-xs font-medium text-muted-foreground">Registar uma observação</p>

        <div v-if="indicator.type === 'qualitative_scale'" class="space-y-1">
            <p class="text-xs text-muted-foreground">Nível</p>
            <div class="flex flex-wrap gap-2">
                <button
                    v-for="option in options.scaleLevels"
                    :key="option.value"
                    type="button"
                    class="min-h-11 rounded-full border px-3 text-sm"
                    :class="form.scale_level === option.value ? 'border-primary bg-primary text-primary-foreground' : 'border-border'"
                    :aria-pressed="form.scale_level === option.value"
                    data-testid="chip-scale"
                    @click="toggle('scale_level', option.value)"
                >
                    {{ option.label }}
                </button>
            </div>
        </div>

        <div v-if="numeric" class="space-y-1">
            <label :for="`value-${goalUlid}`" class="text-xs text-muted-foreground">{{ indicator.label }}</label>
            <div class="flex items-center gap-2">
                <input
                    :id="`value-${goalUlid}`"
                    v-model="form.value"
                    type="number"
                    inputmode="decimal"
                    min="0"
                    :max="indicator.type === 'percentage' ? 100 : undefined"
                    :step="indicator.type === 'percentage' ? 'any' : 1"
                    class="h-11 w-28 rounded-md border border-border bg-transparent px-3 text-sm"
                    data-testid="value-input"
                />
                <span v-if="unit" class="text-sm text-muted-foreground">{{ unit }}</span>
            </div>
            <InputError :message="form.errors.value" />
        </div>

        <div class="space-y-1">
            <p class="text-xs text-muted-foreground">{{ autonomyIsIndicator ? 'Nível de autonomia (indicador)' : 'Autonomia / apoio' }}</p>
            <div class="flex flex-wrap gap-2">
                <button
                    v-for="option in options.autonomyLevels"
                    :key="option.value"
                    type="button"
                    class="min-h-11 rounded-full border px-3 text-sm"
                    :class="form.autonomy_level === option.value ? 'border-primary bg-primary text-primary-foreground' : 'border-border'"
                    :aria-pressed="form.autonomy_level === option.value"
                    data-testid="chip-autonomy"
                    @click="toggle('autonomy_level', option.value)"
                >
                    {{ option.label }}
                </button>
            </div>
        </div>

        <div class="space-y-1">
            <p class="text-xs text-muted-foreground">Desempenho</p>
            <div class="flex flex-wrap gap-2">
                <button
                    v-for="option in options.performances"
                    :key="option.value"
                    type="button"
                    class="min-h-11 rounded-full border px-3 text-sm"
                    :class="form.performance === option.value ? 'border-primary bg-primary text-primary-foreground' : 'border-border'"
                    :aria-pressed="form.performance === option.value"
                    data-testid="chip-performance"
                    @click="toggle('performance', option.value)"
                >
                    {{ option.label }}
                </button>
            </div>
        </div>

        <div v-if="more" class="space-y-2">
            <label :for="`note-${goalUlid}`" class="text-xs text-muted-foreground">Nota ou evidência (opcional)</label>
            <textarea
                :id="`note-${goalUlid}`"
                v-model="form.note"
                rows="2"
                maxlength="2000"
                class="w-full rounded-md border border-border bg-transparent px-3 py-2 text-sm"
                data-testid="note-input"
            />
            <p class="text-xs text-muted-foreground">Descreva o que observou. Não escreva diagnósticos nem dados de saúde.</p>
            <label :for="`day-${goalUlid}`" class="text-xs text-muted-foreground">Dia (por omissão, hoje)</label>
            <input :id="`day-${goalUlid}`" v-model="form.observed_on" type="date" :max="options.today" class="h-11 rounded-md border border-border bg-transparent px-3 text-sm" />
            <InputError :message="form.errors.observed_on" />
        </div>

        <InputError :message="form.errors.note ?? form.errors.scale_level ?? form.errors.autonomy_level ?? form.errors.performance" />

        <div class="flex flex-wrap gap-2">
            <Button type="submit" class="min-h-11" :disabled="!ready || form.processing" data-testid="quick-add-submit">Registar</Button>
            <Button v-if="!more" type="button" variant="ghost" class="min-h-11" @click="more = true">Mais (nota, outro dia)</Button>
        </div>
        </fieldset>
    </form>
</template>
