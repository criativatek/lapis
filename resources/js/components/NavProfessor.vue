<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuBadge,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useNavActive } from '@/composables/useNavActive';
import { navIcon } from '@/lib/navIcons';
import type { SharedNavItem, SharedNavSection } from '@/types';

const props = defineProps<{
    section: SharedNavSection;
    /**
     * Uma CONTAGEM por entrada (chave → número), só apresentação: hoje só «Acompanhamento»,
     * com os pedidos de colaboração que esperam uma ação de quem lê (E14). Nunca conteúdo.
     */
    badges?: Record<string, number>;
    /** O nome acessível de cada contagem (por omissão, «N pedidos à espera de ação sua»). */
    badgeLabels?: Record<string, string>;
    /** Para onde leva uma entrada, quando a contagem pede outro destino (só as partilhas: os convites). */
    hrefs?: Record<string, string>;
}>();

function badgeLabel(item: SharedNavItem): string {
    const count = badge(item);

    return (
        props.badgeLabels?.[item.key] ??
        (count === 1
            ? '1 pedido à espera de ação sua'
            : `${count} pedidos à espera de ação sua`)
    );
}

function badge(item: SharedNavItem): number {
    return Math.max(0, Number(props.badges?.[item.key] ?? 0));
}

const isActive = useNavActive();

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
 * UM item da barra clara. Três coisas diferentes, três desenhos diferentes:
 *  - ATUAL: fundo azul suave, filete âmbar, peso 600 e ícone azul (nunca só a cor);
 *  - interação (rato): fundo neutro quente;
 *  - foco (teclado): contorno azul de 2px (identidade.css).
 * Alturas: 32px; 28/26px em portáteis baixos, para o dia a dia caber. No toque: 44px no
 * telemóvel; a partir de 768px, 40px (32/28px em ecrãs baixos), para o menu continuar a caber.
 */
const itemClasses =
    'relative border border-transparent md:h-8 short:h-7 shorter:h-[1.5625rem] max-md:h-11 ' +
    'pointer-coarse:md:h-10! pointer-coarse:short:h-8! pointer-coarse:shorter:h-7! ' +
    'data-[active=true]:bg-sidebar-active data-[active=true]:hover:bg-sidebar-active data-[active=true]:font-semibold ' +
    'data-[active=true]:text-sidebar-active-foreground data-[active=true]:hover:text-sidebar-active-foreground ' +
    'data-[active=true]:[&>svg]:text-sidebar-active-icon data-[active=true]:pl-2.5 ' +
    'data-[active=true]:before:absolute data-[active=true]:before:inset-y-[3px] data-[active=true]:before:left-[3px] ' +
    'data-[active=true]:before:w-[3px] data-[active=true]:before:rounded-full data-[active=true]:before:bg-sidebar-mark ' +
    'group-data-[collapsible=icon]:data-[active=true]:pl-2! group-data-[collapsible=icon]:data-[active=true]:before:left-0';

/**
 * «AULAS E SUMÁRIOS» (prioridade): reconhece-se sem estar selecionada — peso 500 e o ícone
 * âmbar escuro num pequeno marcador âmbar muito suave. Sem fundo na linha, sem filete e sem
 * 600, que são só do item atual.
 */
const priorityClasses =
    'data-[active=false]:font-medium data-[active=false]:[&>svg]:size-[1.375rem]! data-[active=false]:[&>svg]:-m-[3px] ' +
    'data-[active=false]:[&>svg]:rounded-[5px] data-[active=false]:[&>svg]:bg-sidebar-priority-tile ' +
    'data-[active=false]:[&>svg]:p-[3px] data-[active=false]:[&>svg]:text-sidebar-priority-icon';
</script>

<template>
    <!-- O espaço fica ANTES de cada grupo (o título pertence ao que vem a seguir), não por
         fios: numa barra clara o espaço agrupa melhor. Recolhida em ícones, quase nada. -->
    <SidebarGroup
        class="mt-3.5 px-2 py-0 group-data-[collapsible=icon]:mt-1 first:mt-0 short:mt-2.5 shorter:mt-1.5"
    >
        <SidebarGroupLabel
            v-if="section.label"
            class="h-5 text-xs font-semibold text-sidebar-label group-data-[collapsible=icon]:h-8 shorter:h-4"
        >
            {{ section.label }}
        </SidebarGroupLabel>
        <SidebarMenu class="gap-0.5 short:gap-px shorter:gap-0">
            <SidebarMenuItem v-for="item in section.items" :key="item.key">
                <!-- Built pages link. Pages a later phase will deliver render as
                     an inert button labelled "em breve" — visible so the teacher
                     sees the full shape, but not a link to a 404. -->
                <SidebarMenuButton
                    v-if="item.href"
                    as-child
                    :is-active="isActive(item)"
                    :tooltip="hint(item)"
                    :class="[itemClasses, item.priority ? priorityClasses : '']"
                    :data-priority="item.priority ? 'true' : undefined"
                >
                    <!-- The accessible name carries the description too, so a
                         screen reader hears what the page is for without the
                         sidebar having to show it (§14). `title` covers the
                         expanded sidebar, where the tooltip does not appear. -->
                    <Link
                        :href="hrefs?.[item.key] ?? item.href"
                        :title="item.description ?? undefined"
                        :aria-label="item.description ? hint(item) : undefined"
                    >
                        <component :is="navIcon(item.icon)" />
                        <span>{{ item.label }}</span>
                        <span v-if="badge(item) > 0" class="sr-only"
                            >({{ badgeLabel(item) }})</span
                        >
                    </Link>
                </SidebarMenuButton>
                <SidebarMenuBadge
                    v-if="item.href && badge(item) > 0"
                    class="rounded-full bg-sidebar-primary text-xs font-semibold text-sidebar-primary-foreground!"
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
                    class="cursor-default opacity-55 max-md:h-11"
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
