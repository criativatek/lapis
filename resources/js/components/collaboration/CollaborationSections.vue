<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * Os separadores da entrada «Colaboração»: os PEDIDOS, os COLEGAS (convites, relações, bloqueios —
 * só com a colaboração direta entre contas pessoais, numa conta pessoal; decide o servidor) e os
 * MATERIAIS partilhados entre contas (só com essa funcionalidade ligada: o servidor manda então a
 * contagem das partilhas à espera de resposta, `materials`). Sem nada disto, não aparece.
 */
const props = withDefaults(
    defineProps<{
        current: 'requests' | 'colleagues' | 'materials';
        colleagues?: boolean;
        materials?: number | null;
    }>(),
    { colleagues: true, materials: null },
);

const materialsAwaiting = computed<number | null>(() => props.materials);

const sections = computed(() => [
    {
        key: 'requests',
        label: 'Pedidos',
        href: '/colaboracao/pedidos',
        badge: 0,
    },
    ...(props.colleagues
        ? [
              {
                  key: 'colleagues',
                  label: 'Colegas',
                  href: '/colaboracao/colegas',
                  badge: 0,
              },
          ]
        : []),
    ...(materialsAwaiting.value !== null
        ? [
              {
                  key: 'materials',
                  label: 'Materiais',
                  href: '/colaboracao/materiais',
                  badge: materialsAwaiting.value,
              },
          ]
        : []),
]);
</script>

<template>
    <nav
        aria-label="Colaboração"
        class="flex gap-1 rounded-lg bg-muted p-1"
        data-testid="collaboration-sections"
    >
        <Link
            v-for="section in sections"
            :key="section.key"
            :href="section.href"
            :aria-current="section.key === current ? 'page' : undefined"
            class="inline-flex min-h-11 flex-1 items-center justify-center gap-1.5 rounded-md px-3 text-sm font-medium"
            :class="
                section.key === current
                    ? 'bg-background text-foreground shadow-sm'
                    : 'text-muted-foreground hover:text-foreground'
            "
        >
            {{ section.label }}
            <span
                v-if="section.badge > 0"
                class="rounded-full bg-blue-600 px-1.5 text-xs leading-5 text-white"
                :aria-label="`${section.badge} à espera de resposta`"
                data-testid="collaboration-sections-badge"
                >{{ section.badge }}</span
            >
        </Link>
    </nav>
</template>
