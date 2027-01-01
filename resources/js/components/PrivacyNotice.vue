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
        | 'higher_education'
        | 'ai_provider'
        | 'ai_usage_records'
        | 'ai_second_provider'
        | 'commercial_terms'
        | 'personal_collaboration'
        | 'colleague_search'
        | 'self_assessment_access'
        | 'founder_renewal'
        | 'material_sharing'
        | 'material_sharing_invitations'
        | 'special_education'
        | 'terms_responsibility'
        | 'ai_texts'
        | null;
    /** A versão do serviço letivo: anunciada (`in_force` false) ou já em vigor. */
    privacy_notice_lesson_service?: {
        effective_from: string;
        in_force: boolean;
    } | null;
    privacy_notice_higher_education?: {
        effective_from: string;
        in_force: boolean;
        google_retired?: boolean;
        adds_anthropic?: boolean;
    } | null;
    /** O que sobre a IA ainda é novo para esta pessoa; as duas versões têm datas independentes. */
    privacy_notice_ai?: {
        usage_records: boolean;
        second_provider: { effective_from: string; in_force: boolean } | null;
    } | null;
    /** A versão que descreve a colaboração entre contas, ainda por ler (só existe quando é verdade). */
    privacy_notice_personal_collaboration?: boolean;
    /** A versão que descreve a pesquisa de colegas pelo nome, ainda por ler (idem). */
    privacy_notice_colleague_search?: boolean;
    /** A versão que descreve o acesso do aluno à autoavaliação, ainda por ler (idem). */
    privacy_notice_self_assessment_access?: boolean;
    /** O ensino superior ainda por ler: não se cala por haver uma alteração mais recente. */
    privacy_notice_higher_education_pending?: boolean;
    /** A versão dos Termos sobre a renovação dos Membros Fundadores, ainda por ler (idem). */
    privacy_notice_founder_renewal?: boolean;
    /** A versão que descreve a partilha de materiais pedagógicos, ainda por ler (idem). */
    privacy_notice_material_sharing?: boolean;
    /** A versão que acrescenta os convites de partilha a quem não tem conta, ainda por ler (idem). */
    privacy_notice_material_sharing_invitations?: boolean;
    /** A versão que descreve a área «Educação Especial e Inclusão», ainda por ler (idem). */
    privacy_notice_special_education?: boolean;
    /** A versão que acerta os textos da inteligência artificial, ainda por ler (idem). */
    privacy_notice_ai_texts?: boolean;
    /** A versão dos Termos com a Declaração de Responsabilidade do Utilizador: anunciada ou já em vigor, por ler. */
    privacy_notice_terms_responsibility?: {
        effective_from: string;
        in_force: boolean;
    } | null;
};

const auth = computed(() => page.props.auth as PrivacyNoticeAuth | undefined);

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

// Os registos de utilização da IA e o segundo prestador mostram-se a partir do que está por ler, e não do
// assunto mais recente: um não cala o outro.
const aiUsageRecords = computed(
    () => auth.value?.privacy_notice_ai?.usage_records === true,
);
const aiSecondProvider = computed(
    () => auth.value?.privacy_notice_ai?.second_provider ?? null,
);
const aiSecondProviderUpcoming = computed(
    () => aiSecondProvider.value !== null && !aiSecondProvider.value.in_force,
);
const aboutAiVersions = computed(() =>
    ['ai_usage_records', 'ai_second_provider'].includes(
        auth.value?.privacy_notice_topic ?? '',
    ),
);

// A colaboração entre contas também tem aviso próprio, ao lado dos da IA: nenhum cala o outro.
const personalCollaboration = computed(
    () => auth.value?.privacy_notice_personal_collaboration === true,
);
// E a pesquisa de colegas pelo nome.
const colleagueSearch = computed(
    () => auth.value?.privacy_notice_colleague_search === true,
);
// E o acesso do aluno à autoavaliação.
const selfAssessmentAccess = computed(
    () => auth.value?.privacy_notice_self_assessment_access === true,
);
// E a renovação dos Membros Fundadores, que só muda os Termos.
const founderRenewal = computed(
    () => auth.value?.privacy_notice_founder_renewal === true,
);
// E a partilha de materiais pedagógicos entre utilizadores.
const materialSharing = computed(
    () => auth.value?.privacy_notice_material_sharing === true,
);
// E os convites de partilha a quem não tem conta.
const materialSharingInvitations = computed(
    () => auth.value?.privacy_notice_material_sharing_invitations === true,
);
// E a área «Educação Especial e Inclusão», que muda a Política e o Acordo.
const specialEducation = computed(
    () => auth.value?.privacy_notice_special_education === true,
);
// E a versão que acerta os textos da inteligência artificial (Política, Acordo, Termos e lista de subcontratantes).
const aiTexts = computed(() => auth.value?.privacy_notice_ai_texts === true);
// E a versão dos Termos com a Declaração de Responsabilidade do Utilizador, anunciada com antecedência: na data,
// quem já tem conta aceita-a uma vez, num ecrã próprio.
const termsResponsibility = computed(
    () => auth.value?.privacy_notice_terms_responsibility ?? null,
);
const aboutIndependentVersions = computed(
    () =>
        aboutAiVersions.value ||
        auth.value?.privacy_notice_topic === 'terms_responsibility' ||
        auth.value?.privacy_notice_topic === 'personal_collaboration' ||
        auth.value?.privacy_notice_topic === 'colleague_search' ||
        auth.value?.privacy_notice_topic === 'self_assessment_access' ||
        auth.value?.privacy_notice_topic === 'founder_renewal' ||
        auth.value?.privacy_notice_topic === 'material_sharing' ||
        auth.value?.privacy_notice_topic === 'material_sharing_invitations' ||
        auth.value?.privacy_notice_topic === 'special_education' ||
        auth.value?.privacy_notice_topic === 'ai_texts',
);

// A versão das condições comerciais (subscrição, pagamento, faturação) acrescenta os Termos de Utilização ao aviso.
const aboutCommercialTerms = computed(
    () => auth.value?.privacy_notice_topic === 'commercial_terms',
);

// Anunciada com antecedência (a Política promete avisar ANTES de produzir efeitos): a faixa diz a data e dá a
// ler a versão que vem; só na data passa a dizer que está em vigor.
const lessonServiceUpcoming = computed(() => {
    const version = auth.value?.privacy_notice_lesson_service;

    return aboutLessonService.value && version && !version.in_force
        ? version
        : null;
});

// A versão que descreve o ensino superior, também anunciada com antecedência.
const higherEducation = computed(() =>
    auth.value?.privacy_notice_topic === 'higher_education' ||
    auth.value?.privacy_notice_higher_education_pending === true
        ? (auth.value?.privacy_notice_higher_education ?? null)
        : null,
);

function longDate(iso: string | undefined): string {
    if (!iso) {
        return '';
    }

    const parsed = new Date(`${iso}T00:00:00`);

    return Number.isNaN(parsed.getTime())
        ? iso
        : new Intl.DateTimeFormat('pt-PT', {
              day: 'numeric',
              month: 'long',
              year: 'numeric',
          }).format(parsed);
}

// Só há ligação para a versão atual quando há alguma coisa já em vigor para ler.
const onlyUpcoming = computed(
    () =>
        !personalCollaboration.value &&
        !colleagueSearch.value &&
        !selfAssessmentAccess.value &&
        !founderRenewal.value &&
        !materialSharing.value &&
        !materialSharingInvitations.value &&
        !specialEducation.value &&
        !aiTexts.value &&
        (termsResponsibility.value === null ||
            termsResponsibility.value.in_force === false) &&
        (termsResponsibility.value?.in_force === false ||
            higherEducation.value?.in_force === false ||
            lessonServiceUpcoming.value !== null ||
            (aiSecondProviderUpcoming.value &&
                !aiUsageRecords.value &&
                aboutAiVersions.value)),
);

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
            conta. Ao fazê-lo, a recolha é interrompida e as métricas associadas
            à sua conta são eliminadas, sem afetar o acesso às funcionalidades
            do Lapispro.
        </span>
        <span
            v-else-if="lessonServiceUpcoming"
            data-test="privacy-notice-lesson-service-upcoming"
        >
            A partir de {{ longDate(lessonServiceUpcoming.effective_from) }}, a
            Política de Privacidade e o Acordo de Tratamento de Dados passam a
            descrever o registo de aulas não realizadas, as suas causas, as
            correções e quem pode ver o quê.
        </span>
        <span
            v-else-if="aboutLessonService"
            data-test="privacy-notice-lesson-service"
        >
            Atualizámos a Política de Privacidade e o Acordo de Tratamento de
            Dados: passam a descrever o registo de aulas não realizadas, as suas
            causas, as correções e quem pode ver o quê.
        </span>
        <span
            v-else-if="aboutAiProvider"
            data-test="privacy-notice-ai-provider"
        >
            Atualizámos a Política de Privacidade e o Acordo de Tratamento de
            Dados: descrevem agora que informação é enviada às funcionalidades
            de inteligência artificial e como é protegida, e o prestador que as
            trata passa a constar da
            <a href="/subcontratantes" class="font-medium underline"
                >lista de subcontratantes</a
            >.
        </span>
        <span
            v-else-if="higherEducation"
            data-test="privacy-notice-higher-education"
        >
            <template v-if="!higherEducation.in_force">
                A partir de {{ longDate(higherEducation.effective_from) }}, os
                Termos, a Política de Privacidade e o Acordo de Tratamento de
                Dados passam a descrever o ensino superior e os deveres de todos
                os professores.
                <template v-if="higherEducation.google_retired">
                    Na
                    <a
                        href="/subcontratantes?versao=proxima"
                        class="font-medium underline"
                        >lista de subcontratantes</a
                    >, a Google passa a prestadores anteriores<template
                        v-if="higherEducation.adds_anthropic"
                    >
                        e a lista passa a indicar a Anthropic como prestador de
                        IA</template
                    >.
                </template>
                <a
                    href="/privacidade?versao=proxima"
                    class="font-medium underline"
                    >Ler a nova versão</a
                >
            </template>
            <template v-else>
                Atualizámos os Termos, a Política de Privacidade e o Acordo de
                Tratamento de Dados: descrevem agora o ensino superior e os
                deveres de todos os professores.
                <template v-if="higherEducation.google_retired">
                    Na
                    <a href="/subcontratantes" class="font-medium underline"
                        >lista de subcontratantes</a
                    >, a Google passou a prestadores anteriores<template
                        v-if="higherEducation.adds_anthropic"
                    >
                        e a lista passa a indicar a Anthropic como prestador de
                        IA</template
                    >.
                </template>
            </template>
        </span>
        <span
            v-else-if="aboutCommercialTerms"
            data-test="privacy-notice-commercial-terms"
        >
            Atualizámos os Termos de Utilização e a Política de Privacidade: os
            Termos descrevem agora as condições de subscrição, pagamento e
            faturação e os direitos dos consumidores, e a Política passa a
            indicar os dados de faturação.
        </span>
        <span v-else-if="!aboutIndependentVersions">
            Atualizámos a Política de Privacidade para incluir os novos canais
            de contacto e suporte e explicar os respetivos prazos de
            conservação.
        </span>
        <span v-if="aiUsageRecords" data-test="privacy-notice-ai-usage-records">
            Atualizámos a Política de Privacidade: descreve agora os registos de
            utilização da inteligência artificial, quem os pode consultar por
            pessoa e com que fundamento, durante quanto tempo são conservados e
            o limite mensal por utilizador.
        </span>
        <span
            v-if="aiSecondProviderUpcoming"
            data-test="privacy-notice-ai-second-provider-upcoming"
        >
            A partir de {{ longDate(aiSecondProvider?.effective_from) }}, passa
            a haver mais um prestador de inteligência artificial: a
            <a
                href="/subcontratantes?versao=proxima"
                class="font-medium underline"
                >lista de subcontratantes</a
            >, a Política de Privacidade e o Acordo de Tratamento de Dados
            passam a descrevê-lo.
        </span>
        <span
            v-else-if="aiSecondProvider"
            data-test="privacy-notice-ai-second-provider"
        >
            Atualizámos a Política de Privacidade e o Acordo de Tratamento de
            Dados: passa a haver mais um prestador de inteligência artificial na
            <a href="/subcontratantes" class="font-medium underline"
                >lista de subcontratantes</a
            >, e a Política descreve onde esses dados podem ser tratados.
        </span>
        <span
            v-if="personalCollaboration"
            data-test="privacy-notice-personal-collaboration"
        >
            Atualizámos os Termos de Utilização, a Política de Privacidade e o
            Acordo de Tratamento de Dados: descrevem agora a colaboração entre
            contas — os pedidos que pode trocar com outros profissionais, os
            dados de alunos que podem conter e quem responde por eles.
        </span>
        <span
            v-if="colleagueSearch"
            data-test="privacy-notice-colleague-search"
        >
            Atualizámos os Termos de Utilização e a Política de Privacidade:
            descrevem agora a pesquisa de colegas pelo nome. Ninguém o encontra
            sem que o permita, nas preferências da colaboração.
        </span>
        <span
            v-if="selfAssessmentAccess"
            data-test="privacy-notice-self-assessment-access"
        >
            Atualizámos os Termos de Utilização, a Política de Privacidade e o
            Acordo de Tratamento de Dados: descrevem agora o acesso temporário
            do aluno à sua autoavaliação, com um código ou uma ligação que o
            professor lhe entrega.
        </span>
        <span
            v-if="materialSharing"
            data-test="privacy-notice-material-sharing"
        >
            Atualizámos os Termos de Utilização, a Política de Privacidade e o
            Acordo de Tratamento de Dados: descrevem agora a partilha de
            materiais pedagógicos com outros professores — só a estrutura do
            material, sem os dados registados sobre os alunos.
        </span>
        <span
            v-if="materialSharingInvitations"
            data-test="privacy-notice-material-sharing-invitations"
        >
            Atualizámos os Termos de Utilização e a Política de Privacidade:
            descrevem agora os convites de partilha de materiais a quem ainda
            não tem conta no Lapispro.
        </span>
        <span
            v-if="specialEducation"
            data-test="privacy-notice-special-education"
        >
            Atualizámos a Política de Privacidade e o Acordo de Tratamento de
            Dados: descrevem agora a área Educação Especial e Inclusão — o que
            regista, quem lhe acede e como é protegida.
            <span data-test="privacy-notice-special-education-support">
                Durante um acesso técnico da nossa equipa, o conteúdo da área
                não é mostrado, exportado, impresso nem descarregado.
            </span>
        </span>
        <span
            v-if="termsResponsibility && !termsResponsibility.in_force"
            data-test="privacy-notice-terms-responsibility-upcoming"
        >
            A partir de {{ longDate(termsResponsibility.effective_from) }}, os
            Termos de Utilização passam a incluir a Declaração de
            Responsabilidade do Utilizador. Na primeira utilização depois dessa
            data, pedimos-lhe que aceite as condições atualizadas, uma única
            vez.
            <a
                href="/termos?versao=proxima#declaracao-de-responsabilidade"
                class="font-medium underline"
                >Ler a nova versão</a
            >
        </span>
        <span v-if="aiTexts" data-test="privacy-notice-ai-texts">
            Atualizámos a Política de Privacidade, o Acordo de Tratamento de
            Dados, os Termos de Utilização e a lista de subcontratantes sobre a
            inteligência artificial: dizem com mais exatidão o que é enviado,
            que cada funcionalidade é ativada à parte e que a sua utilização tem
            limites.
        </span>
        <span v-if="founderRenewal" data-test="privacy-notice-founder-renewal">
            Atualizámos os Termos de Utilização: descrevem agora as condições de
            renovação dos Membros Fundadores.
        </span>
        <a
            v-if="lessonServiceUpcoming || aiSecondProviderUpcoming"
            href="/privacidade?versao=proxima"
            class="font-medium underline"
            >Ler a nova versão</a
        >
        <a
            v-if="
                !onlyUpcoming &&
                (auth?.privacy_notice_topic !== 'founder_renewal' ||
                    higherEducation !== null ||
                    specialEducation)
            "
            href="/privacidade"
            class="font-medium underline"
            >Ver a Política</a
        >
        <a
            v-if="
                aboutCommercialTerms ||
                personalCollaboration ||
                colleagueSearch ||
                selfAssessmentAccess ||
                founderRenewal ||
                materialSharing ||
                materialSharingInvitations ||
                aiTexts
            "
            href="/termos"
            class="font-medium underline"
            >Ver os Termos</a
        >
        <a
            v-if="aboutUsageMetrics"
            href="/settings/profile#metricas-de-utilizacao"
            class="font-medium underline"
            >Definições</a
        >
        <!-- Alvo de toque ≥ 44 px no telemóvel (DESIGN.md); a partir de `sm`, o tamanho de sempre. -->
        <button
            type="button"
            class="inline-flex min-h-11 min-w-11 items-center justify-center rounded px-2 py-0.5 text-xs text-muted-foreground hover:bg-foreground/10 sm:min-h-0 sm:min-w-0"
            data-test="privacy-notice-dismiss"
            @click="dismiss"
        >
            Fechar
        </button>
    </div>
</template>
