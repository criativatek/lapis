<script setup lang="ts">
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Download, ListChecks, PackageOpen, Printer, Table2, TriangleAlert } from '@lucide/vue';
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import ProfileRequirementResolver from '@/components/assessment/ProfileRequirementResolver.vue';
import PrintableDocument from '@/components/documents/PrintableDocument.vue';
import EvaluationSheetDecisionDialog from '@/components/evaluation-sheets/EvaluationSheetDecisionDialog.vue';
import EvaluationSheetDomainDecisionDialog from '@/components/evaluation-sheets/EvaluationSheetDomainDecisionDialog.vue';
import EvaluationSheetReadinessPanel from '@/components/evaluation-sheets/EvaluationSheetReadinessPanel.vue';
import EvaluationSheetTable from '@/components/evaluation-sheets/EvaluationSheetTable.vue';
import EvaluationSheetViewControls from '@/components/evaluation-sheets/EvaluationSheetViewControls.vue';
import FormalMomentNotice from '@/components/evaluation-sheets/FormalMomentNotice.vue';
import ExpDisclosure from '@/components/experimental/ExpDisclosure.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import ClassReadingEmptyState from '@/components/results/ClassReadingEmptyState.vue';
import FinalUnitNotice from '@/components/results/FinalUnitNotice.vue';
import NativeSelect from '@/components/ui/NativeSelect.vue';
import { useClassAccess } from '@/composables/useClassAccess';
import { SAFETY_PX, fitNotice, fitToPage, usableAreaPx } from '@/lib/printFit';
import type {
    EvaluationSheet,
    EvaluationSheetDecisionScale,
    EvaluationSheetDomain,
    EvaluationSheetPeriod,
    EvaluationSheetReadiness,
    EvaluationSheetSaveDefaults,
    EvaluationSheetStudent,
    FormalMoment,
    SheetMomentKind,
} from '@/types';

/**
 * Pautas de Avaliação — UMA ÚNICA VISTA.
 *
 * Abre com tudo visível: quantitativo, apreciação qualitativa por domínio, e
 * classificação sugerida vs. decidida. Os toggles SÓ ESCONDEM — nunca
 * recalculam nada nem alteram o payload recebido do servidor, que permanece
 * intacto em `props.sheet` do início ao fim da visita.
 *
 * A grelha é o MESMO componente que a pauta guardada usa: é isso que garante
 * que uma fotografia se lê com as mesmas colunas, cores e estrutura do ecrã de
 * onde foi tirada.
 *
 * E É AQUI QUE SE DECIDE. A informação toda já está reunida neste ecrã; mandar
 * o professor a outro sítio para atribuir o nível seria mandá-lo decidir longe
 * do que acabou de ver. O que este ecrã NÃO faz é guardar: a decisão viaja para
 * `classifications.decide`, o mesmo caminho canónico que Classificações e
 * Resultados usam — um serviço, uma validação, um rasto (§3.3).
 */

const props = withDefaults(defineProps<{
    schoolClass: {
        ulid: string;
        label: string;
        subject: string;
        academic_year: string;
        has_profile: boolean;
        scale_name?: string | null;
        /** Onde se resolve «só percentagens»; null quando a escala tem menções ou quem vê não pode editar o perfil. */
        profile_edit_url?: string | null;
    };
    /**
     * OS MOMENTOS ESTRUTURAIS DO ANO, na ordem em que se vivem: para cada
     * unidade temporal, o intercalar e depois o final. Só estes — uma
     * fotografia guardada é um registo, não um separador (§20).
     */
    periods: EvaluationSheetPeriod[];
    /** Qual dos dois momentos está selecionado. */
    moment?: SheetMomentKind;
    sheet: EvaluationSheet | null;
    /** A escala em que a decisão é tomada — a mesma que Resultados recebe. */
    decision: EvaluationSheetDecisionScale;
    /**
     * Os níveis da escala, por ordem — para a apreciação de cada célula poder
     * ser pintada pela POSIÇÃO do nível na escala e nunca pelo número que ele
     * calha ter (§24). Vazia numa turma sem perfil.
     */
    scaleBands: { code: string; label: string; sequence: number; is_negative: boolean }[];
    saveDefaults?: EvaluationSheetSaveDefaults | null;
    /** Apresentação apenas: a rota está atrás de `module:inovar_export` no servidor. */
    canExportToInovar?: boolean;
    /** Quem consolida momentos; vem do servidor. Os observadores consultam a pauta, mas não a guardam. */
    canConsolidate?: boolean;
    /** A turma está arquivada: é a razão de não se poder consolidar, e não o papel do professor. */
    classArchived?: boolean;
    /** «Preparar fecho» — a leitura de preparação sobre esta mesma pauta. Null sem pauta ou sem alunos. */
    readiness?: EvaluationSheetReadiness | null;
    /** Os momentos finais por consolidar relativos à unidade aberta; derivado, nunca guardado. */
    formalMoments?: FormalMoment[];
    /** A unidade que fecha o ano (havendo outras): a proposta nasce da avaliação contínua do ano. */
    isFinalUnit?: boolean;
    /** A proposta nasce da avaliação contínua até esta unidade (qualquer unidade com pelo menos uma anterior). */
    proposalFromContinuous?: boolean;
}>(), { canConsolidate: true, isFinalUnit: false, proposalFromContinuous: false });

const page = usePage();

const selectedPeriod = computed<EvaluationSheetPeriod | null>(
    () => props.periods.find((period) => period.selected) ?? null,
);

// ---------------------------------------------------------------- a decisão
//
// O ecrã abre o painel e envia; NÃO decide e NÃO guarda. Quem escreve é o
// endpoint canónico das classificações, com a sua autorização, a sua validação,
// o seu bloqueio de linha e o seu rasto de auditoria — exatamente o mesmo que
// se a decisão tivesse sido tomada no ecrã de Classificações (§34).

const editing = ref<EvaluationSheetStudent | null>(null);
const saving = ref(false);

const decisionError = computed<string | null>(
    () => ((page.props.errors as Record<string, string> | undefined)?.final_value ?? null),
);

// Decidir domínios é avaliar: não se oferece a quem só consulta (observador, turma arquivada).
const { canAssess } = useClassAccess();
const canDecideHere = computed(() => canAssess.value && props.schoolClass.has_profile && selectedPeriod.value !== null);

function openDecision(student: EvaluationSheetStudent): void {
    if (!canDecideHere.value) {
        return;
    }

    editing.value = student;
}

function closeDecision(): void {
    editing.value = null;
}

function postDecision(data: { final_scale_level_id: number | null; final_value: string | null }): void {
    const student = editing.value;
    const period = selectedPeriod.value;

    if (student === null || period === null || !student.enrollment_ulid) {
        return;
    }

    // Endereçada pelo ALUNO e pelo PERÍODO, nunca pela linha que a guarda: um
    // período sem propostas geradas não tem linha nenhuma, e a classificação do
    // professor não pode ficar à espera de uma.
    router.post(
        `/classes/${props.schoolClass.ulid}/classifications/${period.ulid}/${student.enrollment_ulid}/decide`,
        data,
        {
            preserveScroll: true,
            onStart: () => (saving.value = true),
            onFinish: () => (saving.value = false),
            // Só em caso de sucesso: uma escrita recusada tem de deixar o painel
            // aberto com a mensagem, nunca uma célula a fingir que guardou.
            onSuccess: () => closeDecision(),
        },
    );
}

// ------------------------------------------- a decisão sobre um domínio
//
// A MESMA GRAMÁTICA, UMA ESCALA ABAIXO. O ecrã abre o painel e envia; quem
// escreve é o serviço, com a sua autorização, a sua validação contra a escala
// real da turma e o seu rasto (§3.3). O que muda em relação à decisão global é
// só o endereço — este é do ALUNO e do DOMÍNIO — e o facto de aqui não haver
// publicação nenhuma a fechar a porta: uma apreciação é sempre reeditável.

const editingDomain = ref<{ student: EvaluationSheetStudent; domain: EvaluationSheetDomain } | null>(null);
const savingDomain = ref(false);

const domainDecisionError = computed<string | null>(
    () => ((page.props.errors as Record<string, string> | undefined)?.scale_level_id ?? null),
);

function openDomainDecision(payload: { student: EvaluationSheetStudent; domain: EvaluationSheetDomain }): void {
    if (!canDecideHere.value) {
        return;
    }

    editingDomain.value = payload;
}

function closeDomainDecision(): void {
    editingDomain.value = null;
}

function postDomainDecision(scaleLevelId: number | null): void {
    const editing = editingDomain.value;
    const period = selectedPeriod.value;

    if (editing === null || period === null) {
        return;
    }

    const enrollment = editing.student.enrollment_ulid;
    const domain = editing.domain.domain_ulid;

    if (!enrollment || !domain) {
        return;
    }

    router.post(
        `/classes/${props.schoolClass.ulid}/pauta-avaliacao/${period.ulid}/dominios/${enrollment}/${domain}`,
        { scale_level_id: scaleLevelId },
        {
            preserveScroll: true,
            onStart: () => (savingDomain.value = true),
            onFinish: () => (savingDomain.value = false),
            // Só em caso de sucesso: uma escrita recusada deixa o painel aberto
            // com a mensagem, nunca uma célula a fingir que guardou.
            onSuccess: () => closeDomainDecision(),
        },
    );
}

// ------------------------------------------------- os momentos estruturais
//
// O topo navega entre MOMENTOS, não entre períodos: para cada unidade temporal
// configurada, o intercalar e o final, por essa ordem. Os rótulos vêm todos do
// servidor, derivados da configuração real do ano — nada aqui sabe o que é um
// semestre (§19).
//
// O momento final continua a ser o que uma ligação sem `?momento=` abre, que é
// o que mantém todos os endereços antigos a apontar para onde apontavam.

const selectedMoment = computed<SheetMomentKind>(() => selectedPeriod.value?.moment ?? props.moment ?? 'final');

/** `?momento=` só quando não é o momento por omissão: um endereço limpo. */
function momentQuery(moment: SheetMomentKind): string {
    return moment === 'final' ? '' : `?momento=${moment}`;
}

function selectMoment(period: EvaluationSheetPeriod): void {
    router.get(
        `/classes/${props.schoolClass.ulid}/pauta-avaliacao/${period.ulid}${momentQuery(period.moment)}`,
        {},
        { preserveScroll: true },
    );
}

// ------------------------------------------------------------- apresentação
//
// SÓ CLIENT-SIDE. Nenhum destes refs viaja para o servidor nem altera o que é
// pedido — ocultar um grupo é puramente visual (§ briefing, regra central).

const showQuantitative = ref(true);
const showDomainDetail = ref(true);
const showWarnings = ref(true);

/** Uma escala sem níveis com bandas (0 a 20, percentagem) não tem menção nenhuma a mostrar. */
const scaleHasMentions = computed(() => props.scaleBands.length > 0);

/**
 * A AUTOAVALIAÇÃO ABRE VISÍVEL quando existe.
 *
 * A pauta abre com toda a informação relevante, e o que o aluno disse de si
 * próprio é informação relevante para quem vai decidir. Quem não a quiser
 * desliga-a — como desliga tudo o resto. Onde não existe não há coluna nem
 * interruptor: um controlo para esconder o que não há não é uma opção (§11).
 */
const selfAssessmentAvailable = computed(
    () =>
        props.sheet?.students.some(
            (student) =>
                (student.self_assessment ?? null) !== null ||
                student.domains.some((domain) => (domain.self_assessment ?? null) !== null),
        ) ?? false,
);

const showSelfAssessment = ref(true);

/**
 * Os elementos de avaliação de cada domínio. DESLIGADO por omissão: a pauta
 * abre como sempre abriu, e a discriminação INCLUI-SE quando o professor a pede.
 * Só a pauta viva os traz; sem eles não há interruptor.
 */
const showElements = ref(false);
const elementsAvailable = computed(
    () => props.sheet?.students.some((student) => student.domains.some((domain) => Array.isArray(domain.elements))) ?? false,
);

// ------------------------------------------------------------ preparar fecho
//
// Uma CAMADA DE LEITURA sobre a pauta, nunca uma segunda pauta: o painel
// apenas mostra o que o servidor já leu (`props.readiness`), e abrir ou
// fechar não pede nada ao servidor nem altera coisa alguma. Fechado por
// omissão — a pauta continua a ser o ecrã principal.

const showReadiness = ref(false);

/**
 * O QUE O BOTÃO DIZ A QUEM NÃO VÊ O CONTADOR.
 *
 * O número no badge é uma abreviatura visual; quem chega por leitor de ecrã
 * precisa da frase inteira — o que se conta e o que fazer com isso. Sem
 * pendências não se anuncia um zero: anuncia-se o que o botão faz.
 */
const readinessLabel = computed(() => {
    const count = props.readiness?.summary.attention_count ?? 0;

    if (count === 0) {
        return 'Preparar fecho — abrir a leitura de preparação desta pauta';
    }

    return count === 1
        ? 'Preparar fecho — 1 ponto a verificar antes do fecho'
        : `Preparar fecho — ${count} pontos a verificar antes do fecho`;
});

// ---------------------------------------------------------------- impressão
//
// NO PRÓPRIO ECRÃ, sem página paralela (§5): o que se imprime é este ecrã,
// através de `@media print`, e não uma segunda vista que teria de ser mantida
// a par desta para dizer a mesma coisa.
//
// WYSIWYG, E DELIBERADAMENTE: sai o que ESTÁ NO ECRÃ. Se o professor ocultou o
// detalhe por domínio para levar uma folha mais simples para o conselho de
// turma, é essa folha que sai da impressora. É o OPOSTO da regra do CSV — lá o
// ficheiro leva sempre tudo, porque é um ficheiro de dados e omitir colunas em
// silêncio seria uma armadilha; aqui é uma folha para ler, e uma folha que
// ignorasse o que o professor escolheu ver seria a ferramenta a discordar dele.

const printedOn = new Date().toLocaleDateString('pt-PT');

// «NUMA PÁGINA» (0.191.1): a folha compacta da grelha (uma célula por domínio,
// siglas, 7,5 pt) encolhida até caber numa A4 horizontal — a mesma mecânica da
// grelha de correção (`printFit`). Ligado por omissão e lembrado neste browser;
// desligado, o papel sai como o ecrã está, como sempre saiu. É uma disposição
// do PAPEL: nada no ecrã muda com ele, e nada viaja para o servidor.

const ONE_PAGE_STORAGE_KEY = 'lapis:print-layout:evaluation-sheet';

const onePage = ref(true);

function rememberedOnePage(): boolean {
    try {
        return localStorage.getItem(ONE_PAGE_STORAGE_KEY) !== 'screen';
    } catch {
        return true;
    }
}

function setOnePage(value: string | number | null): void {
    onePage.value = value !== 'screen';

    try {
        localStorage.setItem(ONE_PAGE_STORAGE_KEY, onePage.value ? 'one_page' : 'screen');
    } catch {
        // O armazenamento do browser é opcional.
    }
}

const printDocumentRef = ref<InstanceType<typeof PrintableDocument> | null>(null);
const fitRef = ref<HTMLElement | null>(null);
const fit = ref(1);
const notice = ref<string | null>(null);

/**
 * Mede a folha compacta COMO ELA SAI NO PAPEL e calcula a escala.
 *
 * No ecrã a folha compacta está escondida e o cabeçalho do papel também; a
 * classe `pauta-measuring` mostra-os (e esconde a grelha do ecrã) só durante a
 * medição, dentro do mesmo passo síncrono — sem um único quadro pintado pelo
 * meio. Mede-se à largura do papel, com o preenchimento do cartão descontado,
 * pelas mesmas razões que na grelha de correção.
 */
function measure(): void {
    const root = printDocumentRef.value?.$el as HTMLElement | null | undefined;
    const box = fitRef.value;
    const compact = box?.querySelector<HTMLTableElement>('table.sheet-compact-only') ?? null;

    if (!onePage.value || !root || box === null || compact === null) {
        fit.value = 1;
        notice.value = null;

        return;
    }

    const usable = usableAreaPx('A4', 'landscape');
    const rootStyle = getComputedStyle(root);
    const padX = parseFloat(rootStyle.paddingLeft) + parseFloat(rootStyle.paddingRight);
    const padTop = parseFloat(rootStyle.paddingTop);
    const padBottom = parseFloat(rootStyle.paddingBottom);
    const previousRootWidth = root.style.width;

    root.classList.add('pauta-measuring');
    root.style.width = `${usable.width + (Number.isFinite(padX) ? padX : 0)}px`;

    const tableWidth = compact.offsetWidth;
    const rootRect = root.getBoundingClientRect();
    const fitRect = box.getBoundingClientRect();
    const headerHeight = fitRect.top - rootRect.top - (Number.isFinite(padTop) ? padTop : 0);
    const footerHeight = rootRect.bottom - fitRect.bottom - (Number.isFinite(padBottom) ? padBottom : 0);
    const tableHeight = fitRect.height;

    root.style.width = previousRootWidth;
    root.classList.remove('pauta-measuring');

    const result = fitToPage({
        tableWidth,
        tableHeight,
        headerHeight,
        footerHeight,
        slack: SAFETY_PX,
        usable,
    });

    fit.value = result.scale;
    notice.value = fitNotice(result);
}

onMounted(() => {
    // Lido só no browser: no servidor não há armazenamento, e um valor diferente
    // do servido daria uma hidratação desencontrada.
    onePage.value = rememberedOnePage();
    void nextTick(measure);
});

// Tudo o que muda o que vai para o papel muda a escala.
watch(
    [onePage, showQuantitative, showDomainDetail, showWarnings, showSelfAssessment, showElements, () => props.sheet],
    () => void nextTick(measure),
);

function print(): void {
    measure();
    void nextTick(() => window.print());
}

// ------------------------------------------------------------ guardar pauta
//
// O título e a data são SUGESTÕES editáveis. O título vem da configuração
// temporal do próprio período («Semestre — 1.º Semestre»), nunca de uma
// palavra escrita à mão no código; a data é validada no servidor contra o
// `starts_on`/`ends_on` do período, e os limites são mostrados aqui para que o
// professor não seja recusado só depois de carregar no botão.

// Abre já aberto quando a ligação «Consolidar» de um aviso ou do Histórico o pediu.
const showSaveForm = ref(props.saveDefaults?.consolidating != null);

const saveForm = useForm({
    moment_label: props.saveDefaults?.moment_label ?? '',
    effective_at: props.saveDefaults?.effective_at ?? '',
    // QUAL DOS DOIS MOMENTOS se está a guardar. Viaja separado do título porque
    // o título é editável e pode acabar a dizer qualquer coisa; a identidade
    // pedagógica do momento não muda por alguém a reescrever (§21).
    moment: props.moment ?? 'final',
    // «Consolidar também» o outro final; só viaja quando a caixa é oferecida.
    consolidate_also: true,
    // O INTERVALO PRÓPRIO de um momento personalizado; só viaja quando «Definir
    // intervalo de datas» está marcado.
    interval_starts_on: '',
    interval_ends_on: '',
});

/** Se o momento personalizado leva as suas próprias datas (só com «Outro…»). */
const useInterval = ref(false);

/** O título do outro final a consolidar na mesma operação; null quando o servidor não o oferece. */
const companionTitle = computed<string | null>(() =>
    saveForm.moment === 'final' ? (props.saveDefaults?.companion_titles?.[saveForm.moment_label] ?? null) : null,
);

// ---------------------------------------------------- o título é uma escolha
//
// O CAMPO DEIXOU DE SER UMA CAIXA EM BRANCO. Os títulos que uma pauta guardada
// costuma ter são os momentos estruturais do ano, e escrevê-los à mão de cada
// vez é como um histórico acaba com «1º semestre», «1.o Semestre» e «Semestre 1»
// a designarem o mesmo momento (§20). A lista sai da configuração do ano — nada
// aqui sabe o que é um semestre.
//
// «Outro…» CONTINUA A EXISTIR, e é o que torna a lista aceitável: uma pauta
// guardada para uma reunião, para um conselho de turma ou para um encarregado de
// educação não é nenhum dos momentos estruturais, e obrigá-la a chamar-se «1.º
// Semestre» seria pior do que não haver lista nenhuma (§22).
//
// E O TÍTULO É SÓ UM TÍTULO. Qual dos dois momentos estruturais está a ser
// guardado viaja em `moment`, à parte, e a data em `effective_at`: escolher um
// título não muda nenhuma das duas (§22).

const OTHER = '__other__';

const structuralTitles = computed(() => props.saveDefaults?.moment_titles ?? []);

/** Abre no momento estrutural em que o professor está; «Outro…» só se lá não estiver. */
const titleChoice = ref(
    structuralTitles.value.includes(props.saveDefaults?.moment_label ?? '')
        ? (props.saveDefaults?.moment_label ?? '')
        : OTHER,
);

const usesCustomTitle = computed(() => titleChoice.value === OTHER);

function chooseTitle(value: string): void {
    titleChoice.value = value;

    // O intervalo é só de um título personalizado: sai com a escolha de um estrutural.
    if (value !== OTHER) {
        useInterval.value = false;
    }

    // Ao escolher «Outro…» o campo abre VAZIO em vez de trazer o título
    // estrutural anterior: um campo pré-preenchido com «1.º Semestre» convida a
    // guardar exatamente isso, que é o oposto de ter escolhido «Outro…».
    saveForm.moment_label = value === OTHER ? '' : value;
}

// A ligação «Consolidar» navega para esta mesma página (outra unidade, outro
// separador, outro título): o formulário acompanha o que o servidor sugere em
// vez de ficar com os valores da visita anterior.
watch(
    () => [props.saveDefaults?.period_ulid, props.saveDefaults?.moment_label, props.moment, props.saveDefaults?.consolidating],
    () => {
        saveForm.moment_label = props.saveDefaults?.moment_label ?? '';
        saveForm.effective_at = props.saveDefaults?.effective_at ?? '';
        saveForm.moment = props.moment ?? 'final';
        saveForm.consolidate_also = true;
        saveForm.interval_starts_on = '';
        saveForm.interval_ends_on = '';
        useInterval.value = false;
        titleChoice.value = structuralTitles.value.includes(saveForm.moment_label) ? saveForm.moment_label : OTHER;

        if (props.saveDefaults?.consolidating) {
            showSaveForm.value = true;
        }
    },
);

const canSave = computed(
    () => props.canConsolidate !== false && props.saveDefaults !== null && props.saveDefaults !== undefined && props.sheet !== null,
);

/** Um observador vê a pauta, mas não a guarda: em vez do botão, uma nota. */
const observerOnly = computed(() => props.canConsolidate === false && props.sheet !== null);

/** Uma unidade que ainda não começou não tem nada para guardar: em vez do formulário, uma nota. */
const unitStarted = computed(() => props.saveDefaults?.unit_started !== false);

/** O título escolhido designa uma pauta própria, e não o final estrutural (intervalo próprio). */
const isOwnInterval = computed(() => useInterval.value && usesCustomTitle.value);

/** O final que se vai guardar já está consolidado: retifica-se no histórico, não se duplica. */
const alreadyConsolidated = computed(
    () =>
        saveForm.moment === 'final' &&
        !isOwnInterval.value &&
        (props.saveDefaults?.consolidated_titles ?? []).includes(saveForm.moment_label),
);

/** O final de uma unidade que ainda não terminou: guardar é confirmá-lo antecipadamente. */
const closingEarly = computed(
    () =>
        saveForm.moment === 'final' &&
        !isOwnInterval.value &&
        !alreadyConsolidated.value &&
        props.saveDefaults?.final_closes === false &&
        [props.saveDefaults.final_title, props.saveDefaults.year_final_title].includes(saveForm.moment_label),
);

/** N2: o primeiro «Consolidar…» só abre a confirmação, que diz a consequência; só «Sim, consolidar» envia. */
const confirmingSave = ref(false);

const momentTitleForConfirmation = computed(() => (saveForm.moment_label || props.saveDefaults?.moment_label || '').trim() || 'este momento');

/**
 * M3 (revisão da #498): TODOS os momentos que a operação consolida — o escolhido e, com a caixa marcada, o outro
 * final —, cada um com a sua consequência dita na confirmação.
 */
const momentsToConsolidate = computed<string[]>(() => [
    momentTitleForConfirmation.value,
    ...(companionTitle.value !== null && saveForm.consolidate_also ? [companionTitle.value] : []),
]);

const confirmYesButton = ref<HTMLButtonElement | null>(null);
const consolidateSubmitButton = ref<HTMLButtonElement | null>(null);

function requestSave(): void {
    if (alreadyConsolidated.value) {
        return;
    }

    confirmingSave.value = true;
    // O botão que tinha o foco desaparece: o foco passa para a decisão que a confirmação pede.
    void nextTick(() => confirmYesButton.value?.focus());
}

function cancelConfirmation(): void {
    confirmingSave.value = false;
    void nextTick(() => consolidateSubmitButton.value?.focus());
}

function confirmSave(): void {
    if (alreadyConsolidated.value) {
        confirmingSave.value = false;

        return;
    }

    confirmingSave.value = false;
    submitSave();
}

// A confirmação pertence ao formulário aberto para ESTE momento: fechar o formulário ou mudar de unidade apaga-a.
watch(showSaveForm, (open) => {
    if (!open) {
        confirmingSave.value = false;
    }
});
watch(() => selectedPeriod.value?.ulid, () => {
    confirmingSave.value = false;
});

function submitSave(): void {
    if (!props.saveDefaults) {
        return;
    }

    saveForm
        .transform((data) => {
            const { consolidate_also: also, interval_starts_on: from, interval_ends_on: until, ...rest } = data;

            // Com intervalo, a data de referência é a data final e não se envia em duplicado.
            if (useInterval.value && usesCustomTitle.value) {
                return { moment_label: rest.moment_label, moment: rest.moment, interval_starts_on: from, interval_ends_on: until };
            }

            return companionTitle.value !== null && also ? { ...rest, consolidate_also: true } : rest;
        })
        .post(`/classes/${props.schoolClass.ulid}/pauta-avaliacao/${props.saveDefaults.period_ulid}/guardar`, {
            preserveScroll: true,
        });
}
</script>

<template>
    <Head :title="`Pauta de Avaliação — ${schoolClass.label}`" />

    <div class="space-y-4 p-4">
        <div class="print-hide flex flex-wrap items-center justify-between gap-3">
            <div>
                <Heading
                    :title="`Pauta de Avaliação — ${schoolClass.label}`"
                    :description="
                        selectedPeriod
                            ? `${schoolClass.subject} · ${selectedPeriod.moment_label}`
                            : schoolClass.subject
                    "
                />
                <div class="flex flex-wrap gap-x-3 gap-y-1 text-sm">
                    <Link :href="`/classes/${schoolClass.ulid}`" class="text-muted-foreground hover:underline">
                        ← Voltar à turma
                    </Link>
                    <!-- A decisão e a leitura da MESMA turma e do mesmo período,
                         a um clique da pauta (E11). -->
                    <Link
                        :href="`/classes/${schoolClass.ulid}/classifications${selectedPeriod ? `/${selectedPeriod.ulid}` : ''}`"
                        class="text-primary hover:underline inline-flex min-h-11 items-center md:min-h-0"
                        data-test="link-classifications"
                    >
                        Classificações →
                    </Link>
                    <Link
                        :href="`/classes/${schoolClass.ulid}/results/estatistica${selectedPeriod ? `/${selectedPeriod.ulid}` : ''}`"
                        class="text-primary hover:underline inline-flex min-h-11 items-center md:min-h-0"
                        data-test="link-analysis"
                    >
                        Análise da turma →
                    </Link>
                </div>
            </div>

            <!-- OS MOMENTOS ESTRUTURAIS DO ANO, na ordem em que se vivem: o
                 intercalar de cada unidade temporal imediatamente ANTES do
                 respetivo final. É o servidor que os ordena e nomeia, a partir
                 da configuração real — nada aqui sabe o que é um semestre
                 (§19). E são só estes: outras pautas guardadas, exportações
                 repetidas ou títulos personalizados vivem no Histórico, não
                 num separador cada (§20).

                 Um separador intercalar fica visualmente mais leve do que o
                 final: são momentos de peso pedagógico diferente, e a barra
                 diz isso sem uma legenda. -->
            <nav
                v-if="periods.length"
                class="flex flex-wrap gap-1"
                aria-label="Momentos de avaliação"
            >
                <button
                    v-for="period in periods"
                    :key="`${period.ulid}-${period.moment}`"
                    type="button"
                    class="rounded-md border px-3 py-1.5 text-sm"
                    :class="[
                        period.selected
                            ? 'border-primary bg-primary text-primary-foreground'
                            : 'border-border hover:bg-muted/40',
                        !period.selected && period.moment === 'interim' ? 'border-dashed text-muted-foreground' : '',
                    ]"
                    :title="period.moment_label"
                    :aria-current="period.selected ? 'page' : undefined"
                    @click="selectMoment(period)"
                >
                    {{ period.label }}
                </button>
            </nav>
        </div>

        <div class="print-hide flex flex-wrap items-center gap-3">
            <!-- N2 (revisão crítica): o verbo diz o que acontece — CONSOLIDAR o momento, numa fotografia
                 imutável —, e não «guardar», o verbo mais banal da aplicação. Secundário: não é o passo
                 seguinte de todos os dias. A ação é a mesma. -->
            <button
                v-if="canSave && unitStarted"
                type="button"
                class="rounded-md border border-primary px-3 py-1.5 text-sm font-medium text-primary hover:bg-primary/10"
                data-testid="open-consolidate"
                data-exp-emphasis="tonal"
                @click="showSaveForm = !showSaveForm"
            >
                Consolidar este momento…
            </button>
            <p v-else-if="observerOnly" class="text-sm text-muted-foreground" data-testid="observer-cannot-consolidate">
                <template v-if="classArchived === true">
                    Esta turma está arquivada: pode consultar e exportar, mas não guardar nem consolidar. Para isso,
                    reative a turma.
                </template>
                <template v-else>
                    Como observador desta turma pode consultar, mas não consolidar momentos de avaliação.
                </template>
            </p>
            <p v-else-if="canSave" class="text-sm text-muted-foreground" data-testid="unit-not-started">
                Esta unidade ainda não começou; não há nada para guardar.
            </p>
            <!-- «Preparar fecho» ABRE UMA LEITURA, não uma ação: o que está
                 completo, o que merece um olhar, o que não se aplica. Nada
                 aqui fecha, bloqueia ou decide — avisar, nunca impedir. -->
            <!-- O NÚMERO SOZINHO NÃO DIZIA DE QUÊ. «Preparar fecho [1]» podia
                 ser um passo de um assistente, um contador de pautas ou um
                 aviso; a palavra «ponto» diz o que se conta, e o texto
                 acessível diz o que fazer com ele. Zero pendências não mostra
                 contador nenhum — «0» é ruído onde não há nada a verificar. -->
            <button
                v-if="readiness"
                type="button"
                class="inline-flex items-center gap-2 rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40"
                :aria-expanded="showReadiness"
                :aria-label="readinessLabel"
                aria-controls="preparacao-do-fecho"
                data-exp-emphasis="primary"
                @click="showReadiness = !showReadiness"
            >
                <ListChecks class="size-4" />
                Preparar fecho
                <span
                    v-if="readiness.summary.attention_count > 0"
                    class="rounded-full bg-amber-100 px-1.5 text-xs font-medium whitespace-nowrap text-amber-800"
                >
                    · {{ readiness.summary.attention_count }}
                    {{ readiness.summary.attention_count === 1 ? 'ponto' : 'pontos' }}
                </span>
            </button>
            <ExpDisclosure label="Exportar e imprimir">
                <!-- NÃO EXPORTA JÁ. Abre a etapa de preparação: carregar a grelha,
                     ver o que vai ser escrito, e só depois confirmar. Uma grelha
                     subtilmente errada seria enviada à escola sem ninguém dar por
                     isso — a revisão é o ponto. -->
                <Link
                    v-if="canExportToInovar && selectedPeriod"
                    :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/inovar/${selectedPeriod.ulid}${momentQuery(selectedMoment)}`"
                    class="rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40"
                >
                    Preparar exportação para o Inovar
                </Link>
                <!-- UM FICHEIRO DE DADOS, não a folha impressa nem a grelha do
                     Inovar. Leva SEMPRE tudo — todos os domínios, o quantitativo, as
                     apreciações, o global e o nível atribuído — independentemente
                     dos toggles «Mostrar:» aqui em baixo, que são só apresentação e
                     nem sequer chegam ao servidor. Um `<a>`, não um `<Link>`: uma
                     resposta de ficheiro não volta por uma visita Inertia. -->
                <a
                    v-if="sheet && selectedPeriod"
                    :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/csv/${selectedPeriod.ulid}`"
                    class="inline-flex items-center gap-2 rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40"
                >
                    <Download class="size-4" /> Exportar CSV (Excel em português)
                </a>
                <!-- A ALTERNATIVA: o CSV convencional (vírgula e ponto decimal), para
                     ferramentas que não são o Excel em português. Só a formatação
                     muda; os valores são os mesmos. -->
                <a
                    v-if="sheet && selectedPeriod"
                    :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/csv/${selectedPeriod.ulid}?formato=convencional`"
                    class="inline-flex items-center gap-1 px-1 py-1.5 text-xs text-muted-foreground underline-offset-2 hover:underline"
                >
                    CSV convencional (separador vírgula)
                </a>
                <!-- O MESMO ESTADO, EM EXCEL. Ficheiro do Lapispro — com título,
                     contexto e as cores dos domínios — e não a grelha do Inovar.
                     Exporta a pauta de HOJE; o histórico exporta o momento que ficou
                     guardado, e as duas origens nunca se cruzam. -->
                <a
                    v-if="sheet && selectedPeriod"
                    :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/xlsx/${selectedPeriod.ulid}`"
                    class="inline-flex items-center gap-2 rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40"
                >
                    <Download class="size-4" /> Exportar Excel
                </a>
                <button
                    v-if="sheet"
                    type="button"
                    class="inline-flex items-center gap-2 rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40"
                    @click="print"
                >
                    <Printer class="size-4" /> Imprimir
                </button>
                <!-- A disposição do PAPEL, ao lado do botão que o produz. Um seletor
                     e não uma caixa: as caixas desta página são os toggles do ecrã,
                     e isto não muda nada no ecrã. -->
                <label v-if="sheet" class="flex items-center gap-1.5 text-sm">
                    <span class="text-xs font-medium text-muted-foreground">Disposição</span>
                    <NativeSelect
                        id="pauta-print-layout"
                        class="min-h-9"
                        :model-value="onePage ? 'one_page' : 'screen'"
                        @update:model-value="setOnePage"
                    >
                        <option value="one_page">Numa página</option>
                        <option value="screen">Como no ecrã</option>
                    </NativeSelect>
                </label>
                <p v-if="notice" data-fit-notice class="text-xs text-muted-foreground" role="status">{{ notice }}</p>
                <p v-if="showElements && elementsAvailable && onePage" data-elements-print-notice class="text-xs text-muted-foreground" role="status">
                    Na disposição «Numa página» os elementos de avaliação não saem no papel; escolha «Como no ecrã» para os imprimir.
                </p>
                <!-- A GRELHA PARA IMPRIMIR, composta no servidor: o resultado calculado, a
                     proposta, o nível atribuído e o seu estado, cada um na sua coluna. É
                     outra coisa que o «Imprimir» ao lado, que sai como o ecrã está. -->
                <Link
                    v-if="sheet && selectedPeriod"
                    :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/impressao/${selectedPeriod.ulid}${momentQuery(selectedMoment)}`"
                    class="inline-flex items-center gap-2 rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40"
                >
                    <Printer class="size-4" /> Grelha para imprimir
                </Link>
                <!-- O PACOTE DE REUNIÃO: um ZIP de folhas de Excel com a Pauta deste
                     período e dos anteriores, o Quadro Síntese e a grelha de cada
                     elemento de avaliação do ano até aqui (a avaliação é contínua),
                     para consultar numa reunião sem depender da rede da escola. Um `<a>`, não um `<Link>`: a resposta é um ficheiro e
                     não volta por uma visita Inertia. Leva o período e o momento que
                     estão no ecrã, como a grelha para imprimir; o que entra decide-o
                     o servidor e diz-o no LEIA-ME. -->
                <a
                    v-if="sheet && selectedPeriod"
                    :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/pacote-reuniao/${selectedPeriod.ulid}${momentQuery(selectedMoment)}`"
                    class="inline-flex items-center gap-2 rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40"
                    title="Descarrega um ZIP, em Excel, com a Pauta deste período e dos períodos anteriores do ano letivo, o Quadro Síntese e a grelha de cada elemento de avaliação até aqui, para consultar numa reunião sem Internet. É uma cópia de hoje: não se atualiza."
                >
                    <PackageOpen class="size-4" /> Preparar reunião
                </a>
            </ExpDisclosure>
            <Link
                :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/historico`"
                class="rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40"
            >
                Histórico
            </Link>
        </div>

        <!-- OS MOMENTOS FORMAIS por consolidar desta unidade: só informação,
             derivada do calendário. Nada se cria por abrir a pauta. -->
        <FormalMomentNotice v-if="formalMoments?.length" :moments="formalMoments" :can-consolidate="canConsolidate !== false" />

        <form
            v-if="canSave && unitStarted && showSaveForm"
            class="print-hide space-y-3 rounded-lg border border-border bg-muted/10 px-4 py-3"
            @submit.prevent="requestSave"
        >
            <p class="text-sm text-muted-foreground">
                Consolidar cria uma fotografia imutável desta pauta. O que estiver no ecrã fica registado tal como
                está agora — alterações posteriores às notas ou às classificações não mexem no que foi consolidado.
            </p>
            <p class="text-sm text-muted-foreground" data-testid="save-consolidates">
                Consolidar fixa este momento e preserva as duas leituras — a do período e a acumulada do ano. Não
                fecha a avaliação: pode continuar a trabalhar, e retificar o momento mais tarde, com motivo.
            </p>

            <div class="grid gap-3 sm:grid-cols-2">
                <div class="space-y-1">
                    <label for="moment-title" class="text-sm font-medium">Título do momento</label>
                    <select
                        id="moment-title"
                        :value="titleChoice"
                        class="w-full rounded-md border border-border bg-background px-3 py-1.5 text-sm"
                        @change="chooseTitle(($event.target as HTMLSelectElement).value)"
                    >
                        <option v-for="title in structuralTitles" :key="title" :value="title">{{ title }}</option>
                        <option :value="OTHER">Outro…</option>
                    </select>
                    <!-- O campo livre só aparece depois de alguém pedir «Outro…»:
                         antes disso não há nada para escrever, e um campo vazio
                         ao lado de uma lista convida a preencher os dois. -->
                    <input
                        v-if="usesCustomTitle"
                        id="moment-label"
                        v-model="saveForm.moment_label"
                        type="text"
                        maxlength="200"
                        required
                        placeholder="Ex.: Conselho de Turma — dezembro"
                        aria-label="Título do momento"
                        class="w-full rounded-md border border-border bg-background px-3 py-1.5 text-sm"
                    />
                    <p class="text-xs text-muted-foreground">
                        O título é o nome desta fotografia no histórico. Não altera o momento que está a ser guardado
                        (<strong>{{ selectedPeriod?.moment_label ?? '—' }}</strong>) nem a data de referência.
                    </p>
                    <InputError :message="saveForm.errors.moment_label" />
                </div>

                <div v-if="!(useInterval && usesCustomTitle)" class="space-y-1">
                    <label for="effective-at" class="text-sm font-medium">Data de referência</label>
                    <input
                        id="effective-at"
                        v-model="saveForm.effective_at"
                        type="date"
                        required
                        :min="saveDefaults?.starts_on"
                        :max="saveDefaults?.ends_on"
                        class="w-full rounded-md border border-border bg-background px-3 py-1.5 text-sm"
                    />
                    <p v-if="saveDefaults" class="text-xs text-muted-foreground">
                        Entre {{ saveDefaults.starts_on }} e {{ saveDefaults.ends_on }}.
                    </p>
                    <InputError :message="saveForm.errors.effective_at" />
                </div>
            </div>

            <!-- O INTERVALO PRÓPRIO: só um momento personalizado o tem. Sem ele, usa a
                 unidade em que é guardado, como sempre. -->
            <div v-if="usesCustomTitle" class="space-y-2" data-testid="custom-interval">
                <label class="flex min-h-11 items-center gap-2 text-sm md:min-h-0">
                    <input v-model="useInterval" type="checkbox" class="size-4" data-testid="custom-interval-toggle" />
                    <span>Definir intervalo de datas</span>
                </label>

                <div v-if="useInterval" class="space-y-2">
                    <div class="grid gap-3 sm:grid-cols-2">
                        <div class="space-y-1">
                            <label for="interval-starts-on" class="text-sm font-medium">De</label>
                            <input
                                id="interval-starts-on"
                                v-model="saveForm.interval_starts_on"
                                type="date"
                                required
                                :min="saveDefaults?.year_starts_on"
                                :max="saveDefaults?.year_ends_on"
                                class="min-h-11 w-full rounded-md border border-border bg-background px-3 py-1.5 text-sm md:min-h-9"
                            />
                            <InputError :message="saveForm.errors.interval_starts_on" />
                        </div>
                        <div class="space-y-1">
                            <label for="interval-ends-on" class="text-sm font-medium">Até</label>
                            <input
                                id="interval-ends-on"
                                v-model="saveForm.interval_ends_on"
                                type="date"
                                required
                                :min="saveForm.interval_starts_on || saveDefaults?.year_starts_on"
                                :max="saveDefaults?.interval_max_ends_on ?? saveDefaults?.year_ends_on"
                                class="min-h-11 w-full rounded-md border border-border bg-background px-3 py-1.5 text-sm md:min-h-9"
                            />
                            <InputError :message="saveForm.errors.interval_ends_on" />
                        </div>
                    </div>
                    <p class="text-xs text-muted-foreground" data-testid="custom-interval-help">
                        A leitura circunscrita considera só os elementos aplicados entre estas datas. A leitura acumulada
                        vai do início do ano até à data final.
                    </p>
                    <p class="text-xs text-muted-foreground">
                        A data de referência passa a ser a data final. Este momento é sempre personalizado: não substitui
                        o intercalar nem o final de nenhuma unidade.
                    </p>
                </div>
            </div>

            <p
                v-if="alreadyConsolidated"
                class="rounded-md border border-sky-300 bg-sky-50 px-3 py-2 text-sm text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200"
                data-testid="already-consolidated"
            >
                <TriangleAlert class="mr-1 inline size-4 align-[-3px]" aria-hidden="true" />Este momento já está consolidado. Para o atualizar, retifique-o no
                <Link :href="`/classes/${schoolClass.ulid}/pauta-avaliacao/historico`" class="font-medium underline">histórico da pauta</Link>.
            </p>
            <p
                v-if="closingEarly"
                class="rounded-md border border-border bg-muted/30 px-3 py-2 text-sm text-muted-foreground"
                data-testid="closing-early"
            >
                A unidade ainda não terminou: está a consolidar o momento final antecipadamente.
            </p>

            <label v-if="companionTitle" class="flex items-start gap-2 text-sm" data-testid="consolidate-also">
                <input v-model="saveForm.consolidate_also" type="checkbox" class="mt-1 size-4" />
                <span>
                    Consolidar também «{{ companionTitle }}»
                    <span class="block text-xs text-muted-foreground">
                        São dois momentos distintos, cada um com as suas duas pautas, guardados na mesma operação.
                    </span>
                </span>
            </label>

            <!-- N2: antes de consolidar, a consequência dita por palavras e uma confirmação expressa. -->
            <div
                v-if="confirmingSave"
                role="alertdialog"
                aria-labelledby="confirm-consolidate-title"
                class="space-y-2 rounded-md border border-sky-300 bg-sky-50 px-3 py-2 text-sm text-sky-900 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-200"
                data-testid="confirm-consolidate"
            >
                <p id="confirm-consolidate-title" class="font-medium">
                    Consolidar {{ momentsToConsolidate.map((title) => `«${title}»`).join(' e ') }}?
                </p>
                <ul class="list-disc space-y-1 pl-5" data-testid="confirm-consolidate-moments">
                    <li v-for="title in momentsToConsolidate" :key="title">
                        «{{ title }}»: fica registada uma fotografia imutável da pauta, com a leitura do período e a
                        acumulada do ano; depois, só se altera por retificação, com motivo.
                    </li>
                </ul>
                <p>
                    Pode continuar a trabalhar: consolidar não fecha a avaliação.
                    <template v-if="closingEarly"> A unidade ainda não terminou: está a consolidar antecipadamente.</template>
                </p>
                <div class="flex flex-wrap gap-2">
                    <button
                        ref="confirmYesButton"
                        type="button"
                        :disabled="saveForm.processing || alreadyConsolidated"
                        class="inline-flex min-h-11 items-center rounded-md border border-primary bg-primary px-3 py-1.5 text-sm font-medium text-primary-foreground disabled:opacity-60 md:min-h-9"
                        data-testid="confirm-consolidate-yes"
                        @click="confirmSave"
                    >
                        {{ saveForm.processing ? 'A consolidar…' : 'Sim, consolidar' }}
                    </button>
                    <button
                        type="button"
                        class="inline-flex min-h-11 items-center rounded-md border border-border bg-background px-3 py-1.5 text-sm hover:bg-muted/40 md:min-h-9"
                        @click="cancelConfirmation"
                    >
                        Voltar
                    </button>
                </div>
            </div>

            <div v-else class="flex gap-2">
                <button
                    ref="consolidateSubmitButton"
                    type="submit"
                    :disabled="saveForm.processing || alreadyConsolidated"
                    class="inline-flex min-h-11 items-center rounded-md border border-primary bg-primary px-3 py-1.5 text-sm font-medium text-primary-foreground disabled:opacity-60 md:min-h-9"
                >
                    Consolidar…
                </button>
                <button
                    type="button"
                    class="inline-flex min-h-11 items-center rounded-md border border-border px-3 py-1.5 text-sm hover:bg-muted/40 md:min-h-9"
                    @click="showSaveForm = false"
                >
                    Cancelar
                </button>
            </div>
        </form>

        <!-- Fora do papel, como todos os controlos: a preparação é leitura de
             trabalho, não parte da pauta impressa. -->
        <EvaluationSheetReadinessPanel
            v-if="readiness && showReadiness && selectedPeriod"
            :readiness="readiness"
            :class-ulid="schoolClass.ulid"
            :period-ulid="selectedPeriod.ulid"
            class="print-hide"
        />

        <!-- SÓ PERCENTAGENS, E PORQUÊ. Uma escala sem níveis com bandas (0 a 20,
             percentagem, personalizada de intervalo) não tem menção nenhuma a
             mostrar — a pauta não esconde nada, não há nada. A nota diz isso e
             aponta para onde se resolve. Fora do papel e nunca numa fotografia. -->
        <p
            v-if="sheet && schoolClass.has_profile && !scaleHasMentions"
            data-test="no-mentions-note"
            class="print-hide rounded-lg border border-sky-300 bg-sky-50 px-4 py-2 text-sm text-sky-900 dark:border-sky-900 dark:bg-sky-950/40 dark:text-sky-200"
        >
            Esta escala<template v-if="schoolClass.scale_name"> («{{ schoolClass.scale_name }}»)</template> não tem
            menções qualitativas, por isso a pauta mostra só percentagens. Para ter Suficiente, Bom…, edite o
            perfil de avaliação e escolha a «Escala 1 a 5».
            <Link v-if="schoolClass.profile_edit_url" :href="schoolClass.profile_edit_url" class="ml-1 font-medium underline">
                Abrir o perfil
            </Link>
        </p>

        <!-- Controlos de visualização: só apresentação, nunca alteram os dados
             recebidos do servidor. Fora do papel — o que eles decidem já está
             decidido no que sai impresso. -->
        <EvaluationSheetViewControls
            v-model:show-quantitative="showQuantitative"
            v-model:show-domain-detail="showDomainDetail"
            v-model:show-warnings="showWarnings"
            v-model:show-self-assessment="showSelfAssessment"
            v-model:show-elements="showElements"
            :self-assessment-available="selfAssessmentAvailable"
            :elements-available="elementsAvailable"
            class="print-hide"
        />

        <!-- O que vai para o papel, e só isto. -->
        <PrintableDocument
            ref="printDocumentRef"
            orientation="landscape"
            compact
            :fit="fit"
            :data-one-page="onePage ? 'true' : 'false'"
            class="pauta-print space-y-3"
        >
            <!-- O cabeçalho que a folha impressa precisa e o ecrã já mostra
                 noutro sítio: turma, disciplina, o período com a sua
                 terminologia própria («Semestre», «Período»…) — nunca uma
                 palavra fixa no código — e a data em que foi impressa. -->
            <div class="pauta-paper-header hidden print:block">
                <h1 class="text-lg font-semibold">Pauta de Avaliação — {{ schoolClass.label }}</h1>
                <p class="text-sm">{{ schoolClass.subject }} · {{ schoolClass.academic_year }}</p>
                <!-- QUE MOMENTO é este, por inteiro. Numa folha impressa não há
                     separador selecionado a que recorrer, e «1.º Semestre» num
                     papel tirado a meio do semestre seria a folha a dizer que
                     fechava o que não fechou. -->
                <p v-if="selectedPeriod" class="text-sm">
                    {{ selectedPeriod.moment_label }}
                </p>
                <p class="text-xs">Impresso em {{ printedOn }}</p>
            </div>

            <FinalUnitNotice
                v-if="(proposalFromContinuous || isFinalUnit) && selectedMoment === 'final' && sheet !== null && sheet.students.length > 0"
                class="print:hidden"
                :period-label="selectedPeriod?.label"
                :closes-the-year="isFinalUnit"
            />

            <ProfileRequirementResolver
                v-if="!schoolClass.has_profile"
                class="print:hidden"
                :class-ulid="schoolClass.ulid"
                :class-label="schoolClass.label"
                consequence="não há pauta a mostrar"
                :return-label="`Voltar à pauta de ${schoolClass.label}`"
            />

            <ClassReadingEmptyState
                v-else-if="sheet === null || sheet.students.length === 0"
                :class-ulid="schoolClass.ulid"
                :has-periods="periods.length > 0"
                :icon="Table2"
                secondary
            />

            <!-- O que se encolhe para caber numa página é SÓ a grelha (e a
                 legenda das siglas que vive dentro dela); o cabeçalho e as
                 notas ficam ao tamanho natural. -->
            <div v-else ref="fitRef" class="document-print-fit">
                <EvaluationSheetTable
                    :domains="sheet.domains"
                    :students="sheet.students"
                    :show-quantitative="showQuantitative"
                    :show-domain-detail="showDomainDetail"
                    :show-warnings="showWarnings"
                    :show-self-assessment="showSelfAssessment && selfAssessmentAvailable"
                    :show-elements="showElements && elementsAvailable"
                    :scale-bands="scaleBands"
                    :decidable="canDecideHere"
                    :print-compact="onePage"
                    @decide="openDecision"
                    @decide-domain="openDomainDecision"
                />
            </div>

            <!-- Em «Numa página» este parágrafo fica no ecrã e sai do papel: a
                 legenda das siglas, dentro da grelha, diz o que a folha precisa. -->
            <ExpDisclosure label="Como ler esta pauta" variant="note">
                <p class="pauta-screen-only text-xs text-muted-foreground print:text-black">
                    "—" significa sem elementos, nunca zero. O ícone de aviso assinala cobertura parcial ou a ausência de
                    elementos avaliados — passe o rato ou o foco por cima para ver o detalhe. A apreciação de cada
                    <strong>domínio</strong> é a proposta do Lapispro, e ela <strong>vigora</strong> enquanto o professor
                    não a alterar: não há nada a aprovar. Quando ele a altera, prevalece a <strong>decisão</strong> dele —
                    a negrito e marcada com «prof.» — e o valor quantitativo calculado não muda. Clique numa apreciação
                    para a alterar, ou para a devolver à proposta. O <strong>nível atribuído</strong> é outra coisa: é a
                    decisão formal do professor, e enquanto ela não for tomada a proposta fica em itálico com o botão
                    «Atribuir» ao lado. A decisão é sempre sua e pode ser
                    alterada a qualquer momento — guardar, exportar ou ter histórico não a fecham. Com os
                    <strong>valores quantitativos</strong> desligados, as apreciações aparecem pela menção da escala
                    («Bom») em vez do código («4»); o código continua no texto de cada célula. A <strong>cor</strong> vem
                    da posição do nível na escala — o nível positivo mais alto é verde, os outros positivos são azuis ou
                    âmbar e um nível negativo fica em cinzento neutro —, nunca do número que ele tem, e nunca é a única informação: o nível está escrito e a frase inteira está no texto de cada
                    célula.
                    <template v-if="showElements && elementsAvailable">
                        Com <strong>Elementos de avaliação</strong> ligado (e com os valores quantitativos e o detalhe por
                        domínio visíveis), cada domínio lista os instrumentos que entraram no seu cálculo, com a percentagem
                        obtida em cada um e, para os que não contaram, o motivo — a soma dos pontos dos elementos contados é
                        o quantitativo do domínio. Passe o rato ou o foco por cima de um elemento para ver os pontos e o
                        peso efetivo.
                    </template>
                </p>
            </ExpDisclosure>

            <!-- A LEGENDA DO «A». Um «A4» em expoente ao lado de uma apreciação
                 é ilegível para quem nunca viu a convenção, e o `title` só chega
                 a quem passa o rato por cima (§37). A frase fica visível sempre
                 que a autoavaliação estiver ligada, e desaparece com ela. -->
            <p
                v-if="showSelfAssessment && selfAssessmentAvailable"
                class="pauta-screen-only text-xs text-muted-foreground print:text-black"
            >
                <strong>A1</strong>, <strong>A2</strong>, <strong>A3</strong>… em expoente são a
                <strong>autoavaliação do aluno</strong> nesse domínio — o «A» é de autoavaliação e o número é o nível
                que o próprio aluno se atribuiu na escala<template v-if="schoolClass.scale_name">{{ ' ' }}{{ schoolClass.scale_name }}</template>. É informação de apoio: não entra em cálculo nenhum e
                nunca determina a classificação.
            </p>
        </PrintableDocument>

        <!-- Fora da folha impressa e fora da grelha: um diálogo é trabalho, não
             parte da pauta. Abre pela ação da coluna final e escreve pelo
             caminho canónico. -->
        <EvaluationSheetDecisionDialog
            v-if="sheet"
            :student="editing"
            :decision="decision"
            :domains="sheet.domains"
            :saving="saving"
            :error="decisionError"
            :is-final-unit="isFinalUnit"
            :proposal-from-continuous="proposalFromContinuous"
            @close="closeDecision"
            @save="postDecision"
            @use-proposal="postDecision({ final_scale_level_id: null, final_value: null })"
        />

        <!-- A apreciação de um domínio, decidida a partir da própria célula. -->
        <EvaluationSheetDomainDecisionDialog
            v-if="sheet"
            :student="editingDomain?.student ?? null"
            :domain="editingDomain?.domain ?? null"
            :decision="decision"
            :saving="savingDomain"
            :error="domainDecisionError"
            @close="closeDomainDecision"
            @save="postDomainDecision"
        />
    </div>
</template>

<style>
/* Imprimir SÓ a pauta, a partir deste mesmo ecrã — sem página paralela (§5).
   O isolamento da folha, o `@page` (A4 paisagem, margem de 10 mm) e a
   visibilidade são do PrintableDocument; aqui fica o que é próprio da pauta. */
@media print {
    /* Nada de controlos no papel: toggles, botões, seletor de período e links
       não se carregam numa folha impressa. */
    .print-hide {
        display: none !important;
    }
    /* «Atribuir» é uma ação, e uma folha não se clica: o que fica por decidir
       lê-se pela ausência de valor, não por um botão impresso. O valor
       DECIDIDO é que não pode desaparecer — é também um botão no ecrã, e por
       isso perde aqui a aparência de botão em vez de ser escondido. */
    .pauta-print .sheet-decision-cta {
        display: none !important;
    }
    .pauta-print button {
        border: 0 !important;
        background: transparent !important;
        padding: 0 !important;
    }
    /* No ecrã a grelha rola dentro de si própria e tem duas colunas fixas. No
       papel não há scroll: sem isto sairia apenas a primeira dobra da tabela, e
       as colunas «Aluno» e «Nível atribuído» ficariam por cima do resto em vez
       de ao lado. `print-color-adjust` mantém as cores dos domínios, que são
       identidade da pauta e não decoração. */
    .pauta-print .evaluation-sheet-grid {
        max-height: none !important;
        overflow: visible !important;
        border: 0 !important;
        print-color-adjust: exact;
        -webkit-print-color-adjust: exact;
    }
    .pauta-print .evaluation-sheet-grid th,
    .pauta-print .evaluation-sheet-grid td {
        position: static !important;
        box-shadow: none !important;
    }
    /* O PAPEL NÃO ROLA, E O QUE NÃO CABE PERDE-SE. No ecrã a tabela é mais
       larga do que o contentor de propósito e quem lê arrasta-a de lado; numa
       folha, essa mesma largura corta a última coluna — que é justamente o
       «Nível atribuído», a decisão do professor. Landscape porque uma pauta com
       vários domínios é larga por natureza (o PrintableDocument põe a folha em
       paisagem), e `width: 100%` com quebra de linha permitida para as colunas
       se ajustarem à folha em vez de saírem dela. */
    .pauta-print .sheet-screen-table {
        width: 100% !important;
        min-width: 0 !important;
        table-layout: auto;
        font-size: 9pt;
    }
    .pauta-print .sheet-elements {
        font-size: 7pt;
    }
    /* O papel não tem tooltip: o título tem de sair inteiro. */
    .pauta-print .sheet-elements .truncate {
        max-width: none !important;
        white-space: normal !important;
    }
    .pauta-print .sheet-screen-table th,
    .pauta-print .sheet-screen-table td {
        white-space: normal !important;
        padding: 2pt 3pt !important;
    }
    /* «NUMA PÁGINA»: sai a folha compacta (uma célula por domínio, siglas,
       7,5 pt), e a grelha do ecrã e os parágrafos longos ficam no ecrã. A
       escala que a faz caber é a variável do PrintableDocument, aplicada ao
       `document-print-fit` que envolve a grelha. `revert` devolve a cada
       elemento o `display` natural (table, p), que o `hidden` do ecrã tirou. */
    .pauta-print[data-one-page='true'] .sheet-screen-table,
    .pauta-print[data-one-page='true'] .pauta-screen-only {
        display: none !important;
    }
    .pauta-print[data-one-page='true'] .sheet-compact-only {
        display: revert;
    }
}
/* A MEDIÇÃO: durante um único passo síncrono de `measure()`, a folha compacta
   e o cabeçalho do papel ficam visíveis e a grelha do ecrã não — exatamente o
   que o papel mostra — para que a escala se calcule sobre o que se imprime. */
.pauta-print.pauta-measuring .pauta-paper-header {
    display: block;
}
.pauta-print.pauta-measuring .evaluation-sheet-grid {
    max-height: none;
    overflow: visible;
    border: 0;
}
.pauta-print.pauta-measuring .sheet-screen-table,
.pauta-print.pauta-measuring .pauta-screen-only {
    display: none;
}
.pauta-print.pauta-measuring .sheet-compact-only {
    display: revert;
}
</style>
