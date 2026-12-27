<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref, watch } from 'vue';
import IssueReporter from '@/components/IssueReporter.vue';
import LapisHelpAccess from '@/components/lapis/LapisHelpAccess.vue';
import LapisHelpPanel from '@/components/lapis/LapisHelpPanel.vue';
import { useLapisHelp } from '@/composables/useLapisHelp';

/**
 * O que flutua (EXPERIMENTAL). Montado no AppLayout no lugar do IssueReporter.
 *
 * SEM A PROP DO SERVIDOR (chave desligada) sobra exatamente o que havia: o `IssueReporter`
 * com o seu botão. Com ela, não há botão flutuante: «Reportar problema» está na barra de topo
 * e no painel de ajuda.
 */
const page = usePage();
const { lapis, open, complete, cornerVisible, panelFigure, reportRequests, syncPreference, openPanel, closePanel, focusOpener } = useLapisHelp();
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

/** O reporte aberto a partir do painel: ao fechar, o foco volta ao acionador do Lápis. */
let reporting = false;

function reporterClosed(): void {
    if (!reporting) {
        return;
    }

    reporting = false;
    // Depois do diálogo, que também tenta repor o foco (num botão que a captura escondeu).
    window.setTimeout(() => void focusOpener(), 50);
}

// «Reportar problema» na barra de topo: o acesso que não depende do painel nem da figura.
watch(reportRequests, async () => {
    reporting = true;
    await closePanel(false);
    await reporter.value?.openReporter();
});

async function report(): Promise<void> {
    // Primeiro fecha o painel, para não entrar na captura de ecrã.
    reporting = true;
    await closePanel(false);
    await reporter.value?.openReporter();
}
</script>

<template>
    <IssueReporter ref="reporter" :launcher="!lapis" @closed="reporterClosed" />
    <template v-if="lapis && ready">
        <LapisHelpAccess v-if="complete && cornerVisible" :expanded="open" :lapis="lapis" @activate="openPanel" />
        <LapisHelpPanel v-if="open" :lapis="lapis" :figure="panelFigure" @close="closePanel()" @report="report" />
    </template>
</template>
