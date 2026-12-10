<script setup lang="ts">
import { X } from '@lucide/vue';
import { computed, ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

/**
 * Uma lista curta de etiquetas de texto (necessidades pedagógicas, competências, objetivos,
 * etiquetas livres) de um recurso da biblioteca (EE17). Escreve-se e acrescenta-se com Enter, com
 * o botão ou ao sair do campo (nada escrito se perde ao guardar); cada uma retira-se com um
 * toque. Sem repetições (sem diferença de maiúsculas). As sugestões são só sugestões.
 */
const props = withDefaults(
    defineProps<{
        id: string;
        label: string;
        help?: string;
        modelValue: string[];
        max: number;
        maxLength: number;
        suggestions?: string[];
        placeholder?: string;
    }>(),
    { help: '', suggestions: () => [], placeholder: '' },
);

const emit = defineEmits<{ 'update:modelValue': [value: string[]] }>();

const draft = ref('');
const full = computed(() => props.modelValue.length >= props.max);
const listId = computed(() => `${props.id}-suggestions`);

function add(): void {
    const value = draft.value.replace(/\s+/g, ' ').trim().slice(0, props.maxLength);

    if (value === '' || full.value) {
        return;
    }

    if (!props.modelValue.some((existing) => existing.toLocaleLowerCase('pt-PT') === value.toLocaleLowerCase('pt-PT'))) {
        emit('update:modelValue', [...props.modelValue, value]);
    }

    draft.value = '';
}

function remove(value: string): void {
    emit(
        'update:modelValue',
        props.modelValue.filter((existing) => existing !== value),
    );
}
</script>

<template>
    <div class="grid gap-1.5" :data-testid="`tag-list-${id}`">
        <label :for="id" class="text-sm font-medium">{{ label }}</label>
        <ul v-if="modelValue.length > 0" class="flex flex-wrap gap-1.5" :aria-label="label">
            <li v-for="value in modelValue" :key="value" class="inline-flex items-center rounded-full border border-border pl-3 text-sm wrap-anywhere">
                {{ value }}
                <Button type="button" variant="ghost" class="min-h-11 min-w-11 rounded-full" :aria-label="`Retirar «${value}»`" @click="remove(value)">
                    <X class="size-4" aria-hidden="true" />
                </Button>
            </li>
        </ul>
        <div class="flex gap-2">
            <Input
                :id="id"
                v-model="draft"
                class="min-h-11 flex-1"
                :maxlength="maxLength"
                :placeholder="placeholder"
                :disabled="full"
                :list="suggestions.length > 0 ? listId : undefined"
                @keydown.enter.prevent="add"
                @blur="add"
            />
            <Button type="button" variant="outline" class="min-h-11" :disabled="full || draft.trim() === ''" @click="add">Acrescentar</Button>
        </div>
        <datalist v-if="suggestions.length > 0" :id="listId">
            <option v-for="suggestion in suggestions" :key="suggestion" :value="suggestion" />
        </datalist>
        <p v-if="help" class="text-xs text-muted-foreground">{{ help }}</p>
    </div>
</template>
