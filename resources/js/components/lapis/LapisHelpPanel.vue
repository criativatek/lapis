<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Flag, Sparkles, X } from '@lucide/vue';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import LapisCharacter from '@/components/lapis/LapisCharacter.vue';
import type { LapisProps } from '@/composables/useLapisHelp';
import { index, show } from '@/routes/help';

/**
 * O painel de ajuda, SEM IA: ligações ao Centro de Ajuda, «Reportar problema» e a escolha
 * de ocultar o Lápis. Não é modal: não escurece a página nem mexe no que se está a editar.
 *
 * O assistente por IA, quando existe, é uma entrada À PARTE e identificada — nunca uma fala
 * da personagem. Sem ele não há caixa de conversa nem estados de análise.
 */
defineProps<{ lapis: LapisProps; hidden: boolean }>();
const emit = defineEmits<{ close: []; report: []; 'toggle-hidden': [] }>();

const closeButton = ref<HTMLButtonElement | null>(null);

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
        data-issue-launcher
        class="fixed inset-x-2 top-[calc(4rem+env(safe-area-inset-top))] z-40 max-h-[calc(100dvh-9rem)] overflow-y-auto rounded-xl border border-border bg-popover p-3 text-popover-foreground shadow-xl md:inset-x-auto md:top-auto md:right-4 md:bottom-4 md:max-h-[calc(100dvh-6rem)] md:w-80 print:hidden"
    >
        <div class="flex items-start gap-3">
            <LapisCharacter v-if="!hidden" :attitude="1" :height="72" context="panel" :assets="lapis.assets" />
            <div class="min-w-0 flex-1">
                <h2 id="lapis-help-title" class="text-base font-semibold">Ajuda</h2>
                <p class="text-sm text-muted-foreground">Por onde começar?</p>
            </div>
            <button
                ref="closeButton"
                type="button"
                aria-label="Fechar"
                class="inline-flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-md outline-none hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring"
                @click="emit('close')"
            >
                <X aria-hidden="true" class="size-4" />
            </button>
        </div>

        <ul v-if="lapis.articles.length > 0" class="mt-2 space-y-1" data-lapis-articles>
            <li v-for="article in lapis.articles" :key="article.id">
                <Link :href="show(article.id).url" class="block rounded-md px-2 py-2 outline-none hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring">
                    <span class="block text-sm font-medium text-primary">{{ article.title }}</span>
                    <span class="block text-xs text-muted-foreground">{{ article.summary }}</span>
                </Link>
            </li>
        </ul>

        <div class="mt-2 border-t border-border pt-2">
            <Link :href="index().url" :class="row" data-lapis-help-center>Abrir o Centro de Ajuda</Link>
            <button type="button" :class="[row, 'cursor-pointer']" data-lapis-report @click="emit('report')">
                <Flag aria-hidden="true" class="size-4" />
                Reportar problema
            </button>
        </div>

        <div v-if="lapis.assistant" class="mt-2 border-t border-border pt-2" data-lapis-assistant>
            <Link :href="index().url" :class="row">
                <Sparkles aria-hidden="true" class="size-4" />
                Assistente com IA
            </Link>
        </div>

        <div class="mt-2 border-t border-border pt-2">
            <button type="button" :class="[row, 'cursor-pointer text-muted-foreground']" data-lapis-toggle @click="emit('toggle-hidden')">
                {{ hidden ? 'Mostrar o Lápis' : 'Ocultar o Lápis' }}
            </button>
            <p class="px-2 text-xs text-muted-foreground" role="status">
                {{ hidden ? 'O Lápis está oculto neste browser. A ajuda continua em «Ajuda».' : '' }}
            </p>
        </div>
    </section>
</template>
