<script setup lang="ts">
import InputError from '@/components/InputError.vue';

/**
 * As RESPONSABILIDADES de um acompanhamento: uma ou mais, escolhidas por caixas de
 * verificação (alvos de 44 px). São as do profissional para com o aluno — não as
 * modalidades dos apoios, que se escolhem em cada apoio do horário. A ordem é sempre a da
 * lista do servidor, nunca a ordem em que se escolheu.
 */
export type ResponsibilityOption = { value: string; label: string };

const props = defineProps<{
    options: ResponsibilityOption[];
    error?: string;
}>();

const selected = defineModel<string[]>({ required: true });

function toggle(value: string, checked: boolean): void {
    const wanted = new Set(selected.value);

    if (checked) {
        wanted.add(value);
    } else {
        wanted.delete(value);
    }

    selected.value = props.options.map((option) => option.value).filter((option) => wanted.has(option));
}
</script>

<template>
    <fieldset class="grid gap-2" data-testid="responsibility-checklist" :aria-describedby="'responsibilities-hint'">
        <legend class="text-sm font-medium">Responsabilidades</legend>
        <p id="responsibilities-hint" class="text-xs text-muted-foreground">
            Escolha todas as que este profissional tem para com o aluno (pelo menos uma). A modalidade de cada apoio escolhe-se no próprio apoio, no horário.
        </p>
        <div class="grid gap-2 sm:grid-cols-2">
            <label
                v-for="option in options"
                :key="option.value"
                class="flex min-h-11 cursor-pointer items-center gap-3 rounded-md border border-border px-3 py-2 text-sm has-[:checked]:border-primary has-[:checked]:bg-primary/5"
            >
                <input
                    type="checkbox"
                    name="responsibilities[]"
                    class="size-5 shrink-0"
                    :value="option.value"
                    :checked="selected.includes(option.value)"
                    @change="toggle(option.value, ($event.target as HTMLInputElement).checked)"
                />
                <span>{{ option.label }}</span>
            </label>
        </div>
        <p v-if="selected.length === 0" class="text-xs text-muted-foreground" data-testid="responsibility-required">Escolha pelo menos uma responsabilidade.</p>
        <InputError :message="error" />
    </fieldset>
</template>
