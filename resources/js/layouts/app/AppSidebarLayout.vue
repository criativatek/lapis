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

// Com o «Lápis» (experimental) no canto, o conteúdo cede-lhe uma calha à direita (44 px,
// a área do botão): assim o acesso nunca fica por cima de texto nem de ações.
const { lapis, hidden, corner } = useLapisHelp();
// A calha tem a largura do botão: 48 px chegam até 72 px de figura; a de 96 pede 64 px.
const gutter = computed(() => {
    if (!lapis.value?.corner || hidden.value || corner.value.position === 'topo') {
        return '';
    }

    return corner.value.height > 72 ? 'md:pr-16' : 'md:pr-12';
});
</script>

<template>
    <AppShell variant="sidebar">
        <AppSidebar />
        <AppContent variant="sidebar" class="overflow-x-hidden">
            <AppBanners />
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <ClassAccessNotice />
            <div class="flex flex-1 flex-col" :class="gutter">
                <slot />
            </div>
            <AppFooter :class="gutter" />
            <!-- Reserva para o que flutua por cima do fim da página, em TODAS
                 as larguras. Abaixo de `md`: a navegação inferior (56px + área
                 segura) e, por cima dela, o botão «Reportar problema»
                 (IssueReporter, montado em AppLayout: 44px + 16px de margem),
                 com folga. De `md` para cima só o botão: 36px + 16px (`h-14`),
                 o que liberta a ligação «Novidades» do rodapé. -->
            <div data-issue-reporter-clearance class="h-[calc(8.5rem+env(safe-area-inset-bottom))] shrink-0 md:h-14 print:hidden" aria-hidden="true" />
        </AppContent>
        <!-- Dentro do AppShell, porque «Menu» abre a sidebar pelo contexto do
             SidebarProvider; fixa ao fundo, por isso o sítio no DOM não conta. -->
        <MobileNav />
        <Toaster />
    </AppShell>
</template>
