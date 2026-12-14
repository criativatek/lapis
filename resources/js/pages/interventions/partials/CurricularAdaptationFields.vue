<script setup lang="ts">
import { ChevronDown } from '@lucide/vue';
import { computed, ref } from 'vue';
import { CURRICULAR_TEXT_MAX } from '@/lib/curricularAdaptation';

/**
 * O bloco opcional «Adaptação curricular» do formulário de uma medida (EE06, parte 1). Só aparece
 * quando a medida é, ou inclui, uma adaptação curricular; nasce RECOLHIDO e nunca é uma pendência.
 * Abre sozinho quando já tem texto ou um erro — nada do que está escrito fica escondido.
 *
 * «Estratégias e recursos» não tem campo aqui: é o campo da estratégia que o formulário já tem, e
 * o bloco diz o que lá está e leva até ele.
 */
const changes = defineModel<string>('changes', { required: true });
const expectations = defineModel<string>('expectations', { required: true });
const assessment = defineModel<string>('assessment', { required: true });

const props = defineProps<{
    strategy: string;
    errors: { changes?: string; expectations?: string; assessment?: string };
}>();

const opened = ref(false);
const mustStayOpen = computed(
    () => [changes.value, expectations.value, assessment.value].some((text) => text.trim() !== '') || Object.values(props.errors).some((error) => Boolean(error)),
);
const open = computed(() => opened.value || mustStayOpen.value);

const fields = computed(() => [
    {
        key: 'changes' as const,
        label: 'O que se adapta',
        placeholder: 'Ex.: lê textos mais curtos, com o vocabulário trabalhado antes; os conteúdos são os da turma.',
        model: changes,
    },
    {
        key: 'expectations' as const,
        label: 'O que se espera do aluno',
        placeholder: 'Ex.: identifica a ideia principal e responde por palavras suas.',
        model: expectations,
    },
    {
        key: 'assessment' as const,
        label: 'Como se avalia',
        hint: 'Critérios, tipo de tarefa, cotação.',
        placeholder: 'Ex.: escolha múltipla e resposta curta; a ortografia não desconta.',
        model: assessment,
    },
]);

function focusStrategy(): void {
    document.getElementById('strategy')?.focus();
}
</script>

<template>
    <div class="rounded-lg border border-border" data-testid="curricular-fields">
        <button
            type="button"
            class="flex min-h-11 w-full items-center justify-between gap-2 px-3 py-2.5 text-left text-sm font-medium focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            :aria-expanded="open"
            :disabled="mustStayOpen"
            aria-controls="curricular-adaptation-fields"
            @click="opened = !opened"
        >
            <span>
                Adaptação curricular
                <span class="block font-normal text-muted-foreground">Opcional: diga em poucas palavras o que se adapta e como se avalia. A medida fica completa sem isto.</span>
            </span>
            <ChevronDown class="size-4 shrink-0 text-muted-foreground transition-transform" :class="open ? 'rotate-180' : ''" aria-hidden="true" />
        </button>

        <div v-if="open" id="curricular-adaptation-fields" class="space-y-3 border-t border-border p-3">
            <template v-for="field in fields" :key="field.key">
                <div v-if="field.key === 'assessment'" class="text-sm" data-testid="curricular-strategy">
                    <p class="text-xs font-medium">Estratégias e recursos</p>
                    <p v-if="strategy.trim() !== ''" class="break-words">{{ strategy }}</p>
                    <button
                        type="button"
                        class="inline-flex min-h-11 items-center text-left text-xs text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        @click="focusStrategy"
                    >
                        {{ strategy.trim() !== '' ? 'Alterar em «Intervenção — o que vamos fazer?»' : 'Escreve-se em «Intervenção — o que vamos fazer?»' }}
                    </button>
                </div>
                <label class="block text-sm">
                    <span class="mb-1 block text-xs font-medium">
                        {{ field.label }}<span v-if="field.hint" class="font-normal text-muted-foreground"> — {{ field.hint }}</span>
                    </span>
                    <textarea
                        v-model="field.model.value"
                        rows="2"
                        :maxlength="CURRICULAR_TEXT_MAX"
                        :placeholder="field.placeholder"
                        :aria-invalid="errors[field.key] ? 'true' : undefined"
                        class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm"
                        :data-testid="`curricular-${field.key}`"
                    ></textarea>
                    <span v-if="errors[field.key]" class="mt-1 block text-xs text-red-600">{{ errors[field.key] }}</span>
                </label>
            </template>
            <p class="text-xs text-muted-foreground">
                Lê-se na página da medida, na ficha e na «Evolução do aluno». Não aparece no Mapa de Medidas, na Pauta nem é enviado à IA.
            </p>
        </div>
    </div>
</template>
