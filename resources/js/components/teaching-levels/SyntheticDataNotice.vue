<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/** A salvaguarda informativa da fase experimental: não deteta nem impede dados reais. */
const page = usePage();
const shown = computed(
    () => page.props.teachingLevels?.syntheticDataOnly === true,
);
</script>

<template>
    <p
        v-if="shown"
        role="note"
        class="rounded-lg border border-amber-500/50 bg-amber-500/10 px-3 py-2 text-sm"
        data-test="synthetic-data-notice"
    >
        <strong>Experimental</strong> · use apenas dados fictícios.
    </p>
</template>
