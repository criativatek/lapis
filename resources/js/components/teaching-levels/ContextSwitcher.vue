<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { School, University } from '@lucide/vue';
import { computed } from 'vue';

/**
 * «Escola | Ensino Superior», no topo da barra lateral, para quem leciona nos dois. Muda por
 * uma visita normal do Inertia, por isso as guardas de trabalho por guardar perguntam antes.
 * O contexto em uso diz-se por extenso e com `aria-current`, não só pela cor.
 */
const props = defineProps<{ active: 'school' | 'higher' }>();

const options = computed(
    () =>
        [
            { value: 'school', label: 'Escola', icon: School },
            { value: 'higher', label: 'Ensino Superior', icon: University },
        ] as const,
);

function go(value: 'school' | 'higher'): void {
    if (value === props.active) {
        return;
    }

    if (value === 'higher') {
        router.visit('/superior');
    } else {
        router.post('/academic-years/contexto/escola');
    }
}
</script>

<template>
    <nav
        aria-label="Nível de ensino"
        class="flex gap-1 rounded-lg border border-sidebar-border p-1 group-data-[collapsible=icon]:flex-col group-data-[collapsible=icon]:border-0 group-data-[collapsible=icon]:p-0"
        data-test="context-switcher"
    >
        <button
            v-for="option in options"
            :key="option.value"
            type="button"
            class="flex min-h-11 items-center justify-center gap-1.5 rounded-md px-1.5 text-xs font-semibold text-sidebar-foreground/80 outline-none group-data-[collapsible=icon]:size-8 group-data-[collapsible=icon]:min-h-8 group-data-[collapsible=icon]:p-0 hover:bg-sidebar-accent hover:text-sidebar-accent-foreground focus-visible:ring-2 focus-visible:ring-sidebar-ring aria-[current=true]:bg-sidebar-accent aria-[current=true]:text-sidebar-accent-foreground aria-[current=true]:ring-1 aria-[current=true]:ring-sidebar-ring"
            :class="option.value === 'higher' ? 'flex-[1.6]' : 'flex-1'"
            :aria-current="props.active === option.value ? 'true' : undefined"
            :title="option.label"
            :data-test="`context-${option.value}`"
            @click="go(option.value)"
        >
            <component
                :is="option.icon"
                class="hidden size-4 shrink-0 group-data-[collapsible=icon]:block"
                aria-hidden="true"
            />
            <span
                class="whitespace-nowrap group-data-[collapsible=icon]:sr-only"
                >{{ option.label }}</span
            >
        </button>
    </nav>
</template>
