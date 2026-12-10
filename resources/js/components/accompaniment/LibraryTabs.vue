<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * As secções da «Biblioteca» do Acompanhamento (E13, EE17; §10.23): UMA biblioteca pedagógica
 * pessoal, não duas — os recursos e estratégias, os partilhados na escola (só numa instituição) e
 * as etiquetas do diário. Os mesmos padrões de favoritos e pesquisa nas três.
 *
 * Alvos de 44 px; em ecrãs estreitos passam à linha seguinte.
 */
type Section = 'resources' | 'shared' | 'tags';

const props = defineProps<{
    current: Section;
    /** Numa conta pessoal não há «Partilhados na escola». */
    institution: boolean;
}>();

const sections = computed(() => {
    const list: { key: Section; label: string; href: string }[] = [
        { key: 'resources', label: 'Recursos e estratégias', href: '/acompanhamento/biblioteca' },
    ];

    if (props.institution) {
        list.push({ key: 'shared', label: 'Partilhados na escola', href: '/acompanhamento/biblioteca/escola' });
    }

    list.push({ key: 'tags', label: 'Etiquetas do diário', href: '/acompanhamento/etiquetas' });

    return list;
});
</script>

<template>
    <nav aria-label="Biblioteca" class="mb-4">
        <ul class="flex flex-wrap gap-2" data-testid="library-tabs">
            <li v-for="section in sections" :key="section.key">
                <Link
                    :href="section.href"
                    :aria-current="section.key === current ? 'page' : undefined"
                    class="inline-flex min-h-11 items-center rounded-full border px-4 text-sm font-medium"
                    :class="section.key === current ? 'border-primary bg-primary/10 text-foreground' : 'border-border text-muted-foreground hover:text-foreground'"
                >
                    {{ section.label }}
                </Link>
            </li>
        </ul>
    </nav>
</template>
