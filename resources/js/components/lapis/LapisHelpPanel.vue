<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { BookOpen, Flag, Search, Sparkles, X } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import LapisCharacter from '@/components/lapis/LapisCharacter.vue';
import LapisPresenceChoice from '@/components/lapis/LapisPresenceChoice.vue';
import type { LapisProps } from '@/composables/useLapisHelp';
import type { Attitude } from '@/lib/lapis/assets';
import { index, search, show } from '@/routes/help';

/**
 * O painel de ajuda. Tudo o que está em cima funciona SEM IA: artigos da página, pesquisa no
 * Centro de Ajuda e «Reportar problema». Não é modal: não mexe no que se está a editar.
 *
 * O assistente por IA, quando existe, é um bloco À PARTE, identificado e sem a figura ao
 * lado — o Lápis não é a cara da IA.
 */
const props = defineProps<{ lapis: LapisProps; hidden: boolean }>();
const emit = defineEmits<{ close: []; report: [] }>();

const closeButton = ref<HTMLButtonElement | null>(null);
const query = ref('');
const listening = ref(false);
/** 03 só com uma entrada de pedido em uso; 05 quando há um passo a indicar; senão 01. */
const attitude = computed<Attitude>(() => (listening.value ? 3 : props.lapis.articles.length > 0 ? 5 : 1));

function searchHelp(): void {
    router.get(search().url, { q: query.value });
}

function onKeydown(event: KeyboardEvent): void {
    if (event.key === 'Escape' && !event.defaultPrevented) {
        event.preventDefault();
        emit('close');
    }
}

onMounted(() => {
    document.addEventListener('keydown', onKeydown);
    closeButton.value?.focus();
});
onBeforeUnmount(() => document.removeEventListener('keydown', onKeydown));

const row = 'flex min-h-11 w-full items-center gap-2 rounded-md px-2 text-left text-sm font-medium outline-none hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring';
</script>

<template>
    <section
        role="dialog"
        aria-modal="false"
        aria-labelledby="lapis-help-title"
        data-lapis-panel
        data-lapis-overlay
        class="fixed inset-x-2 top-[calc(4rem+env(safe-area-inset-top))] z-40 max-h-[calc(100dvh-9rem)] overflow-y-auto rounded-xl border border-border bg-popover p-3 text-popover-foreground shadow-xl md:inset-x-auto md:top-auto md:right-4 md:bottom-4 md:max-h-[calc(100dvh-6rem)] md:w-84 print:hidden"
    >
        <div class="flex items-center gap-3">
            <LapisCharacter v-if="!hidden" :attitude="attitude" :height="64" context="panel" :assets="lapis.assets" :base="lapis.base" />
            <div class="min-w-0 flex-1">
                <h2 id="lapis-help-title" class="text-base font-semibold">Ajuda</h2>
                <p class="text-sm text-muted-foreground">Por onde começar?</p>
            </div>
            <button
                ref="closeButton"
                type="button"
                aria-label="Fechar"
                class="inline-flex size-11 shrink-0 cursor-pointer items-center justify-center self-start rounded-md outline-none hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring"
                @click="emit('close')"
            >
                <X aria-hidden="true" class="size-4" />
            </button>
        </div>

        <form class="mt-2 flex gap-2" role="search" @submit.prevent="searchHelp">
            <label for="lapis-help-search" class="sr-only">Pesquisar no Centro de Ajuda</label>
            <input
                id="lapis-help-search"
                v-model="query"
                type="search"
                placeholder="Pesquisar na ajuda"
                class="min-h-11 min-w-0 flex-1 rounded-md border border-input bg-transparent px-3 text-sm outline-none focus-visible:ring-3 focus-visible:ring-ring"
                @focus="listening = true"
                @blur="listening = false"
            />
            <button type="submit" aria-label="Pesquisar" class="inline-flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-md border border-input outline-none hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring">
                <Search aria-hidden="true" class="size-4" />
            </button>
        </form>

        <ul v-if="lapis.articles.length > 0" class="mt-2 space-y-1" aria-label="Ajuda desta página" data-lapis-articles>
            <li v-for="article in lapis.articles" :key="article.id">
                <Link :href="show(article.id).url" class="block rounded-md px-2 py-2 outline-none hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring">
                    <span class="block text-sm font-medium text-primary">{{ article.title }}</span>
                    <span class="block text-xs text-muted-foreground">{{ article.summary }}</span>
                </Link>
            </li>
        </ul>

        <div class="mt-2 border-t border-border pt-2">
            <Link :href="index().url" :class="row" data-lapis-help-center>
                <BookOpen aria-hidden="true" class="size-4" />
                Abrir o Centro de Ajuda
            </Link>
            <button type="button" :class="[row, 'cursor-pointer']" data-lapis-report @click="emit('report')">
                <Flag aria-hidden="true" class="size-4" />
                Reportar problema
            </button>
        </div>

        <div v-if="lapis.assistant" class="mt-2 rounded-lg border border-border p-2" data-lapis-assistant>
            <Link :href="index().url" :class="row">
                <Sparkles aria-hidden="true" class="size-4" />
                Assistente com IA
            </Link>
            <p class="px-2 text-xs text-muted-foreground">É um serviço de inteligência artificial, à parte do Lápis.</p>
        </div>

        <LapisPresenceChoice class="mt-2 border-t border-border pt-2" />
    </section>
</template>
