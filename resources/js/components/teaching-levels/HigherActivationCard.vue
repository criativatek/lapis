<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { University } from '@lucide/vue';
import { computed, onMounted, ref } from 'vue';
import { Button } from '@/components/ui/button';

/**
 * No Painel da escola, para quem disse que leciona no superior e ainda não o ativou: o caminho
 * para lá, e o aviso de que não precisa de criar um ano da escola. Dispensável neste navegador;
 * a ativação continua em Configurações › Níveis de ensino.
 */
const page = usePage();
const storageKey = computed(
    () => `lapis.higherActivationCard.${page.props.auth?.user?.id ?? ''}`,
);
const dismissed = ref(true);

onMounted(() => {
    try {
        dismissed.value =
            window.localStorage.getItem(storageKey.value) === 'dismissed';
    } catch {
        dismissed.value = false;
    }
});

const shown = computed(
    () =>
        page.props.teachingLevels?.activationAvailable === true &&
        !dismissed.value,
);
const onlyHigher = computed(
    () => page.props.teachingLevels?.preference === 'higher',
);

function dismiss(): void {
    dismissed.value = true;

    try {
        window.localStorage.setItem(storageKey.value, 'dismissed');
    } catch {
        // Sem armazenamento: volta a aparecer na próxima visita.
    }
}
</script>

<template>
    <section
        v-if="shown"
        aria-labelledby="higher-activation-title"
        class="mx-auto flex w-full max-w-3xl flex-wrap items-center gap-3 rounded-xl border border-border p-4"
        data-test="higher-activation-card"
    >
        <University class="size-5 shrink-0" aria-hidden="true" />
        <div class="min-w-48 flex-1">
            <h2 id="higher-activation-title" class="text-sm font-semibold">
                Ativar o Ensino Superior (experimental)
            </h2>
            <p class="text-sm text-muted-foreground">
                <template v-if="onlyHigher">
                    Para o superior não precisa de criar um ano letivo da
                    escola: ative-o e comece por lá.
                </template>
                <template v-else>
                    É gratuito durante a experimentação e fica separado da
                    escola.
                </template>
            </p>
        </div>
        <Button class="min-h-11" as-child>
            <Link href="/ensino-superior/ativar">Ler e ativar</Link>
        </Button>
        <Button
            type="button"
            variant="ghost"
            class="min-h-11"
            data-test="dismiss-higher-activation"
            @click="dismiss"
            >Dispensar</Button
        >
    </section>
</template>
