<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import ProfileReturnBanner from '@/components/assessment/ProfileReturnBanner.vue';
import ClosureBanners from '@/components/ClosureBanners.vue';
import OrganizationSwitchGuard from '@/components/OrganizationSwitchGuard.vue';
import PrivacyNotice from '@/components/PrivacyNotice.vue';
import SupportReplyBanner from '@/components/SupportReplyBanner.vue';
import TrialNoticeStrip from '@/components/trial/TrialNoticeStrip.vue';
import { forgetTeacherWorkOnExit } from '@/lib/forgetTeacherWorkOnExit';
import { whenExitStarts } from '@/lib/whenExitStarts';

/**
 * A pilha de faixas do topo — DENTRO da coluna de conteúdo, nunca fora dela.
 *
 * O SUP-8Y3Q5Y mostrou porquê: a sidebar é `fixed inset-y-0 h-svh` (variante
 * inset do shadcn), portanto uma faixa montada FORA do shell fica com a ponta
 * esquerda debaixo da sidebar e empurra um shell de altura de viewport para
 * fora do ecrã — a «faixa azul por baixo» do reporte era o próprio banner a
 * transbordar. Dentro do `AppContent` nada disto existe: a faixa ocupa a
 * largura da coluna, empurra o header como qualquer conteúdo, e a sidebar
 * nunca lhe passa por cima.
 *
 * Ordem deliberada: acesso técnico (âmbar, o mais grave — alguém está dentro
 * da conta) → privacidade → encerramento (vermelho) → resposta do suporte
 * (azul, informativa) → fim do período experimental Pro (azul-céu, uma linha,
 * dispensável; nunca no Painel nem no Plano, onde o aviso já é a página) →
 * tarefa em espera do perfil (azul, só no separador onde o professor saiu de
 * uma tarefa para tratar do perfil).
 */
const page = usePage();
const impersonating = computed(() => page.props.impersonating as { name?: string } | null);
// A sessão de demonstração (conta interna, dados fictícios): nunca é um acesso técnico.
const demoSession = computed(
    () => page.props.demoSession as { expires_at: string; expires_at_epoch: number; minutes_left: number } | null | undefined,
);
// A organização de ensaio do piloto: sem a faixa, nada no ecrã a distingue da organização real.
const pilotSandbox = computed(() => page.props.pilotSandbox === true);
// O aviso do fim conta no navegador: quem está parado a escrever também o vê.
const nowEpoch = ref(Math.floor(Date.now() / 1000));
let clock: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
    clock = setInterval(() => (nowEpoch.value = Math.floor(Date.now() / 1000)), 30_000);
});
onBeforeUnmount(() => clearInterval(clock));
const demoMinutesLeft = computed(() =>
    demoSession.value ? Math.max(0, Math.ceil((demoSession.value.expires_at_epoch - nowEpoch.value) / 60)) : null,
);

// Quem escolheu continuar só para consultar, com as condições atualizadas por aceitar (fora de uma sessão de
// suporte, onde quem aceita é o titular). A chave só existe nesse estado.
const legalAcceptancePending = computed(
    () => !impersonating.value && !demoSession.value && page.props.legalAcceptancePending === true,
);

function stopDemoSession(): void {
    router.post('/demo-session/stop');
}

function stopImpersonating(): void {
    whenExitStarts('/impersonate/stop', forgetTeacherWorkOnExit);
    router.post('/impersonate/stop');
}
</script>

<template>
    <div
        v-if="demoSession"
        class="flex flex-wrap items-center justify-center gap-3 bg-violet-700 px-4 py-1.5 text-center text-sm font-medium text-white"
        role="status"
        data-test="demo-session-banner"
    >
        <span>Sessão de demonstração — dados fictícios. Termina às {{ demoSession.expires_at }}.</span>
        <strong v-if="demoMinutesLeft !== null && demoMinutesLeft <= 5" data-test="demo-session-ending">
            {{ demoMinutesLeft <= 1 ? 'Falta menos de 1 minuto: guarde o que estiver a fazer.' : `Faltam ${demoMinutesLeft} minutos: guarde o que estiver a fazer.` }}
        </strong>
        <button type="button" class="min-h-11 rounded bg-white/15 px-2 py-0.5 text-xs hover:bg-white/25 sm:min-h-6" @click="stopDemoSession">
            Sair da demonstração
        </button>
    </div>
    <div
        v-if="pilotSandbox"
        class="bg-violet-700 px-4 py-1.5 text-center text-sm font-medium text-white"
        role="status"
        data-test="pilot-sandbox-banner"
    >
        Organização de ensaio — dados fictícios. Não escreva aqui nada sobre alunos reais.
    </div>
    <div
        v-if="impersonating"
        class="flex items-center justify-center gap-3 bg-amber-500 px-4 py-1.5 text-center text-sm font-medium text-amber-950"
    >
        <span>Acesso técnico ativo — a ver como <strong>{{ impersonating.name }}</strong></span>
        <button type="button" class="rounded bg-amber-950/10 px-2 py-0.5 text-xs hover:bg-amber-950/20" @click="stopImpersonating">
            Terminar acesso
        </button>
    </div>
    <div
        v-if="legalAcceptancePending"
        class="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 border-b border-border bg-muted/60 px-4 py-2 text-center text-sm"
        role="status"
        data-test="legal-acceptance-banner"
    >
        <span>Tem as condições de utilização atualizadas por aceitar. Até lá, ficam suspensas a criação e a alteração de informação (incluindo a exportação das pautas para o INOVAR); consultar, exportar, apagar e as opções de privacidade continuam disponíveis.</span>
        <a href="/condicoes-de-utilizacao/atualizacao" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center font-medium underline sm:min-h-0">Rever e aceitar<span class="sr-only"> (abre num separador novo)</span></a>
    </div>
    <!-- Com a aceitação pendente, só essa faixa: os avisos de versões voltam a aparecer depois de aceitar. -->
    <PrivacyNotice v-if="!legalAcceptancePending" />
    <ClosureBanners />
    <SupportReplyBanner />
    <TrialNoticeStrip />
    <!-- Tarefa em espera enquanto se trata do perfil de avaliação (F1). -->
    <ProfileReturnBanner />
    <OrganizationSwitchGuard />
</template>
