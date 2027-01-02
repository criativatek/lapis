<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { Settings2 } from '@lucide/vue';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import { toast } from 'vue-sonner';
import type { ClassroomAccount } from '@/classroom/account';
import type { ClassroomContext } from '@/classroom/activities';
import {
    autonomousConfig,
    beginSession,
    clockConfig,
    contextLabel,
    homeworkConfig,
    lessonLabel,
    messageConfig,
    myActivityConfig,
    neutralConfig,
    onceActivityConfig,
    QUICK_DURATIONS,
    quickTimerConfig,
    readingConfig,
    summaryConfig,
} from '@/classroom/activities';
import { findAmbient } from '@/classroom/ambients';
import type { StageConfig, StageSession } from '@/classroom/engine';
import { setCurtain } from '@/classroom/engine';
import type { MyActivity } from '@/classroom/preferences';
import {
    createClassroomStore,
    forgetThisDevice,
    MAX_MINUTES,
    MAX_MY_ACTIVITIES,
    parseMinutes,
} from '@/classroom/preferences';
import {
    confirmForProjection,
    configNeedsProjectionCheck,
    confirmConfigForProjection,
    privacyHintMessage,
    privacyHints,
    projectedTextOf,
} from '@/classroom/privacy';
import {
    isExitPending,
    setExitNote,
    useExitPending,
} from '@/classroom/safeExit';
import { SOUNDS, unlockAudio } from '@/classroom/sound';
import ClassroomPreferences from '@/components/classroom/ClassroomPreferences.vue';
import ClassroomPrivacyNote from '@/components/classroom/ClassroomPrivacyNote.vue';
import ClassroomStage from '@/components/classroom/ClassroomStage.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogScrollContent,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useServerCopyOnly } from '@/composables/useServerCopyOnly';
import { deferWhileProjecting } from '@/lib/projection';
import { useUnsavedCheck } from '@/lib/unsavedWork';

/**
 * Sala de Aula — o que mostrar no ecrã agora. Só se projeta o que o professor
 * escolher em «Mostrar no ecrã» (D-7). A aplicação não traz dados de alunos para
 * este ecrã, mas o que o professor escrever (atividades, mensagem) fica à vista
 * de quem o vir.
 *
 * Persistência (opção C, D-8): as frases, as atividades e as preferências vêm da
 * conta (`account`) e gravam-se lá; no navegador fica só a configuração do
 * equipamento, sem texto, e a atividade em curso como referência sem texto no
 * separador. Ver `classroom/preferences.ts`.
 */
const props = defineProps<{
    context: ClassroomContext;
    storage_scope: string;
    account_scope?: string;
    account?: ClassroomAccount | null;
}>();

// Um aviso só do professor (gravar falhou): durante a projeção espera pela saída.
function notify(message: string): void {
    const show = () => toast.warning(message);

    if (!deferWhileProjecting(show)) {
        show();
    }
}

// Os textos vêm nas props: o que o navegador repõe («Atrás», separador reaberto)
// não se mostra; a página volta a pedir-se ao servidor.
const stale = useServerCopyOnly();

const store = createClassroomStore(props.storage_scope, {
    account: props.account ?? null,
    accountScope: props.account_scope,
    context: props.context,
    notify,
});
const mounted = ref(false);
const state = store.state;

// Depois de recarregar, nada volta ao ecrã sem um gesto do professor: a sessão
// fica à espera de «Retomar». A exceção é a cortina — se estava posta, o ecrã
// volta tapado, que é o mais seguro.
const restorable = ref<StageSession | null>(null);
// O texto de uma mensagem (ou de uma atividade «só desta vez») não se guarda:
// depois de recarregar, retoma-se sem ele ou escreve-se de novo.
const restorableWithoutText = ref(false);

// Saída segura à vista: fecham-se os diálogos, que prendiam o foco e o rato
// por baixo do ecrã neutro.
const exitPending = useExitPending();

watch(exitPending, (target) => {
    if (target) {
        preferencesOpen.value = false;
        messageOpen.value = false;
        cancelPendingText();
    }
});

// Uma linha neutra, sem conteúdo, quando há uma gravação por fazer (só se
// demorar, para não piscar a cada clique) ou quando uma falhou.
const slowPending = ref(false);
let slowTimer: ReturnType<typeof setTimeout> | null = null;

watch(
    () => store.sync.pending,
    (pending) => {
        if (slowTimer) {
            clearTimeout(slowTimer);
            slowTimer = null;
        }

        if (pending === 0) {
            slowPending.value = false;

            return;
        }

        slowTimer = setTimeout(() => (slowPending.value = true), 1200);
    },
);

// A leitura ou a mensagem final alteradas aqui e noutro aparelho: nada se
// envia até o professor escolher. O ecrã de escolha pode estar projetado, por
// isso só mostra uma linha neutra com «Resolver a diferença»; os dois textos
// aparecem só depois desse gesto, nunca sozinhos.
const conflictOpen = ref(false);
const hasConflict = computed(() => store.conflicts.length > 0);
const conflict = computed(() =>
    conflictOpen.value && !state.run ? (store.conflicts[0] ?? null) : null,
);

function conflictText(item: {
    title: string | null;
    body: string | null;
    duration_minutes?: number | null;
    ambient?: string | null;
}): string {
    if (conflict.value?.kind === 'closing') {
        return item.body || 'Sem mensagem.';
    }

    return [
        item.title,
        item.body,
        item.duration_minutes ? `${item.duration_minutes} min` : null,
        item.ambient ? `Ambiente: ${findAmbient(item.ambient).name}` : null,
    ]
        .filter(Boolean)
        .join(' · ');
}

// «Neste aparelho» mostra sempre o texto ATUAL desta página (é esse que a
// escolha grava), não o do momento do conflito.
const conflictMine = computed(() => {
    if (conflict.value?.kind === 'closing') {
        return {
            title: null,
            body: state.prefs.agradecimentoProprio.trim() || null,
        };
    }

    return {
        title: state.leitura.nome,
        body: state.leitura.eyebrow || null,
        duration_minutes: state.leitura.dur,
        ambient: state.leitura.amb,
    };
});
const conflictMineEmpty = computed(
    () => conflict.value?.kind === 'closing' && !conflictMine.value.body,
);

function resolveConflict(choice: 'mine' | 'theirs'): void {
    if (conflict.value) {
        store.resolveConflict(conflict.value.id, choice);
    }

    conflictOpen.value = false;
}

// Ao sair (ecrã neutro) e ao recarregar, a diferença por resolver também conta.
watch(
    hasConflict,
    (pending) => {
        setExitNote(
            pending
                ? 'Há uma diferença por resolver na Sala de Aula. Ao sair, fica a versão do outro aparelho.'
                : null,
        );
    },
    { immediate: true },
);

// «Guardado»: uma confirmação curta, só fora do palco (que pode estar projetado).
const savedVisible = ref(false);
let savedTimer: ReturnType<typeof setTimeout> | null = null;

watch(
    () => store.sync.savedAt,
    () => {
        if (savedTimer) {
            clearTimeout(savedTimer);
        }

        savedVisible.value = true;
        savedTimer = setTimeout(() => (savedVisible.value = false), 2500);
    },
);

const showSaved = computed(
    () =>
        savedVisible.value &&
        !state.run &&
        store.sync.pending === 0 &&
        !store.sync.problem,
);

const syncLine = computed(() =>
    slowPending.value && store.sync.pending > 0
        ? 'Há uma alteração por guardar.'
        : store.sync.problem
          ? 'Uma alteração à Sala de Aula não ficou guardada.'
          : '',
);

function retrySync(): void {
    void store.retrySync();
}

useUnsavedCheck(() => store.pendingSync > 0 || store.conflicts.length > 0);

// Com alterações ainda por gravar, o navegador pergunta antes de fechar a página.
function warnIfUnsaved(event: BeforeUnloadEvent): void {
    if (store.pendingSync > 0 || store.conflicts.length > 0) {
        event.preventDefault();
    }
}

onMounted(() => {
    // Uma sessão de outra aula, ou antiga, não se recupera (nem a cortina).
    store.load(props.context?.lesson_ulid ?? null);

    if (state.run && !state.run.curtain) {
        restorable.value = state.run;
        restorableWithoutText.value = store.restoredWithoutText;
        store.setRun(null);
    } else if (
        state.run &&
        !store.restoredWithoutText &&
        configNeedsProjectionCheck(state.run.cfg)
    ) {
        // Com a cortina posta, mas o sumário (lido outra vez da aula) parece ter
        // um dado pessoal: a mesma pergunta do «Retomar», antes de voltar ao ecrã.
        restorable.value = state.run;
        restorableWithoutText.value = false;
        store.setRun(null);
        resume();
    } else if (state.run && store.restoredWithoutText) {
        // Com a cortina posta volta tapado, mas sem o texto: fica o ecrã neutro.
        const { session } = beginSession(
            neutralConfig(),
            state,
            Date.now(),
            state.run,
            { lessonUlid: props.context?.lesson_ulid ?? null },
        );

        store.setRun(setCurtain(session, true));
    }

    mounted.value = true;
    document.addEventListener('keydown', onHubKeydown);
    window.addEventListener('online', retrySync);
    window.addEventListener('beforeunload', warnIfUnsaved);
});

onBeforeUnmount(() => {
    document.removeEventListener('keydown', onHubKeydown);
    window.removeEventListener('online', retrySync);
    window.removeEventListener('beforeunload', warnIfUnsaved);
});

/**
 * O que a faixa «Retomar» diz: o tipo de atividade, nunca um nome escrito pelo
 * professor (D-7) — a não ser o de uma atividade guardada com a lista aberta.
 */
const ORIGIN_LABELS: Record<string, string> = {
    reading: 'Leitura',
    autonomous: 'Trabalho autónomo',
    quick: 'Temporizador',
    clock: 'Relógio',
    neutral: 'Ecrã neutro',
    summary: 'Sumário',
    homework: 'Trabalho de casa',
    message: 'Mensagem',
    once: 'Atividade',
};

const restorableLabel = computed(() => {
    const cfg = restorable.value?.cfg;

    if (!cfg) {
        return '';
    }

    if (cfg.origin === 'mine') {
        return activitiesOpen.value ? cfg.name : 'Uma atividade minha';
    }

    return ORIGIN_LABELS[cfg.origin ?? 'message'] ?? 'Atividade';
});

function discardRestorable(): void {
    restorable.value = null;
    restorableWithoutText.value = false;
}

function writeAgain(): void {
    discardRestorable();
    messageOpen.value = true;
}

function resume(): void {
    const session = restorable.value;

    if (!session) {
        return;
    }

    // O sumário ou o TPC voltam a ler-se da aula e podem ter mudado: se parecerem
    // ter um dado pessoal, pergunta-se outra vez antes de os mostrar.
    if (configNeedsProjectionCheck(session.cfg)) {
        pendingResume.value = session;
        pendingText.value = session.cfg;

        return;
    }

    resumeNow(session);
}

function resumeNow(session: StageSession): void {
    discardRestorable();
    requestFullscreen();
    unlockAudio();
    store.setRun(session);
}

/**
 * Ocultar já, também a partir daqui: o hub pode estar projetado. Ctrl+. ou B
 * (fora de um campo de texto) põem a cortina — o mesmo gesto do palco.
 */
function onHubKeydown(event: KeyboardEvent): void {
    if (state.run || event.repeat || isExitPending()) {
        return;
    }

    const target = event.target as HTMLElement | null;
    const tag = target?.tagName?.toLowerCase() ?? '';
    const typing =
        tag === 'input' ||
        tag === 'textarea' ||
        tag === 'select' ||
        !!target?.isContentEditable;
    const altGraph = event.getModifierState?.('AltGraph') ?? false;
    const ctrlDot =
        (event.ctrlKey || event.metaKey) && !altGraph && event.key === '.';
    const plainB =
        !typing &&
        !event.ctrlKey &&
        !event.metaKey &&
        !event.altKey &&
        (event.key === 'b' || event.key === 'B');

    if (ctrlDot || plainB) {
        event.preventDefault();
        discardRestorable();
        projectCurtain();
    }
}

// O que o botão «Sumário» vai pôr no ecrã, dito antes de carregar: o TPC vai
// junto, e sem sumário escrito o que se projeta é o que está planeado.
const summaryHint = computed(() => {
    if (!props.context?.summary) {
        return props.context?.homework
            ? 'Ainda sem sumário; o TPC também aparece'
            : 'Ainda sem sumário';
    }

    const base = props.context.summary_is_planned
        ? 'O que está planeado (sem sumário escrito)'
        : 'O sumário já escrito';

    return props.context.homework ? `${base}, com o TPC` : base;
});

const contextLine = computed(() =>
    [contextLabel(props.context), lessonLabel(props.context)]
        .filter(Boolean)
        .join(' · '),
);

// ── Iniciar (sempre a partir de um gesto do professor) ──
function requestFullscreen(): void {
    if (
        state.prefs.ecraInteiro &&
        typeof document !== 'undefined' &&
        !document.fullscreenElement &&
        document.documentElement.requestFullscreen
    ) {
        void document.documentElement
            .requestFullscreen()
            .catch(() => undefined);
    }
}

function start(cfg: StageConfig, options: { curtain?: boolean } = {}): void {
    discardRestorable();
    // É no gesto «Iniciar» que o navegador deixa pedir o ecrã inteiro e o som.
    requestFullscreen();
    unlockAudio();

    const { session, recentes } = beginSession(
        cfg,
        state,
        Date.now(),
        state.run,
        { lessonUlid: props.context?.lesson_ulid ?? null },
    );

    store.updatePhrases({ recentes });
    store.setRun(options.curtain ? setCurtain(session, true) : session);
}

function exitStage(): void {
    store.setRun(null);
}

// ── Atividade inicial ───────────────────────────────────
const readingOtherOpen = ref(false);
const firstActivity = computed(() => state.minhas[0] ?? null);
// «Começar com»: com o Temporizador, não há um segundo cartão — o bloco
// «Temporizador» fica uma só vez, em destaque.
const timerFirst = computed(
    () => state.prefs.inicialDestaque && state.prefs.inicial === 'temporizador',
);
const showInitial = computed(
    () =>
        state.prefs.inicialDestaque &&
        state.prefs.inicial !== 'nenhuma' &&
        state.prefs.inicial !== 'temporizador',
);
const readingDetails = computed(() => {
    const sound =
        state.prefs.som === 'nenhum' ? 'sem som' : SOUNDS[state.prefs.som].name;

    return `Ambiente: ${findAmbient(state.leitura.amb).name} · Sinal: ${sound}`;
});

function startReading(minutes?: number): void {
    start(readingConfig(state, minutes));
}

// ── Temporizador ────────────────────────────────────────
const quickMinutes = ref('');
const quickError = ref('');

function startQuick(minutes: number): void {
    start(quickTimerConfig(state, minutes));
}

function submitQuick(): void {
    const minutes = parseMinutes(quickMinutes.value);

    if (!minutes) {
        quickError.value = `Indicar entre 1 e ${MAX_MINUTES} minutos.`;

        return;
    }

    quickError.value = '';
    quickMinutes.value = '';
    startQuick(minutes);
}

// ── Atividade simples ───────────────────────────────────
const activityForm = ref({ id: '', nome: '', dur: '', instr: '' });
const activityError = ref('');
// A lista das atividades guardadas (nomes escritos pelo professor) fica fechada
// por omissão: o ecrã de escolha pode estar duplicado no projetor (D-7).
const activitiesOpen = ref(false);

function formActivity(): MyActivity | null {
    const nome = activityForm.value.nome.trim();
    const rawDuration = String(activityForm.value.dur ?? '').trim();
    const dur = rawDuration ? parseMinutes(rawDuration) : null;

    if (!nome) {
        activityError.value = 'Falta o nome da atividade.';

        return null;
    }

    if (rawDuration && !dur) {
        activityError.value = `A duração tem de ser entre 1 e ${MAX_MINUTES} minutos (ou ficar vazia, sem limite).`;

        return null;
    }

    activityError.value = '';

    const existing = state.minhas.find(
        (item) => item.id === activityForm.value.id,
    );

    return {
        id: activityForm.value.id || `A${Date.now().toString(36)}`,
        nome,
        dur,
        instr: activityForm.value.instr,
        amb: existing?.amb ?? 'pref',
    };
}

function resetActivityForm(): void {
    activityForm.value = { id: '', nome: '', dur: '', instr: '' };
    activityError.value = '';
}

function startActivityOnce(): void {
    const activity = formActivity();

    if (activity) {
        // O texto escrito só desta vez não fica guardado em lado nenhum.
        start(onceActivityConfig(activity));
    }
}

function saveActivity(): void {
    const activity = formActivity();

    if (!activity) {
        return;
    }

    if (!store.saveActivity(activity)) {
        activityError.value = `Chegou ao limite de ${MAX_MY_ACTIVITIES} atividades guardadas: apague as que já não usa.`;

        return;
    }

    resetActivityForm();
    activitiesOpen.value = true;
}

function editActivity(activity: MyActivity): void {
    activityForm.value = {
        id: activity.id,
        nome: activity.nome,
        dur: activity.dur ? String(activity.dur) : '',
        instr: activity.instr,
    };
    activityError.value = '';
    document.getElementById('classroom-activity-name')?.focus();
}

// Apagar é um toque, com «Anular» durante 8 s (como o «Desfazer» dos
// registos), junto à lista e ao alcance do teclado: só depois o pedido vai ao
// servidor.
const removedActivity = ref<{ undo: () => void } | null>(null);
const undoActivityButton = ref<InstanceType<typeof Button> | null>(null);
let removedActivityTimer: ReturnType<typeof setTimeout> | null = null;

function removeActivity(id: string): void {
    const undo = store.removeActivityWithUndo(id);

    if (activityForm.value.id === id) {
        resetActivityForm();
    }

    if (removedActivityTimer) {
        clearTimeout(removedActivityTimer);
    }

    removedActivity.value = { undo };
    removedActivityTimer = setTimeout(
        () => (removedActivity.value = null),
        8000,
    );
    void nextTick(() => undoActivityButton.value?.$el.focus());
}

function undoActivity(): void {
    removedActivity.value?.undo();
    removedActivity.value = null;

    if (removedActivityTimer) {
        clearTimeout(removedActivityTimer);
        removedActivityTimer = null;
    }
}

function focusActivityForm(): void {
    document.getElementById('classroom-activity-name')?.focus();
}

// ── Mostrar no ecrã ─────────────────────────────────────
const messageOpen = ref(false);
const messageText = ref('');

function projectMessage(): void {
    const text = messageText.value.trim();

    if (!text) {
        return;
    }

    messageOpen.value = false;
    messageText.value = '';
    // O aviso esteve à vista enquanto escrevia: mostrar é a confirmação.
    confirmForProjection(text);
    start(messageConfig(text));
}

// Sumário e TPC vêm escritos de antes: se parecerem conter um dado pessoal,
// pergunta-se uma vez, dizendo só a categoria (este ecrã pode estar duplicado).
const pendingText = ref<StageConfig | null>(null);
// «Retomar» à espera da mesma pergunta (o sumário pode ter mudado na aula).
const pendingResume = ref<StageSession | null>(null);
const pendingTextMessage = computed(() =>
    pendingText.value
        ? privacyHintMessage(privacyHints(projectedTextOf(pendingText.value)))
        : '',
);

function startText(cfg: StageConfig): void {
    if (configNeedsProjectionCheck(cfg)) {
        pendingText.value = cfg;

        return;
    }

    start(cfg);
}

function confirmPendingText(): void {
    const cfg = pendingText.value;
    const session = pendingResume.value;

    pendingText.value = null;
    pendingResume.value = null;

    if (cfg) {
        confirmConfigForProjection(cfg);

        if (session) {
            resumeNow(session);
        } else {
            start(cfg);
        }
    }
}

function cancelPendingText(): void {
    pendingText.value = null;
    pendingResume.value = null;
}

function projectCurtain(): void {
    start(neutralConfig(), { curtain: true });
}

// ── Preferências ────────────────────────────────────────
const preferencesOpen = ref(false);
const deviceForgotten = ref(false);

function forgetDevice(): void {
    forgetThisDevice();
    deviceForgotten.value = true;
}

function previewAmbient(ambient: string): void {
    preferencesOpen.value = false;
    start({ ...readingConfig(state), ambient });
}
</script>

<template>
    <Head title="Sala de Aula" />

    <div
        v-if="!stale"
        class="mx-auto flex w-full max-w-5xl flex-1 flex-col gap-6 p-4 md:p-6"
    >
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div class="min-w-0 space-y-1">
                <h1 class="text-2xl font-semibold tracking-tight">
                    Sala de Aula
                </h1>
                <p
                    v-if="contextLine"
                    class="font-medium text-foreground"
                    data-test="classroom-context"
                >
                    {{ contextLine }}
                </p>
                <p class="text-sm text-muted-foreground">
                    Só vai para o ecrã o que escolher aqui. O Lapispro não traz
                    dados de alunos para este ecrã. O que escrever aqui fica
                    visível a quem o vir.
                </p>
            </div>
            <div class="flex flex-wrap gap-2">
                <Button
                    v-if="context"
                    variant="outline"
                    class="min-h-11"
                    as-child
                >
                    <Link :href="context.lesson_url">Voltar à aula</Link>
                </Button>
                <Button
                    variant="outline"
                    class="min-h-11"
                    data-test="classroom-open-preferences"
                    @click="preferencesOpen = true"
                >
                    <Settings2 aria-hidden="true" />
                    Preferências
                </Button>
            </div>
        </header>

        <p
            v-if="showSaved && !syncLine"
            class="text-sm text-muted-foreground"
            role="status"
            data-test="classroom-saved"
        >
            Guardado
        </p>
        <p
            v-if="syncLine"
            class="rounded-md border px-3 py-2 text-sm"
            role="status"
            data-test="classroom-sync-status"
        >
            {{ syncLine }}
        </p>

        <div
            v-if="hasConflict && !state.run"
            class="flex flex-wrap items-center justify-between gap-3 rounded-md border px-3 py-2 text-sm"
            role="status"
            data-test="classroom-conflict-status"
        >
            <span>Há uma diferença por resolver.</span>
            <Button
                variant="outline"
                class="min-h-11"
                data-test="classroom-conflict-open"
                @click="conflictOpen = true"
            >
                Resolver a diferença
            </Button>
        </div>

        <section
            v-if="restorable"
            class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border bg-card p-4 card-soft"
            data-test="classroom-restore"
        >
            <p v-if="restorableWithoutText" class="text-sm">
                Ficou a meio: <strong>«{{ restorableLabel }}»</strong>. Por
                privacidade, o texto não ficou guardado.
            </p>
            <p v-else class="text-sm">
                Ficou a meio: <strong>«{{ restorableLabel }}»</strong>. Nada
                volta ao ecrã sem o seu gesto{{
                    restorable.kind === 'timer' &&
                    restorable.state === 'running' &&
                    restorable.endAt > Date.now()
                        ? '; a contagem continuou'
                        : ''
                }}.
            </p>
            <div class="flex flex-wrap gap-2">
                <Button
                    variant="outline"
                    class="min-h-11"
                    data-test="classroom-restore-discard"
                    @click="discardRestorable"
                >
                    Descartar
                </Button>
                <Button
                    v-if="restorableWithoutText && restorable.kind === 'text'"
                    class="min-h-11"
                    data-test="classroom-restore-write-again"
                    @click="writeAgain"
                >
                    Escrever de novo
                </Button>
                <Button
                    v-else
                    class="min-h-11"
                    data-test="classroom-restore-resume"
                    @click="resume"
                >
                    {{
                        restorableWithoutText
                            ? 'Retomar sem o texto'
                            : 'Retomar'
                    }}
                </Button>
            </div>
        </section>

        <div class="grid gap-4 md:grid-cols-2">
            <!-- Começar com -->
            <section
                v-if="showInitial"
                class="space-y-3 rounded-2xl border bg-card p-5 card-soft"
                aria-labelledby="classroom-initial"
                data-test="classroom-initial"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <p
                        class="text-xs font-semibold tracking-wider text-primary uppercase"
                    >
                        Começar com
                    </p>
                    <button
                        type="button"
                        class="min-h-11 text-xs text-muted-foreground underline underline-offset-2 hover:text-foreground"
                        data-test="classroom-change-start"
                        @click="preferencesOpen = true"
                    >
                        Mudar nas Preferências
                    </button>
                </div>

                <template v-if="state.prefs.inicial === 'leitura'">
                    <!-- D-7: o nome e o título discreto que o professor deu à
                         leitura não aparecem no ecrã de escolha (pode estar
                         projetado); estão nas Preferências. -->
                    <h2
                        id="classroom-initial"
                        class="font-serif text-2xl font-normal"
                    >
                        Leitura individual
                    </h2>
                    <div class="flex flex-wrap gap-2">
                        <Button
                            size="lg"
                            class="min-h-11"
                            data-test="classroom-start-reading"
                            @click="startReading()"
                        >
                            Iniciar leitura · {{ state.leitura.dur }} min
                        </Button>
                        <Button
                            v-if="state.leitura.dur !== 10"
                            variant="outline"
                            class="min-h-11"
                            @click="startReading(10)"
                        >
                            10 min
                        </Button>
                        <Button
                            variant="ghost"
                            class="min-h-11"
                            :aria-expanded="readingOtherOpen"
                            @click="readingOtherOpen = !readingOtherOpen"
                        >
                            Outra duração
                        </Button>
                    </div>
                    <div v-if="readingOtherOpen" class="space-y-1">
                        <div
                            class="flex flex-wrap gap-2"
                            aria-label="Duração só desta vez"
                        >
                            <Button
                                v-for="minutes in QUICK_DURATIONS"
                                :key="minutes"
                                variant="outline"
                                class="min-h-11 min-w-11"
                                @click="startReading(minutes)"
                            >
                                {{ minutes }}
                            </Button>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            Só desta vez. A leitura continua com
                            {{ state.leitura.dur }} min.
                        </p>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        {{ readingDetails }}
                    </p>
                </template>

                <template v-else-if="state.prefs.inicial === 'autonomo'">
                    <h2
                        id="classroom-initial"
                        class="font-serif text-2xl font-normal"
                    >
                        Trabalho autónomo
                    </h2>
                    <Button
                        size="lg"
                        class="min-h-11"
                        @click="start(autonomousConfig())"
                    >
                        Iniciar atividade · 25 min
                    </Button>
                </template>

                <template v-else-if="firstActivity">
                    <!-- D-7: o nome só aparece com a lista das atividades aberta. -->
                    <h2
                        id="classroom-initial"
                        class="font-serif text-2xl font-normal"
                    >
                        {{
                            activitiesOpen
                                ? firstActivity.nome
                                : 'Uma atividade minha'
                        }}
                    </h2>
                    <Button
                        size="lg"
                        class="min-h-11"
                        @click="start(myActivityConfig(firstActivity))"
                    >
                        Iniciar atividade{{
                            firstActivity.dur
                                ? ` · ${firstActivity.dur} min`
                                : ''
                        }}
                    </Button>
                </template>

                <template v-else>
                    <h2 id="classroom-initial" class="text-lg font-semibold">
                        Ainda não há uma atividade própria
                    </h2>
                    <Button
                        variant="outline"
                        class="min-h-11"
                        @click="focusActivityForm"
                    >
                        Criar uma atividade simples
                    </Button>
                </template>
            </section>

            <!-- Temporizador (em destaque quando é o «Começar com») -->
            <section
                class="space-y-3 rounded-2xl border bg-card p-5 card-soft"
                :class="timerFirst ? 'border-primary/40 md:col-span-2' : ''"
                aria-labelledby="classroom-timer"
                data-test="classroom-timer"
            >
                <div
                    v-if="timerFirst"
                    class="flex flex-wrap items-center justify-between gap-2"
                >
                    <p
                        class="text-xs font-semibold tracking-wider text-primary uppercase"
                    >
                        Começar com
                    </p>
                    <button
                        type="button"
                        class="min-h-11 text-xs text-muted-foreground underline underline-offset-2 hover:text-foreground"
                        data-test="classroom-change-start"
                        @click="preferencesOpen = true"
                    >
                        Mudar nas Preferências
                    </button>
                </div>
                <h2
                    id="classroom-timer"
                    :class="
                        timerFirst
                            ? 'font-serif text-2xl font-normal'
                            : 'text-lg font-semibold'
                    "
                >
                    Temporizador
                </h2>
                <p class="text-sm text-muted-foreground">
                    Escolher uma duração: começa logo, sem mais nada.
                </p>
                <div class="flex flex-wrap gap-2" aria-label="Durações">
                    <Button
                        v-for="minutes in QUICK_DURATIONS"
                        :key="minutes"
                        variant="outline"
                        class="min-h-11 min-w-14"
                        :data-test="`classroom-quick-${minutes}`"
                        @click="startQuick(minutes)"
                    >
                        {{ minutes }} min
                    </Button>
                </div>
                <form
                    class="flex flex-wrap items-center gap-2"
                    @submit.prevent="submitQuick"
                >
                    <Label for="classroom-quick-other" class="sr-only"
                        >Outra duração em minutos</Label
                    >
                    <Input
                        id="classroom-quick-other"
                        v-model="quickMinutes"
                        type="number"
                        min="1"
                        :max="MAX_MINUTES"
                        inputmode="numeric"
                        placeholder="Outra"
                        class="h-11 w-28"
                        :aria-invalid="!!quickError"
                        aria-describedby="classroom-quick-error"
                    />
                    <span class="text-sm text-muted-foreground">min</span>
                    <Button type="submit" variant="secondary" class="min-h-11">
                        Começar
                    </Button>
                </form>
                <p
                    v-if="quickError"
                    id="classroom-quick-error"
                    class="text-sm text-destructive"
                    role="alert"
                >
                    {{ quickError }}
                </p>
            </section>
        </div>

        <!-- Iniciar atividade -->
        <section
            class="space-y-4 rounded-2xl border bg-card p-5 card-soft"
            aria-labelledby="classroom-activity"
        >
            <h2 id="classroom-activity" class="text-lg font-semibold">
                Iniciar atividade
            </h2>
            <form
                class="grid gap-3 md:grid-cols-[2fr_1fr]"
                @submit.prevent="startActivityOnce"
            >
                <div class="space-y-1.5">
                    <Label for="classroom-activity-name">Nome</Label>
                    <Input
                        id="classroom-activity-name"
                        v-model="activityForm.nome"
                        maxlength="120"
                        placeholder="Ex.: Trabalho de pares"
                        class="h-11"
                        data-test="classroom-activity-name"
                    />
                </div>
                <div class="space-y-1.5">
                    <Label for="classroom-activity-duration"
                        >Duração (min, facultativa)</Label
                    >
                    <Input
                        id="classroom-activity-duration"
                        v-model="activityForm.dur"
                        type="number"
                        min="1"
                        :max="MAX_MINUTES"
                        inputmode="numeric"
                        placeholder="Sem limite"
                        class="h-11"
                    />
                </div>
                <div class="space-y-1.5 md:col-span-2">
                    <Label for="classroom-activity-instructions"
                        >Instruções (uma por linha)</Label
                    >
                    <Textarea
                        id="classroom-activity-instructions"
                        v-model="activityForm.instr"
                        rows="4"
                        maxlength="4000"
                        aria-describedby="classroom-activity-hint"
                    />
                    <p
                        id="classroom-activity-hint"
                        class="text-xs text-muted-foreground"
                    >
                        As instruções são projetadas: não escrever nomes de
                        alunos. Se forem muitas, passam a páginas — nenhuma
                        linha se perde.
                    </p>
                    <ClassroomPrivacyNote
                        :text="`${activityForm.nome}\n${activityForm.instr}`"
                    />
                </div>
                <p
                    v-if="activityError"
                    class="text-sm text-destructive md:col-span-2"
                    role="alert"
                >
                    {{ activityError }}
                </p>
                <div class="flex flex-wrap gap-2 md:col-span-2">
                    <Button
                        type="submit"
                        class="min-h-11"
                        data-test="classroom-activity-once"
                    >
                        Iniciar só desta vez
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-11"
                        data-test="classroom-activity-save"
                        @click="saveActivity"
                    >
                        {{
                            activityForm.id
                                ? 'Guardar alterações'
                                : 'Guardar como atividade minha'
                        }}
                    </Button>
                    <Button
                        v-if="activityForm.id"
                        type="button"
                        variant="ghost"
                        class="min-h-11"
                        @click="resetActivityForm"
                    >
                        Cancelar edição
                    </Button>
                </div>
            </form>

            <p
                v-if="removedActivity"
                class="flex flex-wrap items-center justify-between gap-2 rounded-md border px-3 py-1 text-sm"
                role="status"
                data-test="classroom-activity-removed"
            >
                <span>Atividade apagada.</span>
                <Button variant="outline" size="sm"
                    ref="undoActivityButton"
                    type="button"
                    class="min-h-11"
                    data-test="classroom-activity-undo"
                    @click="undoActivity"
                >
                    Anular
                </Button>
            </p>
            <div v-if="state.minhas.length" class="space-y-2">
                <Button
                    variant="ghost"
                    class="min-h-11 px-2"
                    :aria-expanded="activitiesOpen"
                    aria-controls="classroom-my-activities"
                    data-test="classroom-my-activities-toggle"
                    @click="activitiesOpen = !activitiesOpen"
                >
                    {{
                        activitiesOpen
                            ? 'Esconder as minhas atividades'
                            : `Ver as minhas atividades (${state.minhas.length})`
                    }}
                </Button>
                <ul
                    v-if="activitiesOpen"
                    id="classroom-my-activities"
                    class="divide-y rounded-md border"
                    data-test="classroom-my-activities"
                >
                    <li
                        v-for="activity in state.minhas"
                        :key="activity.id"
                        class="flex flex-wrap items-center gap-2 px-3 py-1.5"
                    >
                        <span class="min-w-40 flex-1">
                            <span class="font-medium">{{ activity.nome }}</span>
                            <span class="text-sm text-muted-foreground">
                                ·
                                {{
                                    activity.dur
                                        ? `${activity.dur} min`
                                        : 'sem limite'
                                }}</span
                            >
                        </span>
                        <Button
                            size="sm"
                            class="min-h-11"
                            @click="start(myActivityConfig(activity))"
                        >
                            Usar
                        </Button>
                        <Button
                            size="sm"
                            variant="ghost"
                            class="min-h-11"
                            @click="editActivity(activity)"
                        >
                            Editar
                        </Button>
                        <Button
                            size="sm"
                            variant="ghost"
                            class="min-h-11"
                            data-test="classroom-activity-remove"
                            @click="removeActivity(activity.id)"
                        >
                            Eliminar
                        </Button>
                    </li>
                </ul>
            </div>
        </section>

        <!-- Mostrar no ecrã (D-7: só vai para o ecrã o que se escolhe aqui) -->
        <section
            class="space-y-3 rounded-2xl border bg-card p-5 card-soft"
            aria-labelledby="classroom-project"
        >
            <h2 id="classroom-project" class="text-lg font-semibold">
                Mostrar no ecrã
            </h2>
            <div class="grid gap-2 sm:grid-cols-3 lg:grid-cols-5">
                <template v-if="context">
                    <Button
                        variant="outline"
                        class="h-auto min-h-14 flex-col items-start py-3 text-left whitespace-normal"
                        data-test="classroom-project-summary"
                        @click="startText(summaryConfig(context))"
                    >
                        <span class="font-semibold">Sumário</span>
                        <span
                            class="text-xs font-normal text-muted-foreground"
                            data-test="classroom-project-summary-hint"
                            >{{ summaryHint }}</span
                        >
                    </Button>
                    <Button
                        variant="outline"
                        class="h-auto min-h-14 flex-col items-start py-3 text-left whitespace-normal"
                        @click="startText(homeworkConfig(context))"
                    >
                        <span class="font-semibold">Trabalho de casa</span>
                        <span
                            class="text-xs font-normal text-muted-foreground"
                            >{{
                                context.homework
                                    ? 'O TPC já escrito'
                                    : 'Sem TPC'
                            }}</span
                        >
                    </Button>
                </template>
                <Button
                    variant="outline"
                    class="h-auto min-h-14 flex-col items-start py-3 text-left whitespace-normal"
                    data-test="classroom-project-message"
                    @click="messageOpen = true"
                >
                    <span class="font-semibold">Mensagem</span>
                    <span class="text-xs font-normal text-muted-foreground"
                        >Um texto, em grande</span
                    >
                </Button>
                <Button
                    variant="outline"
                    class="h-auto min-h-14 flex-col items-start py-3 text-left whitespace-normal"
                    @click="start(clockConfig())"
                >
                    <span class="font-semibold">Relógio</span>
                    <span class="text-xs font-normal text-muted-foreground"
                        >A hora, em grande</span
                    >
                </Button>
                <Button
                    variant="outline"
                    class="h-auto min-h-14 flex-col items-start py-3 text-left whitespace-normal"
                    data-test="classroom-project-curtain"
                    @click="projectCurtain"
                >
                    <span class="font-semibold">Cortina</span>
                    <span class="text-xs font-normal text-muted-foreground"
                        >Tapa tudo de imediato</span
                    >
                </Button>
            </div>
            <p
                v-if="!context"
                class="text-xs text-muted-foreground"
                data-test="classroom-no-lesson-hint"
            >
                Para mostrar o sumário e o TPC, abra a Sala de Aula a partir da
                página da aula.
            </p>
        </section>

        <p class="text-xs text-muted-foreground">
            Funciona sem IA e, depois de aberta, sem Internet. As frases, as
            atividades e as preferências ficam na conta. Neste aparelho fica só
            o volume, o ecrã inteiro, o contraste e o tempo para esconder os
            controlos, sem nenhum texto.
        </p>
    </div>

    <!-- Mensagem -->
    <Dialog v-model:open="messageOpen">
        <DialogScrollContent class="sm:max-w-lg">
            <DialogHeader>
                <DialogTitle>Mensagem</DialogTitle>
                <DialogDescription>
                    A primeira linha fica como título.
                </DialogDescription>
            </DialogHeader>
            <div class="space-y-1.5">
                <Label for="classroom-message">Texto a mostrar no ecrã</Label>
                <Textarea
                    id="classroom-message"
                    v-model="messageText"
                    rows="5"
                    maxlength="2000"
                    aria-describedby="classroom-message-hint"
                />
                <p
                    id="classroom-message-hint"
                    class="text-xs font-medium text-foreground"
                >
                    Não escrever nomes de alunos: o texto é projetado para a
                    turma. Não fica guardado.
                </p>
                <ClassroomPrivacyNote :text="messageText" />
            </div>
            <DialogFooter>
                <Button variant="outline" @click="messageOpen = false">
                    Cancelar
                </Button>
                <Button
                    :disabled="!messageText.trim()"
                    data-test="classroom-message-project"
                    @click="projectMessage"
                >
                    Mostrar no ecrã
                </Button>
            </DialogFooter>
        </DialogScrollContent>
    </Dialog>

    <!-- Antes de projetar um sumário ou TPC -->
    <Dialog
        :open="pendingText !== null"
        @update:open="(open) => !open && cancelPendingText()"
    >
        <DialogScrollContent
            class="sm:max-w-lg"
            data-test="classroom-projection-check"
        >
            <DialogHeader>
                <DialogTitle>Antes de mostrar no ecrã</DialogTitle>
                <DialogDescription class="text-base text-foreground">
                    {{ pendingTextMessage }}
                </DialogDescription>
            </DialogHeader>
            <p class="text-sm text-muted-foreground">
                A verificação é feita só neste aparelho e pode enganar-se. A
                decisão é sua; se quiser alterar o texto, faça-o na página da
                aula.
            </p>
            <DialogFooter class="gap-2">
                <Button v-if="context?.lesson_url" as-child variant="ghost">
                    <Link :href="context.lesson_url">Abrir a aula</Link>
                </Button>
                <Button
                    variant="outline"
                    data-test="classroom-projection-cancel"
                    @click="cancelPendingText"
                >
                    Não mostrar
                </Button>
                <Button
                    data-test="classroom-projection-confirm"
                    @click="confirmPendingText"
                >
                    Mostrar assim
                </Button>
            </DialogFooter>
        </DialogScrollContent>
    </Dialog>

    <!-- Preferências -->
    <Dialog v-model:open="preferencesOpen">
        <DialogScrollContent class="sm:max-w-3xl">
            <DialogHeader>
                <DialogTitle>Preferências da Sala de Aula</DialogTitle>
                <DialogDescription>
                    As frases, as atividades e as preferências ficam na conta:
                    encontram-se em qualquer aparelho. Neste aparelho ficam só o
                    volume, o ecrã inteiro, o contraste e o tempo para esconder
                    os controlos. Nada aqui é obrigatório.
                </DialogDescription>
            </DialogHeader>
            <ClassroomPreferences :store="store" @preview="previewAmbient" />
            <DialogFooter class="gap-2">
                <Button
                    v-if="hasConflict"
                    variant="outline"
                    data-test="classroom-preferences-conflict-open"
                    @click="conflictOpen = true"
                >
                    Resolver a diferença
                </Button>
                <p
                    v-if="showSaved"
                    class="text-sm text-muted-foreground"
                    role="status"
                    data-test="classroom-preferences-saved"
                >
                    Guardado
                </p>
                <p
                    v-if="deviceForgotten"
                    class="text-sm text-muted-foreground"
                    role="status"
                >
                    Este aparelho já não guarda nada da Sala de Aula.
                </p>
                <Button
                    variant="outline"
                    data-test="classroom-forget-device"
                    @click="forgetDevice"
                >
                    Esquecer este aparelho
                </Button>
                <Button @click="preferencesOpen = false">Fechar</Button>
            </DialogFooter>
        </DialogScrollContent>
    </Dialog>

    <!-- Duas versões do mesmo texto (este aparelho e outro aparelho).
         Depois das Preferências, para ficar por cima delas se estiverem abertas. -->
    <Dialog
        :open="conflict !== null"
        @update:open="(open) => !open && (conflictOpen = false)"
    >
        <DialogScrollContent class="sm:max-w-lg" data-test="classroom-conflict">
            <DialogHeader>
                <DialogTitle>
                    {{
                        conflict?.kind === 'closing'
                            ? 'A mensagem final foi alterada noutro aparelho'
                            : 'A leitura foi alterada noutro aparelho'
                    }}
                </DialogTitle>
                <DialogDescription>
                    Há duas versões. Escolha a que fica; a outra perde-se.
                    Fechar deixa a escolha para depois; até lá nada se grava nem
                    se apaga.
                </DialogDescription>
            </DialogHeader>
            <dl v-if="conflict" class="space-y-3 text-sm">
                <div class="rounded-md border p-3">
                    <dt class="font-semibold">Neste aparelho</dt>
                    <dd data-test="classroom-conflict-mine">
                        {{
                            conflictMineEmpty
                                ? 'Sem mensagem neste aparelho.'
                                : conflictText(conflictMine)
                        }}
                    </dd>
                </div>
                <div class="rounded-md border p-3">
                    <dt class="font-semibold">No outro aparelho</dt>
                    <dd data-test="classroom-conflict-theirs">
                        {{ conflictText(conflict.theirs) }}
                    </dd>
                </div>
            </dl>
            <DialogFooter class="gap-2">
                <Button
                    variant="outline"
                    data-test="classroom-conflict-theirs-keep"
                    @click="resolveConflict('theirs')"
                >
                    Ficar com a do outro aparelho
                </Button>
                <Button
                    data-test="classroom-conflict-mine-keep"
                    @click="resolveConflict('mine')"
                >
                    {{
                        conflictMineEmpty
                            ? 'Apagar a mensagem nos dois aparelhos'
                            : 'Ficar com a deste aparelho'
                    }}
                </Button>
            </DialogFooter>
        </DialogScrollContent>
    </Dialog>

    <Teleport v-if="mounted && !stale && state.run" to="body">
        <ClassroomStage :store="store" :context="context" @exit="exitStage" />
    </Teleport>
</template>
