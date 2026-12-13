<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

/**
 * «Atualizámos a Política de Privacidade.»
 *
 * INFORMATIVO, NUNCA BLOQUEANTE. Não há botão de aceitar, não há caixa a
 * assinalar e não há nada a consentir: uma Política de Privacidade informa, e
 * pedir aceitação daria a entender um consentimento que não é o fundamento de
 * tratamento nenhum descrito no documento. Fechar apenas carimba a data em que
 * esta pessoa a leu.
 *
 * O SERVIDOR DECIDE SE APARECE. `auth.should_see_privacy_notice` compara a data
 * de entrada em vigor da Política com o carimbo do utilizador, por isso uma
 * actualização futura volta a mostrá-lo sozinha. O `ref` local existe só para
 * a faixa desaparecer no clique, sem esperar pela resposta.
 */

const page = usePage();

const dismissedNow = ref(false);

type PrivacyNoticeAuth = {
    should_see_privacy_notice?: boolean;
    privacy_notice_topic?:
        | 'general'
        | 'usage_metrics'
        | 'lesson_service'
        | 'ai_provider'
        | 'ai_second_provider'
        | 'commercial_terms'
        | null;
    /** A versão do serviço letivo: anunciada (`in_force` false) ou já em vigor. */
    privacy_notice_lesson_service?: { effective_from: string; in_force: boolean } | null;
};

const auth = computed(
    () => page.props.auth as PrivacyNoticeAuth | undefined,
);

const visible = computed(
    () => !dismissedNow.value && auth.value?.should_see_privacy_notice === true,
);

// A versão criada pela ativação das métricas de utilização traz o seu próprio
// aviso — com a forma de se opor —, não o texto de uma versão anterior.
const aboutUsageMetrics = computed(
    () => auth.value?.privacy_notice_topic === 'usage_metrics',
);

// A versão que descreve o serviço letivo (aulas não realizadas, correções) também tem o seu aviso.
const aboutLessonService = computed(
    () => auth.value?.privacy_notice_topic === 'lesson_service',
);

// A versão que identifica o fornecedor de IA e descreve o que lhe é enviado também tem o seu aviso.
const aboutAiProvider = computed(
    () => auth.value?.privacy_notice_topic === 'ai_provider',
);

// A versão que acrescenta um segundo prestador de IA e descreve os registos de utilização.
const aboutAiSecondProvider = computed(
    () => auth.value?.privacy_notice_topic === 'ai_second_provider',
);

// A versão das condições comerciais (subscrição, pagamento, faturação) acrescenta os Termos de Utilização ao aviso.
const aboutCommercialTerms = computed(
    () => auth.value?.privacy_notice_topic === 'commercial_terms',
);

// Anunciada com antecedência (a Política promete avisar ANTES de produzir efeitos): a faixa diz a data e dá a
// ler a versão que vem; só na data passa a dizer que está em vigor.
const lessonServiceUpcoming = computed(() => {
    const version = auth.value?.privacy_notice_lesson_service;

    return aboutLessonService.value && version && !version.in_force ? version : null;
});

const upcomingDate = computed(() => {
    const iso = lessonServiceUpcoming.value?.effective_from;

    if (!iso) {
        return '';
    }

    const parsed = new Date(`${iso}T00:00:00`);

    return Number.isNaN(parsed.getTime())
        ? iso
        : new Intl.DateTimeFormat('pt-PT', { day: 'numeric', month: 'long', year: 'numeric' }).format(parsed);
});

function dismiss(): void {
    dismissedNow.value = true;
    router.post('/avisos/privacidade', {}, { preserveScroll: true });
}
</script>

<template>
    <div
        v-if="visible"
        class="flex flex-wrap items-center justify-center gap-x-3 gap-y-1 border-b border-border bg-muted/60 px-4 py-2 text-center text-sm"
        role="status"
    >
        <span v-if="aboutUsageMetrics" data-test="privacy-notice-usage">
            Atualizámos a Política de Privacidade: passámos a registar métricas
            de utilização do serviço, sem o conteúdo do seu trabalho. Pode
            opor-se à recolha de métricas de utilização nas definições da sua
            conta. Ao fazê-lo, a recolha é interrompida e as métricas
            associadas à sua conta são eliminadas, sem afetar o acesso às
            funcionalidades do Lapispro.
        </span>
        <span v-else-if="lessonServiceUpcoming" data-test="privacy-notice-lesson-service-upcoming">
            A partir de {{ upcomingDate }}, a Política de Privacidade e o Acordo
            de Tratamento de Dados passam a descrever o registo de aulas não
            realizadas, as suas causas, as correções e quem pode ver o quê.
        </span>
        <span v-else-if="aboutLessonService" data-test="privacy-notice-lesson-service">
            Atualizámos a Política de Privacidade e o Acordo de Tratamento de
            Dados: passam a descrever o registo de aulas não realizadas, as suas
            causas, as correções e quem pode ver o quê.
        </span>
        <span v-else-if="aboutAiProvider" data-test="privacy-notice-ai-provider">
            Atualizámos a Política de Privacidade e o Acordo de Tratamento de
            Dados: descrevem agora que informação é enviada às funcionalidades
            de inteligência artificial e como é protegida, e o prestador que as
            trata passa a constar da
            <a href="/subcontratantes" class="font-medium underline">lista de subcontratantes</a>.
        </span>
        <span v-else-if="aboutAiSecondProvider" data-test="privacy-notice-ai-second-provider">
            Atualizámos a Política de Privacidade e o Acordo de Tratamento de
            Dados: passa a haver mais um prestador de inteligência artificial na
            <a href="/subcontratantes" class="font-medium underline">lista de subcontratantes</a>,
            e a Política descreve onde esses dados podem ser tratados e quem
            pode consultar os registos de utilização da IA.
        </span>
        <span v-else-if="aboutCommercialTerms" data-test="privacy-notice-commercial-terms">
            Atualizámos os Termos de Utilização e a Política de Privacidade: os
            Termos descrevem agora as condições de subscrição, pagamento e
            faturação e os direitos dos consumidores, e a Política passa a
            indicar os dados de faturação.
        </span>
        <span v-else>
            Atualizámos a Política de Privacidade para incluir os novos canais
            de contacto e suporte e explicar os respetivos prazos de
            conservação.
        </span>
        <a
            v-if="lessonServiceUpcoming"
            href="/privacidade?versao=proxima"
            class="font-medium underline"
            >Ler a nova versão</a
        >
        <a v-else href="/privacidade" class="font-medium underline">Ver a Política</a>
        <a v-if="aboutCommercialTerms" href="/termos" class="font-medium underline">Ver os Termos</a>
        <a
            v-if="aboutUsageMetrics"
            href="/settings/profile#metricas-de-utilizacao"
            class="font-medium underline"
            >Definições</a
        >
        <button
            type="button"
            class="rounded px-2 py-0.5 text-xs text-muted-foreground hover:bg-foreground/10"
            @click="dismiss"
        >
            Fechar
        </button>
    </div>
</template>
