<script setup lang="ts">
import { computed } from 'vue';
import AppBanners from '@/components/AppBanners.vue';
import AppContent from '@/components/AppContent.vue';
import AppFooter from '@/components/AppFooter.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import ClassAccessNotice from '@/components/ClassAccessNotice.vue';
import MobileNav from '@/components/MobileNav.vue';
import { Toaster } from '@/components/ui/sonner';
import { useLapisHelp } from '@/composables/useLapisHelp';
import { useWorkContextSync } from '@/composables/useWorkContextSync';
import type { BreadcrumbItem } from '@/types';

type Props = {
    breadcrumbs?: BreadcrumbItem[];
};

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});

// O contexto (escola/superior) deste separador: regista-o e corrige uma página comum.
useWorkContextSync();

// Com o «Lápis» ligado não há botão flutuante. Com figura no canto, o conteúdo ganha folga à
// direita (44 px com a da própria página) e no fim, para o canto nunca ficar por cima de nada.
// Desligado, fica tudo como sem ele.
const { active, complete, cornerVisible } = useLapisHelp();
const clearance = computed(() => {
    if (!active.value) {
        return 'h-[calc(8.5rem+env(safe-area-inset-bottom))] md:h-14';
    }

    return ['h-[calc(4.5rem+env(safe-area-inset-bottom))]', complete.value ? 'md:h-24' : 'md:h-0'].join(' ');
});
</script>

<template>
    <AppShell variant="sidebar">
        <AppSidebar />
        <AppContent variant="sidebar" class="overflow-x-hidden">
            <AppBanners />
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <ClassAccessNotice />
            <div class="flex flex-1 flex-col" :class="{ 'md:pr-6': cornerVisible }">
                <slot />
            </div>
            <AppFooter :class="{ 'md:pr-14': cornerVisible }" />
            <!-- Reserva para o que flutua por cima do fim da página, em TODAS
                 as larguras. Abaixo de `md`: a navegação inferior (56px + área
                 segura) e, por cima dela, o botão «Reportar problema»
                 (IssueReporter, montado em AppLayout: 44px + 16px de margem),
                 com folga. De `md` para cima só o botão: 36px + 16px (`h-14`),
                 o que liberta a ligação «Novidades» do rodapé. -->
            <div data-issue-reporter-clearance class="shrink-0 print:hidden" :class="clearance" aria-hidden="true" />
        </AppContent>
        <!-- Dentro do AppShell, porque «Menu» abre a sidebar pelo contexto do
             SidebarProvider; fixa ao fundo, por isso o sítio no DOM não conta. -->
        <MobileNav />
        <Toaster />
    </AppShell>
</template>
