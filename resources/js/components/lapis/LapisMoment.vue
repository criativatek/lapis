<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { X } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import LapisCharacter from '@/components/lapis/LapisCharacter.vue';
import { useLapisHelp } from '@/composables/useLapisHelp';

/**
 * O acolhimento de uma conta nova: um cartão neutro em fluxo (nunca um diálogo, nunca rouba o
 * foco), mostrado UMA vez a cada conta neste browser e dispensável. O texto vale sem a figura.
 * Sem escolha a presença é «Discreta» (já ativa): o cartão não convida a ligar nada. Só a quem a
 * desligou expressamente o cartão deixa ligá-la ali mesmo, sem nunca o fazer sozinho.
 */
defineProps<{ title: string }>();

const page = usePage();
const { lapis, open, presence, complete, contentFigures, setPresence, claimFigure, releaseFigure } = useLapisHelp();
const owner = Symbol('lapis-welcome');
const visible = ref(false);
const offer = computed(() => lapis.value?.figure === true && presence.value === 'desligado');

onMounted(() => {
    // Por conta, e não por browser: o que um professor viu não conta para o seguinte.
    const user = (page.props.auth as { user?: { id?: number | string } } | undefined)?.user?.id ?? '';
    const key = `lapis.moment.welcome.${user}`;

    try {
        visible.value = window.localStorage.getItem(key) === null;
        window.localStorage.setItem(key, '1');
    } catch {
        visible.value = true;
    }

    watch(() => visible.value && complete.value, (mine) => (mine ? claimFigure(owner) : releaseFigure(owner)), { immediate: true });
});
onBeforeUnmount(() => releaseFigure(owner));

const mine = computed(() => contentFigures.value.includes(owner));
</script>

<template>
    <aside v-if="lapis?.available && visible" :aria-label="title" data-lapis-moment class="flex items-center gap-4 rounded-xl border border-border bg-card p-4 print:hidden">
        <LapisCharacter v-if="mine" :class="{ invisible: open }" :attitude="2" :height="72" context="moment" />
        <div class="min-w-0 flex-1">
            <p class="text-base font-semibold">{{ title }}</p>
            <div class="mt-1 text-sm text-muted-foreground"><slot /></div>
            <p v-if="offer" class="mt-1 text-sm text-muted-foreground">
                Se quiser, o Lápis pode acompanhar a ajuda. Está desligado e muda-se em Configurações › Aparência.
                <button
                    type="button"
                    data-lapis-enable
                    class="inline-flex min-h-11 cursor-pointer items-center rounded-md font-medium text-primary underline underline-offset-4 outline-none focus-visible:ring-3 focus-visible:ring-ring md:min-h-0"
                    @click="setPresence('completo')"
                >
                    Ligar o Lápis
                </button>
            </p>
        </div>
        <button
            type="button"
            aria-label="Dispensar esta mensagem"
            class="inline-flex size-11 shrink-0 cursor-pointer items-center justify-center self-start rounded-md outline-none hover:bg-accent focus-visible:ring-3 focus-visible:ring-ring"
            @click="visible = false"
        >
            <X aria-hidden="true" class="size-4" />
        </button>
    </aside>
</template>
