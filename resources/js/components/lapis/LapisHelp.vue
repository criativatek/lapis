<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import IssueReporter from '@/components/IssueReporter.vue';
import LapisHelpAccess from '@/components/lapis/LapisHelpAccess.vue';
import LapisHelpPanel from '@/components/lapis/LapisHelpPanel.vue';
import { useLapisHelp } from '@/composables/useLapisHelp';

/**
 * O que flutua no canto (EXPERIMENTAL). Montado no AppLayout no lugar do IssueReporter.
 *
 * SEM A PROP DO SERVIDOR (chave desligada, ou página de ausência) sobra exatamente o que
 * havia: o `IssueReporter` com o seu botão. Com ela, o botão dele esconde-se e «Reportar
 * problema» passa a viver no painel de ajuda — o mesmo canto não leva duas coisas.
 */
const page = usePage();
const { lapis, open, hidden, syncPreference, setHidden, openPanel, closePanel } = useLapisHelp();
const reporter = ref<InstanceType<typeof IssueReporter> | null>(null);
const ready = ref(false);

onMounted(() => {
    syncPreference();
    ready.value = true;
});
onBeforeUnmount(() => void closePanel(false));

// Mudar de página fecha o painel, sem puxar o foco para trás.
watch(
    () => page.url,
    () => void closePanel(false),
);

async function report(): Promise<void> {
    // Primeiro fecha (e o foco volta ao acionador, que é onde o diálogo o devolverá).
    await closePanel();
    await reporter.value?.openReporter();
}
</script>

<template>
    <IssueReporter ref="reporter" :launcher="!lapis" />
    <template v-if="lapis && ready">
        <LapisHelpAccess v-if="!hidden" :expanded="open" :assets="lapis.assets" @activate="openPanel" />
        <LapisHelpPanel
            v-if="open"
            :lapis="lapis"
            :hidden="hidden"
            @close="closePanel()"
            @report="report"
            @toggle-hidden="setHidden(!hidden)"
        />
    </template>
</template>
