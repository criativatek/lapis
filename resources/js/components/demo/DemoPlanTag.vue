<script setup lang="ts">
import { computed } from 'vue';
import { planTag } from '@/lib/demo';
import type { DemoPlans } from '@/lib/demo';

/**
 * Uma etiqueta discreta com o plano de uma funcionalidade («Pro»), lida das
 * entitlements no gerador — nunca texto fixo. As funcionalidades do primeiro
 * plano não levam etiqueta. Não bloqueia nada: na turma fictícia, tudo se
 * experimenta.
 */
const props = defineProps<{
    plans: DemoPlans;
    feature: string;
}>();

const plan = computed(() => planTag(props.plans, props.feature));
</script>

<template>
    <span
        v-if="plan"
        class="ml-1 inline-flex items-center rounded border border-border bg-background px-1.5 py-0.5 align-middle text-xs font-medium text-muted-foreground"
        :data-testid="`demo-plan-${feature}`"
    >
        <span class="sr-only">Funcionalidade do plano </span>{{ plan }}
    </span>
</template>
