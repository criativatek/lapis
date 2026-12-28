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

// Com o «Lápis» ativo há «Ajuda» na barra. Desde a 0.335.10 («Discreta» por defeito) isso é
// quase toda a gente: no telemóvel «Ajuda» é só o ícone e a barra fica numa linha, com a mesma
// altura de sempre. Só se o ano e a turma não couberem (nomes longos) a barra cresce e os
// botões passam para baixo, em vez de se sobreporem.
const { active } = useLapisHelp();
</script>

<template>
    <!-- 56px: a barra diz o contexto (ano letivo, turma) e dá três atalhos —
         pesquisa nos sumários, suporte, conta. No telemóvel o gatilho da
         sidebar e os atalhos têm 44px; de `md` para cima encolhem. -->
    <header
        class="flex h-14 shrink-0 items-center gap-2 border-b border-border px-3 transition-[width,height] ease-linear sm:px-4"
        :class="{
            'max-sm:h-auto max-sm:min-h-14 max-sm:flex-wrap max-sm:gap-x-0.5':
                active,
        }"
        data-app-header
    >
        <!-- No telemóvel o «Menu» da navegação inferior é o único acesso: um só. -->
        <SidebarTrigger class="-ml-1 h-11 w-11 max-md:hidden md:h-7 md:w-7" />
        <Separator orientation="vertical" class="mr-1 hidden h-6 md:block" />
        <ContextBar />
        <!-- «Ajuda» (só com o «Lápis» ativo) e os atalhos juntos à direita: um só `ml-auto`, para
             o espaço livre não se repartir e deixar «Ajuda» a meio da barra. -->
        <div class="ml-auto flex shrink-0 items-center gap-0.5 md:gap-1">
            <LapisHeaderHelp />
            <HeaderActions />
        </div>
    </header>
</template>
