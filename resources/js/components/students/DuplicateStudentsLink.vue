<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * A ligação discreta para «Possíveis alunos duplicados» (§10.25). Só aparece a quem pode unir
 * (`canMerge`); a contagem chega numa prop diferida, por isso pode ainda não existir.
 */
const props = defineProps<{
    canMerge: boolean;
    duplicates?: { count: number; truncated: boolean } | null;
}>();

const label = computed(() => {
    const count = props.duplicates?.count ?? 0;

    if (count === 0) {
        return 'Possíveis alunos duplicados';
    }

    const total = props.duplicates?.truncated ? `${count}+` : String(count);

    return `Possíveis alunos duplicados (${total})`;
});
</script>

<template>
    <p v-if="canMerge" class="text-sm" data-testid="duplicates-link">
        <Link
            href="/alunos-duplicados"
            class="inline-flex min-h-11 items-center text-muted-foreground underline underline-offset-4 hover:text-foreground"
        >
            {{ label }}
        </Link>
    </p>
</template>
