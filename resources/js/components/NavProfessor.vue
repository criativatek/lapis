<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuBadge,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { isDemoPath } from '@/lib/demoPath';
import { sectionKeyFor } from '@/lib/expNavSection';
import { navIcon } from '@/lib/navIcons';
import type { SharedNavSection } from '@/types';

import type { SharedNavItem } from '@/types';

const props = defineProps<{
    section: SharedNavSection;
    /**
     * Uma CONTAGEM por entrada (chave → número), só apresentação: hoje só «Acompanhamento»,
     * com os pedidos de colaboração que esperam uma ação de quem lê (E14). Nunca conteúdo.
     */
    badges?: Record<string, number>;
    /** Grupo que se visita de vez em quando (configuração): cabeçalho discreto (D3). */
    setup?: boolean;
    /** Fio por cima do grupo; `strong` marca a passagem do trabalho diário para a configuração. */
    divider?: 'soft' | 'strong';
}>();

function badge(item: SharedNavItem): number {
    return Math.max(0, Number(props.badges?.[item.key] ?? 0));
}

const { isCurrentUrl, currentUrl } = useCurrentUrl();
const page = usePage();

/**
 * Whether this entry is the page being looked at.
 *
 * THE EXACT HREF IS NOT ENOUGH ANY MORE. «Turma» is one menu entry over three
 * historical routes — the class reading, the results grid and the synthesis —
 * and a teacher who followed a link into any of them should still see where
 * they are. The extra fragments come from the navigation config, so the
 * relationship between an entry and the paths it answers for is written down
 * once, next to the entry itself (§36).
 */
function isActive(item: SharedNavItem): boolean {
    // Na turma de demonstração nenhuma entrada real fica ativa (dados fictícios, não uma área real).
    if (isDemoPath(currentUrl.value)) {
        return false;
    }

    // EXPERIMENTAL: só com um seletor ligado. As páginas profundas assinalam a sua secção.
    const section = experimental() ? sectionKeyFor(currentUrl.value) : null;

    if (section !== null) {
        return item.key === section;
    }

    if (item.href && item.href.includes('?')) {
        // Uma vista do mesmo painel (`/superior?vista=anos`): é a atual com os MESMOS parâmetros,
        // seja qual for a ordem — ou numa página que a entrada declara em `match` (uma UC).
        return (
            (isCurrentUrl(item.href) &&
                sameParameters(
                    pageUrl().search,
                    new URL(item.href, 'http://localhost').search,
                )) ||
            item.match.some((fragment) => currentUrl.value.includes(fragment))
        );
    }

    if (item.href && isCurrentUrl(item.href)) {
        // O painel em `/superior` não é a atual quando se está numa das suas vistas.
        return !pageUrl().searchParams.has('vista');
    }

    return item.match.some((fragment) => currentUrl.value.includes(fragment));
}

function experimental(): boolean {
    if (typeof document === 'undefined') {
        return false;
    }

    const { expBar, visual } = document.documentElement.dataset;

    return expBar !== undefined || visual !== undefined;
}

function sameParameters(first: string, second: string): boolean {
    const normalise = (search: string) =>
        [...new URLSearchParams(search).entries()]
            // EXPERIMENTAL: os seletores escritos no endereço não mudam a vista.
            .filter(([key]) => key !== 'sidebar' && key !== 'visual')
            .map(([key, value]) => `${key}=${value}`)
            .sort()
            .join('&');

    return normalise(first) === normalise(second);
}

function pageUrl(): URL {
    return new URL(page.url, 'http://localhost');
}

/**
 * What the sidebar says about an item when there is room to say more.
 *
 * NO SECOND VISUAL LINE. A description under every label would double the
 * sidebar's height for something a teacher reads once and then never again, so
 * it travels in the tooltip and in the accessible name instead — available when
 * wanted, invisible when not (§7).
 */
function hint(item: SharedNavItem): string {
    return item.description
        ? `${item.label} — ${item.description}`
        : item.label;
}

/**
 * The quiet mark on a destination the teacher returns to all day.
 *
 * PRIORITY IS NOT SELECTION. It is a thin blue bar on the leading edge, a
 * tint, a heavier label and a blue icon (D3: more emphasis for «Aulas») — so
 * the entry is found at a glance without looking like the page being read. The active state keeps its
 * full fill, weight and amber text, and turns the bar amber too, so being there
 * always reads stronger than being important. The bar is a pseudo-element on
 * the button itself, so it survives the collapsed icon-only sidebar and the
 * mobile sheet unchanged. Blue-400 rather than blue-600: on the navy panel the
 * darker blue falls under 3:1 (WCAG 1.4.11).
 */
const priorityClasses =
    'relative bg-sidebar-accent/60 font-semibold text-sidebar-accent-foreground data-[active=false]:[&>svg]:text-blue-300 before:pointer-events-none before:absolute before:inset-y-1.5 before:left-0 before:w-[3px] before:rounded-r-full before:bg-blue-400 data-[active=true]:bg-sidebar-accent data-[active=true]:before:bg-sidebar-primary';
</script>

<template>
    <!-- Eight groups where there used to be three, so the vertical budget got
         tighter. The gap between groups comes down and the heading gets shorter
         and quieter — a heading is a signpost and must not compete with the
         links under it. Nothing was removed to buy the room (§32, §33).

         D3 (DT-10): sentence case instead of UPPERCASE (less noise); a
         hairline groups the entries; the setup groups drop the brand colour
         and sit under a stronger rule, apart from the daily work.

         THE HEADING CARRIES THE BRAND, NOT THE EMPHASIS. `--brand-amber` is
         the pencil body in the mark and the sidebar's ring and primary; reusing
         it here threads the identity down the panel for free. It is held at 80%
         so the signpost stays quieter than the links it labels — 6.5:1 on the
         navy panel, above AA and in fact clearer than the 4.1:1 grey it
         replaces. Size, weight and spacing are untouched. -->
    <SidebarGroup
        class="px-2 py-0"
        :class="{
            'border-t border-sidebar-border': divider === 'soft',
            'mt-1 border-t-2 border-sidebar-foreground/30 pt-1':
                divider === 'strong',
        }"
        :data-zone="setup ? 'setup' : 'daily'"
    >
        <SidebarGroupLabel
            v-if="section.label"
            class="h-6 text-xs font-medium"
            :class="
                setup ? 'text-sidebar-foreground/70' : 'text-(--brand-amber)/80'
            "
        >
            {{ section.label }}
        </SidebarGroupLabel>
        <SidebarMenu>
            <SidebarMenuItem v-for="item in section.items" :key="item.key">
                <!-- Built pages link. Pages a later phase will deliver render as
                     an inert button labelled "em breve" — visible so the teacher
                     sees the full shape, but not a link to a 404. -->
                <SidebarMenuButton
                    v-if="item.href"
                    as-child
                    :is-active="isActive(item)"
                    :tooltip="hint(item)"
                    :class="item.priority ? priorityClasses : undefined"
                    :data-priority="item.priority ? 'true' : undefined"
                >
                    <!-- The accessible name carries the description too, so a
                         screen reader hears what the page is for without the
                         sidebar having to show it (§14). `title` covers the
                         expanded sidebar, where the tooltip does not appear. -->
                    <Link
                        :href="item.href"
                        :title="item.description ?? undefined"
                        :aria-label="item.description ? hint(item) : undefined"
                    >
                        <component :is="navIcon(item.icon)" />
                        <span>{{ item.label }}</span>
                        <span v-if="badge(item) > 0" class="sr-only"
                            >({{
                                badge(item) === 1
                                    ? '1 pedido à espera de ação sua'
                                    : `${badge(item)} pedidos à espera de ação sua`
                            }})</span
                        >
                    </Link>
                </SidebarMenuButton>
                <SidebarMenuBadge
                    v-if="item.href && badge(item) > 0"
                    class="rounded-full bg-blue-400 text-xs font-semibold text-slate-950"
                    aria-hidden="true"
                    :data-testid="`nav-badge-${item.key}`"
                    >{{ badge(item) }}</SidebarMenuBadge
                >
                <!-- `v-if`, NOT `v-else`: the badge above sits between the two
                     buttons, so a `v-else` here would pair with the badge and
                     draw the inert copy under every link without a badge (the
                     duplicated menu of 0.238.0). -->
                <SidebarMenuButton
                    v-if="!item.href"
                    :tooltip="`${hint(item)} — em breve`"
                    class="cursor-default opacity-55"
                    aria-disabled="true"
                >
                    <component :is="navIcon(item.icon)" />
                    <span>{{ item.label }}</span>
                    <span
                        class="ml-auto rounded-full bg-muted px-1.5 py-0.5 text-xs font-medium text-muted-foreground group-data-[collapsible=icon]:hidden"
                        >em breve</span
                    >
                </SidebarMenuButton>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>
</template>
