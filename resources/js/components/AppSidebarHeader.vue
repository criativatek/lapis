<script setup lang="ts">
import ContextBar from '@/components/ContextBar.vue';
import HeaderActions from '@/components/HeaderActions.vue';
import LapisHeaderHelp from '@/components/lapis/LapisHeaderHelp.vue';
import { Separator } from '@/components/ui/separator';
import { SidebarTrigger } from '@/components/ui/sidebar';
import { useLapisHelp } from '@/composables/useLapisHelp';
import type { BreadcrumbItem } from '@/types';

// Declared so it is consumed rather than falling through onto <header>. The
// shell identifies location through the context bar, not breadcrumbs, matching
// the reference layout — pages may still pass them for future use.
withDefaults(
    defineProps<{
        breadcrumbs?: BreadcrumbItem[];
    }>(),
    { breadcrumbs: () => [] },
);

// Com o «Lápis» ligado há «Ajuda» e «Reportar problema» na barra: em telemóvel o ano
// e a turma passam para uma segunda linha, em vez de ficarem por baixo dos botões.
const { active } = useLapisHelp();
</script>

<template>
    <!-- 56px: a barra diz o contexto (ano letivo, turma) e dá três atalhos —
         pesquisa nos sumários, suporte, conta. No telemóvel o gatilho da
         sidebar e os atalhos têm 44px; de `md` para cima encolhem. -->
    <header
        class="flex h-14 shrink-0 items-center gap-2 border-b border-border px-3 transition-[width,height] ease-linear sm:px-4"
        :class="{ 'max-sm:h-auto max-sm:flex-wrap max-sm:gap-x-0.5 max-sm:py-1': active }"
        data-app-header
    >
        <!-- No telemóvel o «Menu» da navegação inferior é o único acesso: um só. -->
        <SidebarTrigger class="-ml-1 h-11 w-11 max-md:hidden md:h-7 md:w-7" />
        <Separator orientation="vertical" class="mr-1 hidden h-6 md:block" />
        <ContextBar :class="{ 'max-sm:order-last max-sm:basis-full max-sm:pb-1': active }" />
        <!-- Só com o «Lápis» ligado no servidor. -->
        <LapisHeaderHelp />
        <HeaderActions />
    </header>
</template>
