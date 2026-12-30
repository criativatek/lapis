<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { useMediaQuery } from '@vueuse/core';
import { computed, nextTick, ref, watch } from 'vue';
import AppLogo from '@/components/AppLogo.vue';
import NavProfessor from '@/components/NavProfessor.vue';
import NavUser from '@/components/NavUser.vue';
import SidebarSetup from '@/components/SidebarSetup.vue';
import ContextSwitcher from '@/components/teaching-levels/ContextSwitcher.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { useNavActive } from '@/composables/useNavActive';
import { collaborationAwaiting } from '@/lib/collaborationAwaiting';
import { isSetupSection } from '@/lib/navZones';
import { dashboard } from '@/routes';

// The menu is built and entitlement-filtered on the server (NavigationBuilder)
// and shared via Inertia, so the sidebar only renders what this organization
// is allowed to see. A footer section (Configurações) is styled like any other.
const page = usePage();
// Com o alternador à vista, a entrada «Ensino Superior» do menu da escola diria o mesmo duas
// vezes: sai só nesse caso.
const nav = computed(() => {
    const shared = page.props.nav;

    if (!page.props.teachingLevels?.switcher) {
        return shared;
    }

    return {
        ...shared,
        sections: shared.sections.map((section) => ({
            ...section,
            items: section.items.filter(
                (item) => item.key !== 'higher-education',
            ),
        })),
    };
});
// O contexto do ensino superior (D10): identidade própria nas páginas do superior e nas comuns
// abertas a partir dele (decisão de 23/12, ver HigherEducationContext). Para quem não tem a capacidade, a chave nem existe e o cabeçalho é o de sempre.
const higherEducation = computed(
    () => page.props.higherEducation?.active === true,
);
// D3: só o desenho. A ordem, os nomes e os destinos são os que o servidor manda; os grupos
// de configuração e ajuda juntam-se no rodapé, recolhidos, para o dia a dia caber à vista.
const dailySections = computed(() =>
    nav.value.sections.filter((section) => !isSetupSection(section)),
);
const setupSections = computed(() => nav.value.sections.filter(isSetupSection));

const isActive = useNavActive();
const setupHasCurrent = computed(() =>
    setupSections.value.some((section) => section.items.some(isActive)),
);
// Abre sozinho quando a página atual está lá dentro («onde estou» nunca fica escondido);
// o toque do professor manda até à página seguinte.
const setupChoice = ref<boolean | null>(null);
const setupOpen = computed({
    get: () => setupChoice.value ?? setupHasCurrent.value,
    set: (open: boolean) => (setupChoice.value = open),
});
watch(
    () => page.url,
    () => (setupChoice.value = null),
);

const { state, isMobile } = useSidebar();
// Recolhida em ícones não há rodapé para abrir: as entradas ficam todas à vista.
const iconRail = computed(() => state.value === 'collapsed' && !isMobile.value);
// Num ecrã muito baixo (telemóvel deitado) um rodapé fixo comia a lista: vai no fim dela.
const shortViewport = useMediaQuery('(max-height: 599px)');
const setupInFooter = computed(() => !iconRail.value && !shortViewport.value);

const inlineSetup = ref<HTMLElement | null>(null);
watch(setupChoice, async (open) => {
    if (open && !setupInFooter.value) {
        await nextTick();
        inlineSetup.value?.scrollIntoView?.({ block: 'start' });
    }
});

const footerSection = computed(() => ({
    label: null,
    items: nav.value.footer,
}));
// Só uma CONTAGEM por entrada (E14: os pedidos de colaboração à espera de uma ação de quem
// lê), na entrada «Colaboração» desde a 0.242.0. A chave só vem do servidor com essa
// capacidade; sem ela, nada muda.
// + a colaboração direta entre contas pessoais e as partilhas de materiais (só com as chaves ligadas;
// senão, as chaves não vêm). Só partilhas: a entrada leva aos convites e diz «partilha».
const awaiting = computed(() =>
    collaborationAwaiting(
        Number(page.props.collaborationRequestsAwaiting ?? 0) +
            Number(page.props.personalCollaborationAwaiting ?? 0),
        Number(page.props.materialSharesAwaiting ?? 0),
    ),
);
const badges = computed<Record<string, number>>(() => ({
    collaboration: awaiting.value.count,
}));
const badgeLabels = computed((): Record<string, string> => {
    const label = awaiting.value.label;

    return label === null ? {} : { collaboration: label };
});
const hrefs = computed((): Record<string, string> => {
    const href = awaiting.value.href;

    return href === null ? {} : { collaboration: href };
});
</script>

<template>
    <!-- Barra clara integrada: sem moldura à volta do conteúdo, só o fio à direita. -->
    <Sidebar collapsible="icon" class="border-sidebar-border">
        <SidebarHeader class="shorter:py-1">
            <SidebarMenu>
                <SidebarMenuItem>
                    <!-- h-auto: the slogan wraps onto two lines, so the
                         header grows past the fixed 3rem of size="lg"
                         instead of overflowing it. Collapsed to icons the
                         button is size-8 and the text stays hidden. -->
                    <SidebarMenuButton
                        size="lg"
                        class="h-auto min-h-12"
                        as-child
                    >
                        <Link
                            :href="
                                higherEducation
                                    ? page.props.higherEducation!.href
                                    : dashboard()
                            "
                            :aria-label="
                                higherEducation
                                    ? 'Lapispro — Ensino Superior'
                                    : undefined
                            "
                        >
                            <AppLogo variant="sidebar" />
                        </Link>
                    </SidebarMenuButton>
                    <ContextSwitcher
                        v-if="page.props.teachingLevels?.switcher"
                        class="mt-2"
                        :active="higherEducation ? 'higher' : 'school'"
                    />
                    <p
                        v-else-if="higherEducation"
                        class="px-2 pt-1 text-xs font-semibold text-sidebar-label group-data-[collapsible=icon]:hidden"
                        data-testid="regime-tag"
                    >
                        Ensino Superior
                    </p>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent class="sidebar-scroll-hint gap-0 pb-2">
            <NavProfessor
                v-for="(section, index) in dailySections"
                :key="index"
                :section="section"
                :badges="badges"
                :badge-labels="badgeLabels"
                :hrefs="hrefs"
            />
            <template v-if="iconRail">
                <NavProfessor
                    v-for="(section, index) in setupSections"
                    :key="`setup-${index}`"
                    :section="section"
                    :badges="badges"
                    :badge-labels="badgeLabels"
                    :hrefs="hrefs"
                />
            </template>
            <div
                v-else-if="!setupInFooter && setupSections.length"
                ref="inlineSetup"
                class="mt-3 border-t border-sidebar-border px-2 pt-2"
            >
                <SidebarSetup
                    v-model:open="setupOpen"
                    :sections="setupSections"
                    :badges="badges"
                    :badge-labels="badgeLabels"
                    :hrefs="hrefs"
                />
            </div>
        </SidebarContent>

        <SidebarFooter
            class="border-t border-sidebar-border shorter:gap-0 shorter:p-1"
        >
            <NavProfessor
                v-if="footerSection.items.length"
                :section="footerSection"
            />
            <SidebarSetup
                v-if="setupInFooter && setupSections.length"
                v-model:open="setupOpen"
                :sections="setupSections"
                :badges="badges"
                scrolls
            />
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
