<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { useSupportSession } from '@/composables/useSupportSession';

/** A salvaguarda da fase experimental: informa; quem impede a escrita sem aceitação é o servidor. */
const page = usePage();
const experiment = computed(() => page.props.higherExperiment ?? null);
// Em acesso técnico a Segurança é recusada: diz-se que só se consulta, sem ligação para lá.
const { supportSession, readOnlySentence } = useSupportSession();
</script>

<template>
    <div
        v-if="experiment"
        role="note"
        class="rounded-lg border border-amber-500/50 bg-amber-500/10 px-3 py-2 text-sm"
        data-test="synthetic-data-notice"
    >
        <p v-if="experiment.ended" data-test="experiment-ended">
            A fase experimental terminou. Pode consultar e exportar o que fez;
            não é possível alterar.
        </p>
        <p v-if="experiment.concludingUntil" data-test="experiment-concluding">
            O acesso terminou. No período de conclusão, até
            {{ experiment.concludingUntil }}, pode consultar, terminar o
            trabalho em curso e exportar; não é possível criar anos letivos,
            unidades curriculares, estudantes nem grelhas. Depois, os dados
            mantêm-se para consulta e exportação.
        </p>
        <p v-if="experiment.syntheticDataOnly">
            <strong>Experimental</strong> · por agora, use apenas dados
            fictícios.
        </p>
        <p
            v-else-if="
                !experiment.ended &&
                !experiment.endsOn &&
                !experiment.concludingUntil
            "
        >
            <strong>Experimental</strong
            >{{
                experiment.experimentalUntil
                    ? ` até ${experiment.experimentalUntil}.`
                    : '.'
            }}
        </p>
        <p v-if="experiment.conditionsPending" data-test="conditions-pending">
            Para alterar dados é preciso aceitar as condições; consultar e
            exportar continua disponível.
            <a
                target="_blank"
                rel="noopener"
                href="/superior/condicoes"
                class="inline-flex min-h-11 items-center font-medium underline sm:min-h-0"
                >Ler e aceitar</a
            >
        </p>
        <p
            v-if="experiment.twoFactorRequired && supportSession"
            data-test="two-factor-required"
        >
            {{ readOnlySentence }}
        </p>
        <p
            v-else-if="experiment.twoFactorRequired"
            data-test="two-factor-required"
        >
            Para alterar dados,
            <a
                target="_blank"
                rel="noopener"
                href="/settings/security"
                class="inline-flex min-h-11 items-center font-medium underline sm:min-h-0"
                >ative a autenticação em dois passos</a
            >.
        </p>
        <p v-if="!experiment.conditionsPending && !experiment.ended">
            <a
                target="_blank"
                rel="noopener"
                href="/superior/condicoes"
                class="inline-flex min-h-11 items-center underline sm:min-h-0"
                data-test="read-conditions"
                >Ver as condições</a
            >
        </p>
        <p v-if="experiment.endsOn" data-test="experiment-ending">
            A fase experimental termina a {{ experiment.endsOn }}.
            <template v-if="experiment.conclusionEndsOn">
                Depois há um período de conclusão do trabalho em curso, até
                {{ experiment.conclusionEndsOn }}.
            </template>
            Os dados mantêm-se e pode exportá-los em Configurações › Perfil.
        </p>
    </div>
</template>
