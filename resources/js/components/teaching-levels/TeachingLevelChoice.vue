<script setup lang="ts">
import { Layers, School, University } from '@lucide/vue';
import type { TeachingLevels } from '@/types/navigation';

/**
 * A escolha «Níveis em que leciono»: um grupo de rádio nativo (setas, Espaço e foco vêm do
 * browser), com as três opções com o mesmo peso visual e nenhuma marcada por omissão.
 */
const props = defineProps<{
    modelValue: TeachingLevels | null;
    legend: string;
    /** A legenda já é o título da página: fica só para leitores de ecrã. */
    hideLegend?: boolean;
    error?: string;
    disabled?: boolean;
}>();

const emit = defineEmits<{ 'update:modelValue': [value: TeachingLevels] }>();

const options = [
    {
        value: 'school',
        label: 'Ensino básico e secundário',
        hint: 'Turmas, perfis de avaliação, grelhas e pautas.',
        icon: School,
    },
    {
        value: 'higher',
        label: 'Ensino superior',
        hint: 'Unidades curriculares, estudantes e épocas de avaliação.',
        icon: University,
    },
    {
        value: 'both',
        label: 'Ambos',
        hint: 'As duas áreas, separadas, com passagem direta entre elas.',
        icon: Layers,
    },
] as const;
</script>

<template>
    <fieldset
        class="space-y-2 disabled:opacity-60"
        :disabled="disabled"
        :aria-describedby="error ? 'teaching-levels-error' : undefined"
    >
        <legend :class="hideLegend ? 'sr-only' : 'mb-2 text-sm font-medium'">
            {{ legend }}
        </legend>
        <label
            v-for="option in options"
            :key="option.value"
            class="flex min-h-16 cursor-pointer items-center gap-3 rounded-xl border border-input p-4 text-left transition-colors hover:bg-muted/50 has-checked:border-primary has-checked:bg-primary/5 has-checked:ring-1 has-checked:ring-primary has-focus-visible:ring-[3px] has-focus-visible:ring-ring/60"
            :data-test="`teaching-level-${option.value}`"
        >
            <input
                type="radio"
                name="teaching_levels"
                class="size-4 shrink-0 accent-primary"
                :value="option.value"
                :checked="props.modelValue === option.value"
                @change="emit('update:modelValue', option.value)"
            />
            <component
                :is="option.icon"
                aria-hidden="true"
                class="size-5 shrink-0 text-muted-foreground"
            />
            <span class="min-w-0">
                <span class="block text-sm font-medium">{{
                    option.label
                }}</span>
                <span class="block text-xs text-muted-foreground">{{
                    option.hint
                }}</span>
            </span>
        </label>
        <p
            v-if="error"
            id="teaching-levels-error"
            role="alert"
            class="text-sm text-destructive"
        >
            {{ error }}
        </p>
    </fieldset>
</template>
