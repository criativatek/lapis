<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import { computed, onMounted, ref, watch } from 'vue';
import AppLogo from '@/components/AppLogo.vue';
import NavProfessor from '@/components/NavProfessor.vue';
import NavUser from '@/components/NavUser.vue';
import ContextSwitcher from '@/components/teaching-levels/ContextSwitcher.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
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
// D3: só o desenho. A ordem, os nomes e os destinos são os que o servidor manda.
const firstSetupIndex = computed(() =>
    nav.value.sections.findIndex(isSetupSection),
);
function dividerFor(index: number): 'soft' | 'strong' | undefined {
    if (index === 0) {
        return undefined;
    }

    return index === firstSetupIndex.value ? 'strong' : 'soft';
}
/*
 * EXPERIMENTAL (barra F): em janelas baixas, «Configuração» e «Ajuda» recolhem-se num só botão
 * fixo no rodapé (design-experimental.css); a navegação do dia a dia fica sempre visível.
 */
const barF = ref(false);
const setupOpen = ref(false);
const hasSetup = computed(() => firstSetupIndex.value !== -1);

onMounted(() => {
    barF.value = document.documentElement.dataset.expBar === 'f';
});
watch(
    () => page.url,
    () => (setupOpen.value = false),
);

const footerSection = computed(() => ({
    label: null,
    items: nav.value.footer,
}));
// Só uma CONTAGEM por entrada (E14: os pedidos de colaboração à espera de uma ação de quem
// lê), na entrada «Colaboração» desde a 0.242.0. A chave só vem do servidor com essa
// capacidade; sem ela, nada muda.
const badges = computed<Record<string, number>>(() => ({
    // + a colaboração direta entre contas pessoais (só com a chave ligada; senão, a chave não vem).
    collaboration:
        Number(page.props.collaborationRequestsAwaiting ?? 0) +
        Number(page.props.personalCollaborationAwaiting ?? 0),
}));
</script>

<template>
    <Sidebar collapsible="icon" variant="inset">
        <SidebarHeader>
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
                        class="px-2 pt-1 text-xs font-semibold tracking-wide text-(--brand-amber)/80 group-data-[collapsible=icon]:hidden"
                        data-testid="regime-tag"
                    >
                        <span class="exp-caps">ENSINO SUPERIOR</span>
                        <span class="exp-sentence">Ensino Superior</span>
                    </p>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <!-- gap-1 rather than the default gap-2: eight headings cost real
             height, and the space between groups is the cheapest place to find
             it without shrinking a touch target (§33). -->
        <SidebarContent
            class="gap-1"
            :data-exp-setup="barF && setupOpen ? 'open' : undefined"
        >
            <NavProfessor
                v-for="(section, index) in nav.sections"
                :key="index"
                :section="section"
                :badges="badges"
                :setup="isSetupSection(section)"
                :divider="dividerFor(index)"
            />
        </SidebarContent>

        <SidebarFooter>
            <button
                v-if="barF && hasSetup"
                type="button"
                class="exp-setup-toggle"
                :aria-expanded="setupOpen"
                @click="setupOpen = !setupOpen"
            >
                Configuração e ajuda
                <ChevronDown class="size-4" aria-hidden="true" />
            </button>
            <NavProfessor
                v-if="footerSection.items.length"
                :section="footerSection"
            />
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
