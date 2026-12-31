<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';

/**
 * A caixa única de aceitação das condições de utilização (registo e reconfirmação).
 *
 * UMA caixa, nunca pré-selecionada. Os quatro documentos são ligações que abrem num separador novo:
 * consultá-los não toca no que já se escreveu, e não é preciso abri-los para aceitar — nada de
 * temporizadores, de percorrer até ao fim nem de janelas obrigatórias. A frase vem do servidor aos
 * bocados (`segments`), e o hash do texto apresentado segue num campo escondido: se os documentos
 * mudarem entre abrir o formulário e submeter, o servidor recusa e o formulário volta com a versão
 * nova — e a caixa volta a ficar por assinalar, para se aceitar o que agora se mostra.
 */

export type ConditionsAcceptanceProps = {
    segments: { text: string; href?: string }[];
    label: string;
    text_hash: string;
    versions: Record<string, string>;
};

const props = withDefaults(
    defineProps<{
        acceptance: ConditionsAcceptanceProps;
        errors?: Record<string, string | undefined>;
        tabindex?: number;
        /** No registo, diz que o que se escreveu fica; na reconfirmação não há nada escrito. */
        preservesForm?: boolean;
    }>(),
    { errors: undefined, tabindex: undefined, preservesForm: true },
);

const accepted = ref(false);

// Uma versão nova dos documentos é um texto novo: aceita-se outra vez, de olhos no que agora se mostra.
watch(
    () => props.acceptance.text_hash,
    () => {
        accepted.value = false;
    },
);

const error = computed(
    () => props.errors?.conditions_text_hash ?? props.errors?.accept_conditions,
);
</script>

<template>
    <div class="grid gap-2" data-test="conditions-acceptance">
        <input
            type="hidden"
            name="conditions_text_hash"
            :value="acceptance.text_hash"
        />
        <div class="flex items-start gap-3">
            <!-- Nativa: vai no formulário como qualquer outro campo, e o teclado e os leitores de ecrã sabem o que é. -->
            <input
                id="accept_conditions"
                v-model="accepted"
                type="checkbox"
                name="accept_conditions"
                value="1"
                :tabindex="tabindex"
                class="mt-0.5 size-5 shrink-0 cursor-pointer rounded border border-input accent-primary focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:outline-none"
                aria-required="true"
                :aria-invalid="error ? 'true' : undefined"
                aria-describedby="accept_conditions-hint accept_conditions-error"
                data-test="accept-conditions"
            />
            <label
                for="accept_conditions"
                class="cursor-pointer text-sm leading-relaxed text-foreground"
            >
                <template
                    v-for="(segment, index) in acceptance.segments"
                    :key="index"
                >
                    <a
                        v-if="segment.href"
                        :href="segment.href"
                        target="_blank"
                        rel="noopener"
                        aria-describedby="conditions-new-tab"
                        :tabindex="tabindex"
                        class="rounded font-medium underline underline-offset-4 hover:text-primary focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        :data-test="`conditions-link-${index}`"
                        >{{ segment.text }}</a
                    ><template v-else>{{ segment.text }}</template>
                </template>
            </label>
        </div>
        <span id="conditions-new-tab" class="sr-only"
            >Abre num separador novo.</span
        >
        <p
            id="accept_conditions-hint"
            class="pl-8 text-xs text-muted-foreground"
        >
            Os documentos abrem num separador novo{{
                preservesForm ? ': o que já escreveu fica aqui.' : '.'
            }}
        </p>
        <div id="accept_conditions-error" class="pl-8">
            <InputError :message="error" />
        </div>
    </div>
</template>
