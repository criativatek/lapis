<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/** A salvaguarda informativa da fase experimental: não deteta nem impede dados reais. */
const page = usePage();
const experiment = computed(() => page.props.higherExperiment ?? null);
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
        <p v-if="experiment.syntheticDataOnly">
            <strong>Experimental</strong> · use apenas dados fictícios.
        </p>
        <p v-if="experiment.endsOn" data-test="experiment-ending">
            A fase experimental termina a {{ experiment.endsOn }}. Os dados
            mantêm-se e pode exportá-los em Configurações › Perfil.
        </p>
    </div>
</template>
