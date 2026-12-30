<script setup lang="ts">
import { ChevronDown, Settings2 } from '@lucide/vue';
import { useId } from 'vue';
import NavProfessor from '@/components/NavProfessor.vue';
import type { SharedNavSection } from '@/types';

/** «Configuração e ajuda»: os grupos que se visitam de vez em quando, a um toque. */
defineProps<{
    sections: SharedNavSection[];
    badges?: Record<string, number>;
    badgeLabels?: Record<string, string>;
    hrefs?: Record<string, string>;
    /** No rodapé a lista tem altura própria e desloca-se sozinha. */
    scrolls?: boolean;
}>();

const open = defineModel<boolean>('open', { required: true });
const panel = useId();
</script>

<template>
    <div class="flex min-h-0 flex-col">
        <button
            type="button"
            class="flex min-h-8 w-full shrink-0 items-center gap-2 rounded-md px-2 text-left text-sm text-sidebar-foreground hover:bg-sidebar-accent hover:text-sidebar-accent-foreground max-md:min-h-11 pointer-coarse:min-h-11! shorter:min-h-7"
            :aria-expanded="open"
            :aria-controls="panel"
            data-testid="nav-setup-toggle"
            @click="open = !open"
        >
            <Settings2 class="size-4 shrink-0" aria-hidden="true" />
            <span class="min-w-0 flex-1 truncate">Configuração e ajuda</span>
            <ChevronDown
                class="size-4 shrink-0 transition-transform"
                :class="open ? 'rotate-180' : ''"
                aria-hidden="true"
            />
        </button>
        <div
            v-show="open"
            :id="panel"
            class="-mx-2 pt-1"
            :class="
                scrolls
                    ? 'max-h-[42svh] overflow-y-auto overscroll-contain'
                    : ''
            "
        >
            <NavProfessor
                v-for="(section, index) in sections"
                :key="index"
                :section="section"
                :badges="badges"
                :badge-labels="badgeLabels"
                :hrefs="hrefs"
            />
        </div>
    </div>
</template>
