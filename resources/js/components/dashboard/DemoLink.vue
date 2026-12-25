<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import { useDemoEntry } from '@/composables/useDemoEntry';
import type { EntryReadiness } from '@/lib/demoEntry';
import { DEMO_ENTRY_HREF, demoAvailable, demoEntryKey, isNewAccount } from '@/lib/demoEntry';

/**
 * A LIGAÇÃO DISCRETA à turma de demonstração, na linha de ligações do fim do
 * Painel. É assim que uma conta que já trabalha a encontra (nada imposto) e é
 * por aqui que quem saiu volta («retomar»). Pode ocultar-se e voltar a
 * mostrar-se, como «Mostrar primeiros passos». Enquanto os percursos de
 * entrada estão no topo, não se repete aqui.
 */
const props = defineProps<{
    readiness: EntryReadiness;
}>();

const page = usePage();
const storageKey = computed(() => demoEntryKey(page.props.auth.user?.id, page.props.auth.organization?.ulid));
const preference = useDemoEntry(storageKey);

const available = computed(() => demoAvailable(page.props.demoClassEnabled, page.props.modules, page.props.higherEducation));
// Os percursos estão à vista no topo: lá já há «Experimentar com uma turma de exemplo».
const entryPathsShown = computed(() => isNewAccount(props.readiness) && !preference.explored.value && !preference.hidden.value);

const openLink = ref<{ $el: HTMLElement } | HTMLElement | null>(null);
const showButton = ref<HTMLButtonElement | null>(null);

function elementOf(target: { $el: HTMLElement } | HTMLElement | null): HTMLElement | null {
    if (target === null) {
        return null;
    }

    return target instanceof HTMLElement ? target : target.$el;
}

// O botão carregado desaparece: o foco passa para o que fica no lugar dele.
async function hide(): Promise<void> {
    preference.hide();
    await nextTick();
    showButton.value?.focus();
}

async function show(): Promise<void> {
    preference.show();
    await nextTick();
    // Numa conta nova, mostrar a demonstração devolve os percursos ao topo: o foco vai para lá.
    (elementOf(openLink.value) ?? document.getElementById('entry-paths-title'))?.focus();
}

const controlClass =
    'inline-flex min-h-11 items-center rounded-md px-1 hover:text-foreground hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:min-h-9';
</script>

<template>
    <template v-if="available && !entryPathsShown">
        <template v-if="!preference.hidden.value">
            <Link ref="openLink" :href="DEMO_ENTRY_HREF" class="inline-flex min-h-11 items-center text-primary hover:underline focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none sm:min-h-9" data-testid="demo-link">
                Turma de demonstração
            </Link>
            <button type="button" :class="controlClass" data-testid="demo-hide" @click="hide">Ocultar a demonstração</button>
        </template>
        <button v-else ref="showButton" type="button" :class="controlClass" data-testid="demo-show" @click="show">Mostrar a turma de demonstração</button>
    </template>
</template>
