<script setup lang="ts">
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    useId,
    watch,
} from 'vue';
import type { ClassroomContext } from '@/classroom/activities';
import {
    autonomousConfig,
    beginSession,
    clockConfig,
    contextLabel,
    homeworkConfig,
    myActivityConfig,
    neutralConfig,
    quickTimerConfig,
    readingConfig,
    summaryConfig,
} from '@/classroom/activities';
import {
    ambientBackground,
    AMBIENTS,
    FEATURED_AMBIENTS,
    findAmbient,
} from '@/classroom/ambients';
import type { StageConfig, StageSession } from '@/classroom/engine';
import * as engine from '@/classroom/engine';
import { MAX_MINUTES, MINUTE } from '@/classroom/engine';
import {
    fitInstructions,
    instructionLayout,
    instructionLines,
    instructionsHtml,
    pageCount,
} from '@/classroom/instructions';
import { closingFor, pickPhrase, quoted } from '@/classroom/phrases';
import type { ClassroomStore } from '@/classroom/preferences';
import {
    configNeedsProjectionCheck,
    confirmConfigForProjection,
    privacyHintMessage,
    privacyHints,
    projectedTextOf,
} from '@/classroom/privacy';
import { isExitPending } from '@/classroom/safeExit';
import { audioReady, playSound, unlockAudio } from '@/classroom/sound';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import AppLogoWordmark from '@/components/AppLogoWordmark.vue';
import { useProjectionNotice, useProjectionScope } from '@/lib/projection';

/**
 * O PALCO — o que a turma vê no projetor, e os controlos discretos do
 * professor (porta de `palco.js`, modo «aula»).
 *
 *  • o tempo vem sempre da âncora do motor (`endAt − agora`);
 *  • nada avança sozinho por omissão e nada se regista por se ter iniciado
 *    um temporizador;
 *  • o sinal toca no máximo uma vez por fim, nunca ao reabrir;
 *  • a cortina só se levanta com Ctrl+., B ou «Mostrar o ecrã»;
 *  • o palco nunca mostra dados de alunos.
 */
const props = defineProps<{
    store: ClassroomStore;
    context: ClassroomContext;
}>();

const emit = defineEmits<{ exit: [] }>();

const AFTER_END_DELAY_MS = 12_000;
const SOFT_PHRASE_MS = 1_200;
const TICK_MS = 250;

const now = ref(Date.now());
const session = computed(() => props.store.state.run);
const prefs = computed(() => props.store.state.prefs);

const root = ref<HTMLElement | null>(null);
const mainBox = ref<HTMLElement | null>(null);
const instrBox = ref<HTMLElement | null>(null);
const durationInput = ref<HTMLInputElement | null>(null);
const helpBox = ref<HTMLElement | null>(null);
const helpClose = ref<HTMLButtonElement | null>(null);
const instanceId = useId() ?? 'stage';

const menu = ref<'none' | 'more' | 'other'>('none');
const showMoreAmbients = ref(false);
const helpOpen = ref(false);
// O modo de projeção liga-se com o palco (o que se projeta): enquanto está à
// vista, os avisos só do professor esperam pela saída. No ecrã de escolha e nas
// preferências, os avisos mostram-se normalmente.
useProjectionScope();

const { notice: projectionNotice, dismiss: dismissProjectionNotice } =
    useProjectionNotice();
// Um sumário ou TPC com o que parece um dado pessoal espera aqui pela confirmação.
const pendingText = ref<StageConfig | null>(null);
const pendingTextBox = ref<HTMLElement | null>(null);
const pendingTextMessage = computed(() =>
    pendingText.value
        ? privacyHintMessage(privacyHints(projectedTextOf(pendingText.value)))
        : '',
);
const idle = ref(false);
const fading = ref(false);
const liveMessage = ref('');
const toastMessage = ref('');
const showUnlock = ref(false);
const isFullscreen = ref(false);
const customDuration = ref('');
const instrPages = ref(1);

let tickHandle: ReturnType<typeof setInterval> | null = null;
let idleHandle: ReturnType<typeof setTimeout> | null = null;
let afterEndHandle: ReturnType<typeof setTimeout> | null = null;
let fadeHandle: ReturnType<typeof setTimeout> | null = null;
let toastHandle: ReturnType<typeof setTimeout> | null = null;
let unlockHandle: ReturnType<typeof setTimeout> | null = null;
let resizeHandle: ReturnType<typeof setTimeout> | null = null;
let wakeLock: { release: () => Promise<void> } | null = null;
let instrPerPage: number | null = null;
let instrScale = 1;
let helpReturnFocus: HTMLElement | null = null;
let instrMeasureKey = '';
let previousOverflow = '';

// ── Derivados ───────────────────────────────────────────
const ambient = computed(() => findAmbient(session.value?.ambient));
const ambientMarkup = computed(() =>
    ambientBackground(ambient.value.id, `stage-${instanceId}`),
);
const curtainOn = computed(() => !!session.value?.curtain);
const contrastOn = computed(() => !!session.value?.contrast);
const ctxLabel = computed(() => contextLabel(props.context));
const remainingMs = computed(() =>
    session.value ? engine.remaining(session.value, now.value) : 0,
);
const fraction = computed(() =>
    session.value ? engine.remainingFraction(session.value, now.value) : 0,
);
const clockText = computed(() => engine.formatClock(now.value));
const isTimer = computed(() => session.value?.kind === 'timer');
const isEnded = computed(() => session.value?.state === 'ended');
const isPaused = computed(() => session.value?.state === 'paused');
const timerActive = computed(
    () => !!session.value && engine.isTimerActive(session.value),
);
const canSubtract = computed(
    () => !!session.value && engine.canSubtract(session.value, 1, now.value),
);
const elapsedText = computed(() =>
    session.value
        ? engine.formatMinutes(Math.max(0, now.value - session.value.startedAt))
        : '',
);
const hasSummary = computed(() => !!props.context?.summary?.trim());
const hasInstructions = computed(
    () =>
        !!session.value &&
        session.value.kind !== 'text' &&
        instructionLines(session.value.cfg.instructions).length > 0,
);
const phraseVisible = computed(
    () => !!session.value?.phrase && !session.value.hidePhrase,
);
const digits = computed(() => {
    const current = session.value;

    if (!current) {
        return '';
    }

    if (current.kind === 'clock') {
        return clockText.value;
    }

    if (current.kind !== 'timer') {
        return '';
    }

    if (current.state === 'ended') {
        return '00:00';
    }

    return current.clockOnly
        ? clockText.value
        : engine.formatRemaining(remainingMs.value);
});
const digitList = computed(() => [...digits.value]);
const warm = computed(
    () =>
        prefs.value.aviso30 &&
        session.value?.kind === 'timer' &&
        session.value.state === 'running' &&
        remainingMs.value <= 30_000 &&
        remainingMs.value > 0,
);
const closingVariant = computed(() =>
    ambient.value.id === 'marcador' && prefs.value.marcadorFecho !== 'atual'
        ? `fecho-${prefs.value.marcadorFecho}`
        : '',
);
const stageClasses = computed(() => {
    const current = session.value;

    return [
        'lp-stage',
        `amb-${ambient.value.id}`,
        {
            dark: ambient.value.tone === 'escuro',
            boost: contrastOn.value,
            idle: idle.value,
            warm: warm.value,
            'hide-time': !!current?.hideTime && current.kind === 'timer',
            'hide-phrase': !phraseVisible.value,
            'has-instr': hasInstructions.value,
            'clock-only': !!current?.clockOnly && current.kind === 'timer',
        },
        closingVariant.value,
    ];
});
const ribbonStyle = computed(() =>
    isEnded.value
        ? undefined
        : { transform: `scaleY(${Math.max(0.04, fraction.value).toFixed(4)})` },
);
const progressStyle = computed(() => ({
    transform: `scaleX(${fraction.value.toFixed(4)})`,
}));
const featuredAmbients = computed(() =>
    FEATURED_AMBIENTS.map((id) => findAmbient(id)),
);
const otherAmbients = computed(() =>
    AMBIENTS.filter((item) => !FEATURED_AMBIENTS.includes(item.id)),
);
const showAllAmbients = computed(
    () =>
        showMoreAmbients.value || !FEATURED_AMBIENTS.includes(ambient.value.id),
);
const myActivities = computed(() => props.store.state.minhas.slice(0, 6));
const mineOpen = ref(false);

// D-7: fechar ou trocar de menu (por qualquer caminho) volta a fechar a lista.
watch(menu, (current) => {
    if (current !== 'other') {
        mineOpen.value = false;
    }
});
const canFullscreen = computed(
    () =>
        typeof document !== 'undefined' &&
        !!document.documentElement?.requestFullscreen,
);

const SHORTCUTS: [string, string][] = [
    ['Espaço', 'Pausar / retomar'],
    ['↑ / ↓', '+1 min / −1 min'],
    ['Shift + ↑', '+5 min'],
    ['[ / ]', 'Página anterior / seguinte das instruções'],
    ['T', 'Ocultar / mostrar o tempo'],
    ['H', 'Mostrar / ocultar a hora'],
    ['N', 'Outra frase'],
    ['Ctrl + .  ou  B', 'Cortina: pôr e tirar (nada mais a tira)'],
    ['F', 'Ecrã inteiro'],
    ['?', 'Estes atalhos'],
    ['Esc', 'Fechar menus (sai também do ecrã inteiro — limite do navegador)'],
];

// ── Estado ──────────────────────────────────────────────
function commit(next: StageSession | null): void {
    props.store.setRun(next);
}

function update(change: (current: StageSession, at: number) => StageSession) {
    const current = session.value;

    if (!current) {
        return;
    }

    const at = Date.now();

    now.value = at;

    const next = change(current, at);

    if (next !== current) {
        commit(next);
    }
}

function closingOf(current: StageSession, at: number) {
    const result = closingFor(
        current.cfg,
        prefs.value,
        props.store.state.frases,
        at,
    );

    if (result.recentes !== props.store.state.frases.recentes) {
        props.store.updatePhrases({ recentes: result.recentes });
    }

    return { title: result.title, phrase: result.phrase };
}

/** Dá a contagem por acabada, toca (se for caso disso) e agenda o «depois do fim». */
function conclude(next: StageSession, at: number): void {
    const chime = engine.shouldChime(next, at);
    const marked = engine.markChimed(next);

    commit(marked);
    liveMessage.value = '';
    void nextTick(() => {
        liveMessage.value = 'Tempo terminado.';
    });

    if (chime) {
        const sound =
            marked.cfg.sound && marked.cfg.sound !== 'pref'
                ? marked.cfg.sound
                : prefs.value.som;

        void playSound(sound, prefs.value.volume).then((played) => {
            if (!played) {
                showUnlock.value = true;
            }
        });
    }

    scheduleAfterEnd(marked);
}

function scheduleAfterEnd(ended: StageSession): void {
    clearAfterEnd();

    const behaviour = prefs.value.depoisDoFim;

    if (behaviour === 'manter') {
        return;
    }

    afterEndHandle = setTimeout(() => {
        const current = session.value;

        if (
            !current ||
            current.sid !== ended.sid ||
            current.state !== 'ended'
        ) {
            return;
        }

        // D-7: só se projeta o que o professor escolhe em «Mostrar no ecrã».
        // Sozinho, o ecrã nunca mostra o sumário (nem nenhum texto): uma
        // preferência antiga «sumario» fica ecrã neutro, e o sumário fica a um
        // clique, no botão «Sumário» da barra.
        if (behaviour === 'neutro' || behaviour === 'sumario') {
            startConfig(neutralConfig());
        }
    }, AFTER_END_DELAY_MS);
}

function clearAfterEnd(): void {
    if (afterEndHandle) {
        clearTimeout(afterEndHandle);
        afterEndHandle = null;
    }
}

function tick(): void {
    const at = Date.now();

    now.value = at;

    const current = session.value;

    if (!current) {
        return;
    }

    if (engine.hasReachedEnd(current, at)) {
        conclude(engine.finish(current, at, closingOf(current, at)), at);

        return;
    }

    const rotation = prefs.value.rotacao;

    if (
        rotation &&
        current.phrase &&
        !current.hidePhrase &&
        !current.cfg.startMessage &&
        !fading.value &&
        (current.state === 'running' || current.state === 'open') &&
        at - current.phraseAt > rotation * MINUTE
    ) {
        nextPhrase(true);
    }
}

// ── Ações do professor ──────────────────────────────────
/**
 * Projeta um texto da aula (sumário, TPC). Se parecer conter um dado pessoal e
 * ainda não tiver sido confirmado nesta página, pergunta primeiro — dizendo só a
 * categoria, nunca o trecho, porque esta pergunta também pode estar a ser vista.
 */
function startText(cfg: StageConfig): void {
    if (configNeedsProjectionCheck(cfg)) {
        closeMenus();
        pendingText.value = cfg;
        void nextTick(() =>
            pendingTextBox.value
                ?.querySelector<HTMLButtonElement>('button.close')
                ?.focus(),
        );

        return;
    }

    startConfig(cfg);
}

function confirmPendingText(): void {
    const cfg = pendingText.value;

    pendingText.value = null;

    if (cfg) {
        confirmConfigForProjection(cfg);
        startConfig(cfg);
        void nextTick(() => root.value?.focus({ preventScroll: true }));
    }
}

function cancelPendingText(): void {
    pendingText.value = null;
    void nextTick(() => root.value?.focus({ preventScroll: true }));
}

function startConfig(cfg: StageConfig): void {
    clearAfterEnd();

    const { session: next, recentes } = beginSession(
        cfg,
        props.store.state,
        Date.now(),
        session.value,
        { lessonUlid: props.context?.lesson_ulid ?? null },
    );

    if (recentes !== props.store.state.frases.recentes) {
        props.store.updatePhrases({ recentes });
    }

    commit(next);
    closeMenus();
}

function toggle(): void {
    update((current, at) => engine.toggle(current, at));
}

function add(minutes: number): void {
    clearAfterEnd();
    update((current, at) => engine.add(current, minutes, at));
}

function sub(minutes: number): void {
    update((current, at) => engine.sub(current, minutes, at));
}

function setDuration(minutes: number): void {
    const bounded = Math.min(MAX_MINUTES, Math.round(minutes));

    if (!(bounded > 0)) {
        return;
    }

    clearAfterEnd();
    update((current, at) => engine.setDuration(current, bounded, at));
    closeMenus();
}

function submitCustomDuration(): void {
    const value = Number(customDuration.value);

    if (value > 0) {
        customDuration.value = '';
        setDuration(value);
    }
}

function noLimit(): void {
    clearAfterEnd();
    update((current) => engine.noLimit(current));
}

function restart(): void {
    clearAfterEnd();
    update((current, at) => engine.restart(current, at));
    closeMenus();
}

function endNow(): void {
    const current = session.value;

    if (!current || current.state === 'ended') {
        return;
    }

    const at = Date.now();

    now.value = at;
    conclude(engine.endNow(current, at, closingOf(current, at)), at);
    closeMenus();
}

function toggleHideTime(): void {
    update((current) => engine.toggleHideTime(current));
}

function toggleShowClock(): void {
    update((current) => engine.toggleShowClock(current));
}

function toggleClockOnly(): void {
    update((current) => engine.toggleClockOnly(current));
}

function toggleHidePhrase(): void {
    update((current) => engine.toggleHidePhrase(current));
}

function nextPhrase(soft: boolean): void {
    const current = session.value;

    if (!current) {
        return;
    }

    const pick = pickPhrase(
        {
            category: current.cfg.category,
            durationMinutes: current.cfg.durationMinutes,
        },
        prefs.value,
        props.store.state.frases,
        Date.now(),
    );

    if (!pick.phrase) {
        return;
    }

    const chosen = { id: pick.phrase.id, text: pick.phrase.text };
    const apply = () => {
        fading.value = false;
        props.store.updatePhrases({ recentes: pick.recentes });
        update((latest, at) =>
            latest.sid === current.sid
                ? engine.setPhrase(latest, chosen, at)
                : latest,
        );
    };

    if (soft) {
        fading.value = true;
        fadeHandle = setTimeout(apply, SOFT_PHRASE_MS);
    } else {
        apply();
    }
}

/** Contraste reforçado só desta vez: não mexe na preferência. */
function toggleContrast(): void {
    update((current) => engine.toggleContrast(current));
}

/** Gesto explícito: o contraste atual passa a ser a preferência. */
function saveContrast(): void {
    props.store.updatePrefs({ contraste: contrastOn.value });
    showToast(
        contrastOn.value
            ? 'Contraste reforçado guardado como preferência.'
            : 'Contraste normal guardado como preferência.',
    );
    closeMenus();
}

function chooseAmbient(id: string): void {
    // Mudar de ambiente na aula vale só desta vez.
    update((current) => engine.setAmbient(current, id));
}

function saveAmbient(): void {
    const current = session.value;

    if (!current) {
        return;
    }

    const id = findAmbient(current.ambient).id;

    props.store.updatePrefs({ ambiente: id });

    if (current.cfg.activityId === 'leitura') {
        props.store.updateReading({ amb: id });
    } else if (current.cfg.activityId) {
        const mine = props.store.state.minhas.find(
            (item) => item.id === current.cfg.activityId,
        );

        if (mine) {
            props.store.saveActivity({ ...mine, amb: id });
        }
    }

    showToast('Ambiente guardado como preferência.');
    closeMenus();
}

function setCurtain(on: boolean): void {
    update((current) => engine.setCurtain(current, on));

    if (on) {
        closeMenus();
        helpOpen.value = false;
        helpReturnFocus = null;
        // O que fica por baixo passa a `inert`: o foco não pode ficar lá.
        void nextTick(() => root.value?.focus({ preventScroll: true }));
    }
}

function toggleCurtain(): void {
    setCurtain(!session.value?.curtain);
}

function changeInstrPage(delta: number): void {
    if (instrPages.value < 2) {
        return;
    }

    update((current) =>
        engine.setInstrPage(
            current,
            current.instrPage + delta,
            instrPages.value,
        ),
    );
}

function toggleFullscreen(): void {
    if (typeof document === 'undefined') {
        return;
    }

    if (document.fullscreenElement) {
        void document.exitFullscreen?.().catch(() => undefined);
    } else {
        void document.documentElement
            .requestFullscreen?.()
            .catch(() => undefined);
    }
}

function activateSound(): void {
    unlockAudio();
    showUnlock.value = false;
}

/** Sair fecha o palco e volta ao início da Sala de Aula (nunca ao Painel). */
function exit(): void {
    closeMenus();
    emit('exit');
}

function startReading(): void {
    startConfig(readingConfig(props.store.state));
}

function startMine(id: string): void {
    const mine = props.store.state.minhas.find((item) => item.id === id);

    if (mine) {
        startConfig(myActivityConfig(mine));
    }
}

// ── Menus, ajuda e aviso ────────────────────────────────
function toggleMenu(which: 'more' | 'other'): void {
    menu.value = menu.value === which ? 'none' : which;
    wakeControls();
}

function closeMenus(): void {
    menu.value = 'none';
    showMoreAmbients.value = false;
    // D-7: a lista das atividades guardadas volta a fechar com o menu.
    mineOpen.value = false;
}

function openHelp(): void {
    closeMenus();
    helpReturnFocus =
        typeof document !== 'undefined'
            ? (document.activeElement as HTMLElement | null)
            : null;
    helpOpen.value = true;
    void nextTick(() => helpClose.value?.focus());
}

function closeHelp(): void {
    if (!helpOpen.value) {
        return;
    }

    helpOpen.value = false;

    const target = helpReturnFocus;

    helpReturnFocus = null;
    void nextTick(() => {
        if (target && target.isConnected) {
            target.focus();
        } else {
            root.value?.focus({ preventScroll: true });
        }
    });
}

/** Prende o Tab dentro do diálogo de atalhos. */
function trapHelpFocus(event: KeyboardEvent): void {
    trapFocusIn(helpBox.value, event);
}

function trapFocusIn(box: HTMLElement | null, event: KeyboardEvent): void {
    if (event.key !== 'Tab' || !box) {
        return;
    }

    const focusable = [
        ...box.querySelectorAll<HTMLElement>(
            'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])',
        ),
    ];

    if (!focusable.length) {
        event.preventDefault();

        return;
    }

    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    const active = document.activeElement;

    if (event.shiftKey && (active === first || !box.contains(active))) {
        event.preventDefault();
        last.focus();
    } else if (!event.shiftKey && (active === last || !box.contains(active))) {
        event.preventDefault();
        first.focus();
    }
}

function showToast(message: string): void {
    toastMessage.value = message;

    if (toastHandle) {
        clearTimeout(toastHandle);
    }

    toastHandle = setTimeout(() => {
        toastMessage.value = '';
    }, 4_000);
}

// ── Mostrar / esconder controlos ────────────────────────
function wakeControls(): void {
    idle.value = false;

    if (idleHandle) {
        clearTimeout(idleHandle);
    }

    idleHandle = setTimeout(() => {
        const busy =
            menu.value !== 'none' ||
            helpOpen.value ||
            pendingText.value !== null ||
            session.value?.state === 'paused';

        if (!busy) {
            idle.value = true;
        }
    }, prefs.value.esconderApos * 1000);
}

// ── Instruções paginadas ────────────────────────────────
function renderInstructions(): void {
    const box = instrBox.value;
    const current = session.value;

    if (!box || !current) {
        return;
    }

    const layout = instructionLayout(
        current.kind === 'text' ? '' : current.cfg.instructions,
    );

    if (!layout.items.length) {
        box.innerHTML = '';
        box.style.removeProperty('--instr-scale');
        instrPages.value = 1;

        return;
    }

    const width = typeof window !== 'undefined' ? window.innerWidth : 0;
    const height = typeof window !== 'undefined' ? window.innerHeight : 0;
    const key = [
        width,
        height,
        current.cfg.instructions,
        ambient.value.id,
        phraseVisible.value,
        current.hideTime,
        contrastOn.value,
    ].join('|');

    if (instrPerPage === null || key !== instrMeasureKey) {
        const main = mainBox.value;
        const fit = fitInstructions(
            layout.items.length,
            (perPage, page, scale) => {
                box.style.setProperty('--instr-scale', String(scale));
                box.innerHTML = instructionsHtml(layout, perPage, page);

                return !main || main.scrollHeight <= main.clientHeight + 2;
            },
        );

        instrPerPage = fit.perPage;
        instrScale = fit.scale;
        instrMeasureKey = key;
    }

    const pages = pageCount(layout.items.length, instrPerPage);

    instrPages.value = pages;

    const page = Math.max(0, Math.min(pages - 1, current.instrPage));

    box.style.setProperty('--instr-scale', String(instrScale));
    box.innerHTML = instructionsHtml(layout, instrPerPage, page);

    if (page !== current.instrPage) {
        commit(engine.setInstrPage(current, page, pages));
    }
}

watch(
    () => [
        session.value?.sid,
        session.value?.cfg.instructions,
        session.value?.instrPage,
        session.value?.kind,
        session.value?.hideTime,
        ambient.value.id,
        phraseVisible.value,
        contrastOn.value,
    ],
    () => renderInstructions(),
    { flush: 'post' },
);

watch(
    () => session.value?.sid,
    () => {
        clearAfterEnd();
        fading.value = false;

        if (fadeHandle) {
            clearTimeout(fadeHandle);
            fadeHandle = null;
        }
    },
);

watch(menu, () => wakeControls());

// ── Teclado ─────────────────────────────────────────────
function isTyping(target: EventTarget | null): boolean {
    const element = target as HTMLElement | null;
    const tag = element?.tagName?.toLowerCase() ?? '';

    return (
        tag === 'input' ||
        tag === 'textarea' ||
        tag === 'select' ||
        !!element?.isContentEditable
    );
}

/** Um controlo com foco já trata Espaço/Enter por si: o atalho não se soma. */
function isActivatable(target: EventTarget | null): boolean {
    const element = target as HTMLElement | null;

    return !!element?.closest?.('button, a, [role="menuitem"]');
}

function onKeydown(event: KeyboardEvent): void {
    const current = session.value;

    // Uma tecla mantida premida não repete nenhuma ação. Com o ecrã neutro de
    // saída à vista, o palco por baixo não reage.
    if (!current || event.repeat || isExitPending()) {
        return;
    }

    const typing = isTyping(event.target);
    const altGraph = event.getModifierState?.('AltGraph') ?? false;

    if ((event.ctrlKey || event.metaKey) && !altGraph && event.key === '.') {
        event.preventDefault();
        toggleCurtain();

        return;
    }

    // Com a cortina posta, só Ctrl+. e B (fora de campos de texto) atuam.
    if (current.curtain) {
        if (
            !typing &&
            !event.ctrlKey &&
            !event.metaKey &&
            !event.altKey &&
            (event.key === 'b' || event.key === 'B')
        ) {
            event.preventDefault();
            toggleCurtain();
        } else if (
            (event.key === ' ' || event.key === 'Enter') &&
            !curtainFocusable(event.target)
        ) {
            // Nada por baixo da cortina reage (o resto do palco está `inert`;
            // o Tab só alcança «Mostrar o ecrã»).
            event.preventDefault();
        }

        return;
    }

    if (event.key === 'Escape') {
        if (pendingText.value) {
            cancelPendingText();
        } else if (helpOpen.value) {
            closeHelp();
        } else if (menu.value !== 'none') {
            closeMenus();
        }

        return;
    }

    if (helpOpen.value || pendingText.value || typing) {
        return;
    }

    // AltGr (Ctrl+Alt no Windows) só serve para escrever [ e ] em alguns teclados.
    const bracket = event.key === '[' || event.key === ']';

    if (
        (event.ctrlKey || event.metaKey || event.altKey) &&
        !(altGraph && bracket)
    ) {
        return;
    }

    if (
        (event.key === ' ' || event.key === 'Enter') &&
        isActivatable(event.target)
    ) {
        return;
    }

    wakeControls();

    // Setas e Espaço só mexem numa contagem: num sumário, relógio, ecrã neutro
    // ou «sem limite» não fazem nada (só os botões explícitos convertem).
    const timerActions: Record<string, () => void> =
        current.kind === 'timer'
            ? {
                  ' ': toggle,
                  ArrowUp: () => add(event.shiftKey ? 5 : 1),
                  ArrowDown: () => sub(1),
              }
            : {
                  ' ': () => undefined,
                  ArrowUp: () => undefined,
                  ArrowDown: () => undefined,
              };
    const actions: Record<string, () => void> = {
        ...timerActions,
        b: toggleCurtain,
        t: toggleHideTime,
        h: toggleShowClock,
        n: () => nextPhrase(false),
        f: toggleFullscreen,
        '[': () => changeInstrPage(-1),
        ']': () => changeInstrPage(1),
        '?': openHelp,
    };
    const action = actions[event.key] ?? actions[event.key.toLowerCase()];

    if (action) {
        event.preventDefault();
        action();
    }
}

function curtainFocusable(target: EventTarget | null): boolean {
    const element = target as HTMLElement | null;

    return !!element?.closest?.('.st-curtain');
}

// ── Ecrã ────────────────────────────────────────────────
async function requestWakeLock(): Promise<void> {
    if (typeof navigator === 'undefined' || typeof document === 'undefined') {
        return;
    }

    const wakeLockApi = (
        navigator as Navigator & {
            wakeLock?: {
                request: (type: 'screen') => Promise<{
                    release: () => Promise<void>;
                    addEventListener: (
                        type: string,
                        listener: () => void,
                    ) => void;
                }>;
            };
        }
    ).wakeLock;

    if (!wakeLockApi || document.visibilityState !== 'visible' || wakeLock) {
        return;
    }

    try {
        const sentinel = await wakeLockApi.request('screen');

        wakeLock = sentinel;
        sentinel.addEventListener('release', () => {
            wakeLock = null;
        });
    } catch {
        // Sem permissão: não é crítico.
    }
}

function onVisibilityChange(): void {
    if (document.visibilityState === 'visible') {
        tick();
        void requestWakeLock();
    }
}

function onFullscreenChange(): void {
    isFullscreen.value = !!document.fullscreenElement;
}

function onResize(): void {
    if (resizeHandle) {
        clearTimeout(resizeHandle);
    }

    resizeHandle = setTimeout(() => renderInstructions(), 150);
}

onMounted(() => {
    const current = session.value;

    if (current) {
        const restored = engine.restoreSession(current, Date.now());

        if (restored !== current) {
            commit(restored);
        }
    }

    previousOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    document.addEventListener('keydown', onKeydown);
    document.addEventListener('visibilitychange', onVisibilityChange);
    document.addEventListener('fullscreenchange', onFullscreenChange);
    window.addEventListener('resize', onResize);
    isFullscreen.value = !!document.fullscreenElement;
    tickHandle = setInterval(tick, TICK_MS);
    tick();
    wakeControls();
    renderInstructions();
    void requestWakeLock();
    // Depois de recarregar não houve gesto: o navegador não deixa tocar.
    unlockHandle = setTimeout(() => {
        showUnlock.value = prefs.value.som !== 'nenhum' && !audioReady();
    }, 600);
    root.value?.focus({ preventScroll: true });
});

onBeforeUnmount(() => {
    for (const handle of [
        idleHandle,
        afterEndHandle,
        fadeHandle,
        toastHandle,
        unlockHandle,
        resizeHandle,
    ]) {
        if (handle) {
            clearTimeout(handle);
        }
    }

    if (tickHandle) {
        clearInterval(tickHandle);
    }

    document.removeEventListener('keydown', onKeydown);
    document.removeEventListener('visibilitychange', onVisibilityChange);
    document.removeEventListener('fullscreenchange', onFullscreenChange);
    window.removeEventListener('resize', onResize);
    document.body.style.overflow = previousOverflow;

    if (document.fullscreenElement) {
        void document.exitFullscreen?.().catch(() => undefined);
    }

    if (wakeLock) {
        void wakeLock.release().catch(() => undefined);
        wakeLock = null;
    }
});

defineExpose({ tick });
</script>

<template>
    <div
        v-if="session"
        ref="root"
        :class="stageClasses"
        :data-kind="session.kind"
        :data-state="session.state"
        role="region"
        aria-label="Apresentação na sala"
        tabindex="-1"
        data-test="classroom-stage"
        @mousemove="wakeControls"
        @pointerdown="wakeControls"
    >
        <!-- Tudo menos a cortina: `inert` e escondido dos leitores de ecrã enquanto a cortina está posta. -->
        <div
            class="st-layer"
            :inert="curtainOn || undefined"
            :aria-hidden="curtainOn ? 'true' : undefined"
            data-test="stage-layer"
        >
            <!-- eslint-disable-next-line vue/no-v-html -- SVG gerado em código, sem texto do utilizador -->
            <div class="bg" aria-hidden="true" v-html="ambientMarkup" />
            <div class="warm-veil" aria-hidden="true" />
            <div class="ribbon" aria-hidden="true">
                <i :style="ribbonStyle" />
            </div>

            <header class="st-top">
                <span class="st-eyebrow">{{ session.cfg.eyebrow || '' }}</span>
                <span
                    v-if="session.showClock && session.kind !== 'clock'"
                    class="st-clock"
                    data-test="stage-clock"
                    >{{ clockText }}</span
                >
            </header>

            <div
                class="st-status-live"
                aria-live="polite"
                data-test="stage-status"
            >
                <div v-if="isPaused" class="st-status">Em pausa</div>
            </div>

            <main ref="mainBox" class="st-main">
                <div
                    class="st-timer"
                    aria-hidden="true"
                    data-test="stage-timer"
                >
                    <span
                        v-for="(character, index) in digitList"
                        :key="index"
                        :class="character === ':' ? 'c' : 'd'"
                        >{{ character }}</span
                    >
                </div>
                <div class="st-label">
                    {{
                        session.kind === 'clock'
                            ? session.cfg.label || 'Hora atual'
                            : session.cfg.label || ''
                    }}
                </div>
                <div
                    ref="instrBox"
                    class="st-instr"
                    data-test="stage-instructions"
                />
                <blockquote
                    class="st-phrase"
                    :class="{ fading }"
                    data-test="stage-phrase"
                >
                    {{ session.phrase ? quoted(session.phrase.text) : '' }}
                </blockquote>
            </main>

            <section class="st-closing" data-test="stage-closing">
                <h2 class="st-thanks">{{ session.closing?.title ?? '' }}</h2>
                <p class="st-closing-phrase">
                    {{
                        session.closing?.phrase
                            ? quoted(session.closing.phrase)
                            : ''
                    }}
                </p>
            </section>

            <section v-if="session.kind === 'text'" class="st-text">
                <div class="tt-h">{{ session.cfg.textHeading || '' }}</div>
                <h2 class="tt-title">{{ session.cfg.name }}</h2>
                <div class="tt-body">{{ session.cfg.text || '' }}</div>
                <div v-if="session.cfg.sub" class="tt-sub">
                    <b>{{ session.cfg.sub.heading }}</b
                    >{{ session.cfg.sub.text }}
                </div>
            </section>

            <footer class="st-bottom">
                <span class="st-brand">
                    <AppLogoIcon class="ic" />
                    <AppLogoWordmark class="wm" />
                </span>
                <span class="st-ctx">{{ ctxLabel }}</span>
            </footer>

            <div class="st-progress" aria-hidden="true">
                <i :style="progressStyle" />
            </div>

            <div class="st-closing-art" aria-hidden="true">
                <svg
                    viewBox="0 0 120 140"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2.2"
                    stroke-linecap="round"
                    stroke-linejoin="round"
                >
                    <path d="M22 18h68a8 8 0 0 1 8 8v92a8 8 0 0 1-8 8H22z" />
                    <path d="M22 18a10 10 0 0 0-10 10v88a10 10 0 0 0 10 10" />
                    <path d="M36 44h44M36 56h36" />
                    <path
                        d="M70 126v12l6-5 6 5v-12"
                        stroke="#E9A53A"
                        fill="#F4BB57"
                    />
                </svg>
            </div>

            <!-- Barra de controlos do professor -->
            <nav
                class="st-controls"
                aria-label="Controlos do professor"
                data-test="stage-controls"
                @click.stop
            >
                <template v-if="isTimer && !isEnded">
                    <button
                        type="button"
                        :disabled="!canSubtract"
                        aria-label="Retirar 1 minuto (↓)"
                        title="Retirar 1 minuto (↓)"
                        data-test="stage-sub1"
                        @click="sub(1)"
                    >
                        −1 min
                    </button>
                    <button
                        type="button"
                        aria-label="Acrescentar 1 minuto (↑)"
                        title="Acrescentar 1 minuto (↑)"
                        data-test="stage-add1"
                        @click="add(1)"
                    >
                        +1 min
                    </button>
                    <button
                        type="button"
                        aria-label="Acrescentar 5 minutos (Shift+↑)"
                        title="Acrescentar 5 minutos (Shift+↑)"
                        @click="add(5)"
                    >
                        +5 min
                    </button>
                    <button
                        type="button"
                        aria-label="Acrescentar 10 minutos"
                        title="Acrescentar 10 minutos"
                        @click="add(10)"
                    >
                        +10 min
                    </button>
                    <span class="sep" />
                    <button
                        type="button"
                        class="pri"
                        :aria-label="
                            isPaused ? 'Retomar (Espaço)' : 'Pausar (Espaço)'
                        "
                        :title="
                            isPaused ? 'Retomar (Espaço)' : 'Pausar (Espaço)'
                        "
                        data-test="stage-toggle"
                        @click="toggle"
                    >
                        {{ isPaused ? 'Retomar' : 'Pausar' }}
                    </button>
                    <button
                        type="button"
                        title="Continuar sem temporizador"
                        data-test="stage-nolimit"
                        @click="noLimit"
                    >
                        Sem limite
                    </button>
                    <span class="sep" />
                </template>

                <template v-else-if="isTimer && isEnded">
                    <button
                        type="button"
                        title="Prolongar 1 minuto"
                        data-test="stage-extend1"
                        @click="add(1)"
                    >
                        +1 min
                    </button>
                    <button
                        type="button"
                        title="Prolongar 5 minutos"
                        @click="add(5)"
                    >
                        +5 min
                    </button>
                    <span class="sep" />
                    <button
                        v-if="hasSummary"
                        type="button"
                        title="Mostrar no ecrã o sumário da aula"
                        data-test="stage-bar-summary"
                        @click="startText(summaryConfig(context))"
                    >
                        Sumário
                    </button>
                    <button
                        type="button"
                        title="Ecrã neutro, sem conteúdo"
                        @click="startConfig(neutralConfig())"
                    >
                        Ecrã neutro
                    </button>
                    <span class="sep" />
                </template>

                <template v-else-if="session.kind === 'open'">
                    <span class="st-elapsed"
                        >Sem limite · <span>{{ elapsedText }}</span></span
                    >
                    <button
                        type="button"
                        title="Voltar a contar: 5 minutos"
                        data-test="stage-count5"
                        @click="add(5)"
                    >
                        Contar 5
                    </button>
                    <button
                        type="button"
                        title="Voltar a contar: 10 minutos"
                        @click="add(10)"
                    >
                        Contar 10
                    </button>
                    <button
                        type="button"
                        title="Terminar este momento com a mensagem de fim"
                        data-test="stage-endnow"
                        @click="endNow"
                    >
                        Terminar
                    </button>
                    <span class="sep" />
                </template>

                <template v-else>
                    <button
                        type="button"
                        title="Iniciar um temporizador de 5 minutos"
                        @click="add(5)"
                    >
                        Temporizador 5 min
                    </button>
                    <button
                        type="button"
                        title="Iniciar um temporizador de 10 minutos"
                        @click="add(10)"
                    >
                        10 min
                    </button>
                    <span class="sep" />
                </template>

                <button
                    type="button"
                    :class="{ pri: isEnded }"
                    :aria-expanded="menu === 'other'"
                    title="Iniciar outra atividade"
                    data-test="stage-other"
                    @click="toggleMenu('other')"
                >
                    Outra atividade ▸
                </button>

                <template v-if="instrPages > 1 && !isEnded">
                    <span class="sep" />
                    <button
                        type="button"
                        aria-label="Página anterior das instruções ([)"
                        title="Página anterior das instruções ([)"
                        :disabled="session.instrPage === 0"
                        data-test="stage-instr-prev"
                        @click="changeInstrPage(-1)"
                    >
                        ◂
                    </button>
                    <span class="st-pager">
                        Instruções {{ session.instrPage + 1 }}/{{ instrPages }}
                    </span>
                    <button
                        type="button"
                        aria-label="Página seguinte das instruções (])"
                        title="Página seguinte das instruções (])"
                        :disabled="session.instrPage >= instrPages - 1"
                        data-test="stage-instr-next"
                        @click="changeInstrPage(1)"
                    >
                        ▸
                    </button>
                </template>

                <button
                    type="button"
                    title="Ocultar o ecrã já (Ctrl+. ou B)"
                    data-test="stage-hide"
                    @click="setCurtain(true)"
                >
                    Ocultar
                </button>
                <button
                    type="button"
                    aria-label="Mais opções e atalhos"
                    title="Mais opções e atalhos"
                    :aria-expanded="menu === 'more'"
                    data-test="stage-more"
                    @click="toggleMenu('more')"
                >
                    ⋯
                </button>
            </nav>

            <!-- Menu ⋯ -->
            <div
                v-if="menu === 'more'"
                class="st-pop"
                role="menu"
                aria-label="Mais opções"
                data-test="stage-menu"
                @click.stop
            >
                <div class="grp">Ambiente</div>
                <div class="chips">
                    <button
                        v-for="item in featuredAmbients"
                        :key="item.id"
                        type="button"
                        class="chip"
                        :aria-pressed="session.ambient === item.id"
                        @click="chooseAmbient(item.id)"
                    >
                        {{ item.name }}
                    </button>
                    <template v-if="showAllAmbients">
                        <button
                            v-for="item in otherAmbients"
                            :key="item.id"
                            type="button"
                            class="chip"
                            :aria-pressed="session.ambient === item.id"
                            @click="chooseAmbient(item.id)"
                        >
                            {{ item.name }}
                        </button>
                    </template>
                    <button
                        v-else
                        type="button"
                        class="chip"
                        @click="showMoreAmbients = true"
                    >
                        Mais ambientes…
                    </button>
                </div>
                <button type="button" role="menuitem" @click="saveAmbient">
                    <span>Guardar este ambiente como preferência</span>
                </button>

                <div class="grp">Apresentação</div>
                <button
                    v-if="isTimer"
                    type="button"
                    role="menuitem"
                    @click="toggleHideTime"
                >
                    <span>{{
                        session.hideTime
                            ? 'Mostrar o tempo'
                            : 'Ocultar o tempo (fica o ambiente)'
                    }}</span
                    ><kbd>T</kbd>
                </button>
                <button type="button" role="menuitem" @click="toggleShowClock">
                    <span>{{
                        session.showClock
                            ? 'Ocultar a hora'
                            : 'Mostrar a hora atual'
                    }}</span
                    ><kbd>H</kbd>
                </button>
                <button
                    v-if="timerActive"
                    type="button"
                    role="menuitem"
                    @click="toggleClockOnly"
                >
                    <span>{{
                        session.clockOnly
                            ? 'Voltar a mostrar o tempo'
                            : 'Mostrar só a hora'
                    }}</span>
                </button>
                <template v-if="session.phrase || session.hidePhrase">
                    <button
                        type="button"
                        role="menuitem"
                        @click="nextPhrase(false)"
                    >
                        <span>Outra frase</span><kbd>N</kbd>
                    </button>
                    <button
                        type="button"
                        role="menuitem"
                        @click="toggleHidePhrase"
                    >
                        <span>{{
                            session.hidePhrase
                                ? 'Mostrar a frase'
                                : 'Ocultar a frase'
                        }}</span>
                    </button>
                </template>
                <button
                    type="button"
                    role="menuitem"
                    data-test="stage-menu-contrast"
                    @click="toggleContrast"
                >
                    <span>{{
                        contrastOn
                            ? 'Contraste normal'
                            : 'Contraste reforçado (projetor fraco)'
                    }}</span>
                </button>
                <button
                    v-if="contrastOn !== prefs.contraste"
                    type="button"
                    role="menuitem"
                    data-test="stage-menu-save-contrast"
                    @click="saveContrast"
                >
                    <span>Guardar este contraste como preferência</span>
                </button>
                <button
                    type="button"
                    role="menuitem"
                    data-test="stage-menu-curtain"
                    @click="setCurtain(true)"
                >
                    <span>Cortina (tapa tudo)</span><kbd>Ctrl+.</kbd>
                </button>

                <div class="grp">Tempo</div>
                <div class="st-duration">
                    <span>Nova duração</span>
                    <button
                        v-for="minutes in [5, 10, 15, 20]"
                        :key="minutes"
                        type="button"
                        class="chip"
                        :data-test="`stage-duration-${minutes}`"
                        @click="setDuration(minutes)"
                    >
                        {{ minutes }}
                    </button>
                    <input
                        ref="durationInput"
                        v-model="customDuration"
                        type="number"
                        min="1"
                        :max="MAX_MINUTES"
                        inputmode="numeric"
                        placeholder="min"
                        aria-label="Outra duração em minutos"
                        @keydown.enter.prevent="submitCustomDuration"
                    />
                    <button
                        type="button"
                        class="chip"
                        @click="submitCustomDuration"
                    >
                        OK
                    </button>
                </div>
                <button
                    v-if="isTimer"
                    type="button"
                    role="menuitem"
                    @click="restart"
                >
                    <span>Recomeçar do início</span>
                </button>
                <button
                    v-if="timerActive"
                    type="button"
                    role="menuitem"
                    data-test="stage-menu-endnow"
                    @click="endNow"
                >
                    <span>Terminar agora, com a mensagem de fim</span>
                </button>

                <div class="grp">Ecrã</div>
                <button type="button" role="menuitem" @click="openHelp">
                    <span>Atalhos de teclado</span><kbd>?</kbd>
                </button>
                <button
                    v-if="canFullscreen"
                    type="button"
                    role="menuitem"
                    @click="toggleFullscreen"
                >
                    <span>{{
                        isFullscreen ? 'Sair do ecrã inteiro' : 'Ecrã inteiro'
                    }}</span
                    ><kbd>F</kbd>
                </button>
                <button
                    type="button"
                    role="menuitem"
                    data-test="stage-exit"
                    @click="exit"
                >
                    <span>Sair</span>
                </button>
            </div>

            <!-- Outra atividade -->
            <div
                v-if="menu === 'other'"
                class="st-pop"
                role="menu"
                aria-label="Iniciar outra atividade"
                data-test="stage-other-menu"
                @click.stop
            >
                <div class="grp">Iniciar outra atividade</div>
                <button
                    type="button"
                    role="menuitem"
                    data-test="stage-other-reading"
                    @click="startReading"
                >
                    <!-- D-7: o palco está projetado; o nome que o professor deu à
                         leitura não aparece aqui. -->
                    <span>Leitura</span
                    ><span class="muted"
                        >{{ store.state.leitura.dur }} min</span
                    >
                </button>
                <!-- D-7: os nomes das atividades guardadas só aparecem se o
                     professor abrir a lista (o palco está projetado). -->
                <button
                    v-if="myActivities.length"
                    type="button"
                    role="menuitem"
                    :aria-expanded="mineOpen"
                    data-test="stage-other-mine-toggle"
                    @click="mineOpen = !mineOpen"
                >
                    <span>{{
                        mineOpen
                            ? 'Esconder as minhas atividades'
                            : `As minhas atividades (${myActivities.length})`
                    }}</span>
                </button>
                <button
                    v-for="item in mineOpen ? myActivities : []"
                    :key="item.id"
                    type="button"
                    role="menuitem"
                    data-test="stage-other-mine"
                    @click="startMine(item.id)"
                >
                    <span>{{ item.nome }}</span
                    ><span class="muted">{{
                        item.dur ? `${item.dur} min` : 'sem tempo'
                    }}</span>
                </button>
                <button
                    type="button"
                    role="menuitem"
                    @click="startConfig(autonomousConfig())"
                >
                    <span>Trabalho autónomo</span
                    ><span class="muted">25 min</span>
                </button>
                <template v-if="context">
                    <button
                        type="button"
                        role="menuitem"
                        data-test="stage-menu-summary"
                        @click="startText(summaryConfig(context))"
                    >
                        <span>Sumário da aula</span>
                    </button>
                    <button
                        type="button"
                        role="menuitem"
                        @click="startText(homeworkConfig(context))"
                    >
                        <span>Trabalho de casa</span>
                    </button>
                </template>
                <button
                    type="button"
                    role="menuitem"
                    @click="startConfig(clockConfig())"
                >
                    <span>Relógio</span>
                </button>
                <button
                    type="button"
                    role="menuitem"
                    data-test="stage-other-neutral"
                    @click="startConfig(neutralConfig())"
                >
                    <span>Ecrã neutro</span>
                </button>
                <div class="grp">Temporizador simples</div>
                <div class="chips">
                    <button
                        v-for="minutes in [5, 10, 15, 20]"
                        :key="minutes"
                        type="button"
                        class="chip"
                        :data-test="`stage-other-timer-${minutes}`"
                        @click="
                            startConfig(quickTimerConfig(store.state, minutes))
                        "
                    >
                        {{ minutes }} min
                    </button>
                </div>
            </div>

            <!-- Atalhos -->
            <div v-if="helpOpen" class="st-help" @click.self="closeHelp">
                <div
                    ref="helpBox"
                    class="box"
                    role="dialog"
                    aria-modal="true"
                    aria-labelledby="stage-help-title"
                    data-test="stage-help"
                    @keydown="trapHelpFocus"
                >
                    <h2 id="stage-help-title">Atalhos de teclado</h2>
                    <table>
                        <tbody>
                            <tr v-for="[key, text] in SHORTCUTS" :key="key">
                                <td>
                                    <kbd>{{ key }}</kbd>
                                </td>
                                <td>{{ text }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <p class="note">
                        Os outros comandos (sem limite, recomeçar, terminar,
                        nova duração) estão na barra e no menu ⋯: não há teclas
                        de uma letra que os disparem por engano. Nenhum atalho
                        atua enquanto se escreve num campo.
                    </p>
                    <button
                        ref="helpClose"
                        type="button"
                        class="close"
                        data-test="stage-help-close"
                        @click="closeHelp"
                    >
                        Fechar
                    </button>
                </div>
            </div>

            <!-- Confirmação antes de projetar um texto com o que parece um dado pessoal -->
            <div
                v-if="pendingText"
                class="st-help"
                @click.self="cancelPendingText"
            >
                <div
                    ref="pendingTextBox"
                    class="box"
                    role="alertdialog"
                    aria-modal="true"
                    aria-labelledby="stage-check-title"
                    aria-describedby="stage-check-text"
                    data-test="stage-projection-check"
                    @keydown="trapFocusIn(pendingTextBox, $event)"
                >
                    <h2 id="stage-check-title">Antes de mostrar no ecrã</h2>
                    <p id="stage-check-text" class="lead">
                        {{ pendingTextMessage }}
                    </p>
                    <p class="note">
                        A verificação é feita só neste aparelho e pode
                        enganar-se. A decisão é sua.
                    </p>
                    <div class="actions">
                        <button
                            type="button"
                            class="close"
                            data-test="stage-projection-cancel"
                            @click="cancelPendingText"
                        >
                            Não mostrar
                        </button>
                        <button
                            type="button"
                            class="close"
                            data-test="stage-projection-confirm"
                            @click="confirmPendingText"
                        >
                            Mostrar assim
                        </button>
                    </div>
                </div>
            </div>

            <button
                v-if="showUnlock"
                type="button"
                class="st-unlock"
                data-test="stage-unlock"
                @click.stop="activateSound"
            >
                Ativar o som do fim
            </button>

            <p
                v-if="projectionNotice"
                class="st-notice"
                role="status"
                data-test="stage-notice"
            >
                {{ projectionNotice }}
                <button type="button" @click="dismissProjectionNotice">
                    Fechar
                </button>
            </p>

            <div v-if="toastMessage" class="st-toast" role="status">
                {{ toastMessage }}
            </div>
        </div>

        <!-- Cortina: tapa tudo. Só Ctrl+., B ou este botão a levantam. -->
        <div
            v-if="session.curtain"
            class="st-curtain"
            data-test="stage-curtain"
            @click.stop
            @pointerdown.stop
        >
            <AppLogoIcon class="ic" />
            <div class="ch">{{ clockText }}</div>
            <div class="cc">{{ ctxLabel }}</div>
            <button
                type="button"
                class="st-lift"
                data-test="stage-lift"
                @click.stop="setCurtain(false)"
            >
                Mostrar o ecrã
            </button>
        </div>

        <div class="sr-only" aria-live="assertive" data-test="stage-live">
            {{ liveMessage }}
        </div>
    </div>
</template>

<style scoped>
.lp-stage {
    --fg: #152032;
    --fg2: #2e3a50;
    --accent: hsl(221 78% 50%);
    --amber: #f4bb57;
    --track: rgba(21, 32, 50, 0.12);
    --ctrl-bg: rgba(255, 255, 255, 0.94);
    --ctrl-fg: #152032;
    --ctrl-line: rgba(21, 32, 50, 0.16);
    --serif: var(--font-serif, 'Newsreader', Georgia, serif);
    --sans: var(--font-sans, 'Instrument Sans', system-ui, sans-serif);
    position: fixed;
    inset: 0;
    z-index: 100;
    overflow: hidden;
    color: var(--fg);
    font-family: var(--sans);
    display: grid;
    grid-template-rows: auto 1fr auto;
    user-select: none;
    background: #faf8f2;
    outline: none;
}
.lp-stage.dark {
    background: #0f1626;
    --fg: #f3efe4;
    --fg2: #d6d2c6;
    --accent: hsl(221 85% 74%);
    --track: rgba(243, 239, 228, 0.16);
    --ctrl-bg: rgba(22, 32, 47, 0.95);
    --ctrl-fg: #eae7de;
    --ctrl-line: rgba(234, 231, 222, 0.2);
}
.lp-stage .bg {
    position: absolute;
    inset: 0;
    z-index: 0;
}
.lp-stage .bg :deep(.bg-svg) {
    width: 100%;
    height: 100%;
    display: block;
}
/* A camada não cria caixa: os filhos continuam a ser células da grelha. */
.st-layer {
    display: contents;
}
.lp-stage .st-top,
.lp-stage .st-main,
.lp-stage .st-closing,
.lp-stage .st-text,
.lp-stage .st-bottom {
    position: relative;
    z-index: 1;
}
.lp-stage .st-top {
    grid-row: 1;
}
.lp-stage .st-bottom {
    grid-row: 3;
}
.lp-stage.idle {
    cursor: none;
}
.st-top {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    padding: 4.2vh 4.5vw 0;
    gap: 2vw;
    min-height: 1em;
}
.st-eyebrow {
    font-weight: 600;
    letter-spacing: 0.18em;
    text-transform: uppercase;
    font-size: max(16px, 2.5vh);
    color: var(--accent);
}
.st-clock {
    font-weight: 500;
    font-size: max(18px, 3.1vh);
    font-variant-numeric: tabular-nums;
    color: var(--fg2);
    letter-spacing: 0.02em;
    margin-left: auto;
}
.st-main,
.st-closing,
.st-text {
    grid-row: 2;
    grid-column: 1;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    padding: 0 6vw;
    min-height: 0;
    overflow: hidden;
    transition: opacity 1.6s ease;
}
.st-timer {
    font-weight: 500;
    line-height: 1;
    font-size: min(31vh, 21vw);
    letter-spacing: -0.01em;
    display: flex;
    justify-content: center;
    font-feature-settings:
        'tnum' 1,
        'lnum' 1;
    font-variant-numeric: tabular-nums;
    color: var(--fg);
}
/* Algarismos de largura fixa: o tempo nunca se desloca ao mudar. */
.st-timer .d {
    display: inline-block;
    width: 0.62em;
    text-align: center;
}
.st-timer .c {
    display: inline-block;
    width: 0.3em;
    text-align: center;
    transform: translateY(-0.04em);
}
.st-label {
    font-size: max(20px, 3.7vh);
    font-weight: 500;
    margin-top: 1.6vh;
    color: var(--fg2);
}
.st-label:empty {
    display: none;
}
.st-instr {
    margin: 2.6vh auto 0;
    max-width: min(70ch, 82vw);
    text-align: left;
    /* Só reduz se um segmento sozinho não couber, e nunca abaixo de 80 %. */
    font-size: calc(max(20px, 3.3vh) * var(--instr-scale, 1));
    line-height: 1.45;
    color: var(--fg);
}
.st-instr :deep(.st-instr-cont) {
    list-style: none;
}
.st-instr :deep(ol),
.st-instr :deep(ul) {
    margin: 0;
    padding-left: 1.3em;
}
.st-instr :deep(ol) {
    list-style: decimal;
}
.st-instr :deep(ul) {
    list-style: disc;
}
.st-instr :deep(li + li) {
    margin-top: 0.4em;
}
.st-instr :deep(.st-instr-single) {
    margin: 0;
    text-align: center;
}
.st-instr :deep(.st-instr-page) {
    margin-top: 1.6vh;
    font-size: max(14px, 2.2vh);
    opacity: 0.75;
    text-align: center;
    font-variant-numeric: tabular-nums;
}
.st-phrase {
    font-family: var(--serif);
    font-style: italic;
    font-weight: 400;
    font-size: max(22px, 4.4vh);
    line-height: 1.3;
    max-width: 28ch;
    margin: 4.2vh auto 0;
    color: var(--fg);
    transition: opacity 1.2s ease;
}
.st-phrase.fading {
    opacity: 0;
}
.st-closing {
    opacity: 0;
    pointer-events: none;
}
.st-thanks {
    font-family: var(--serif);
    font-weight: 400;
    font-size: max(30px, 7vh);
    line-height: 1.15;
    margin: 0;
    max-width: 22ch;
}
.st-thanks:empty {
    display: none;
}
.st-closing-phrase {
    font-family: var(--serif);
    font-style: italic;
    font-size: max(22px, 4.4vh);
    margin: 3.4vh 0 0;
    max-width: 28ch;
    color: var(--fg2);
    line-height: 1.3;
}
.st-text {
    align-items: stretch;
    text-align: left;
    padding: 0 9vw;
}
.st-text .tt-h {
    font-size: max(16px, 2.5vh);
    letter-spacing: 0.16em;
    text-transform: uppercase;
    font-weight: 600;
    color: var(--accent);
    margin: 0 0 1.6vh;
}
.st-text .tt-title {
    font-family: var(--serif);
    font-weight: 400;
    font-size: max(30px, 6.6vh);
    line-height: 1.15;
    margin: 0 0 3vh;
}
.st-text .tt-title:empty {
    display: none;
}
.st-text .tt-body {
    font-size: max(22px, 4vh);
    line-height: 1.45;
    max-width: 46ch;
    white-space: pre-line;
}
.st-text .tt-sub {
    margin-top: 4vh;
    padding-top: 2.4vh;
    border-top: 2px solid var(--track);
    font-size: max(20px, 3.4vh);
    line-height: 1.4;
    white-space: pre-line;
}
.st-text .tt-sub b {
    display: block;
    font-size: max(14px, 2.1vh);
    letter-spacing: 0.14em;
    text-transform: uppercase;
    color: var(--accent);
    margin-bottom: 0.8vh;
}
.st-bottom {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    padding: 0 4.5vw 3.6vh;
    gap: 2vw;
    transition: opacity 0.3s ease;
}
/* Num telemóvel ou tablet (ecrã estreito ou toque), com os controlos à vista a
   marca e a turma do rodapé dão lugar à barra, que as tapava; voltam quando ela
   se esconde. Num ecrã largo (projetor) o rodapé fica como estava. */
@media (max-width: 1100px), (pointer: coarse) {
    .lp-stage:not(.idle) .st-bottom {
        opacity: 0;
    }
}
.st-brand {
    display: flex;
    align-items: center;
    gap: 0.7vw;
    color: hsl(221 78% 50%);
}
.lp-stage.dark .st-brand,
.lp-stage.amb-biblioteca .st-brand,
.lp-stage.amb-natureza .st-brand {
    color: #ffffff;
}
.st-brand .ic {
    height: max(22px, 3.4vh);
    width: auto;
}
.st-brand .wm {
    height: max(11px, 1.7vh);
    width: auto;
}
.st-ctx {
    font-size: max(14px, 2.1vh);
    color: var(--fg2);
    font-weight: 500;
}
.st-progress {
    position: absolute;
    left: 0;
    right: 0;
    bottom: 0;
    height: max(5px, 0.8vh);
    background: var(--track);
    z-index: 1;
}
.st-progress i {
    display: block;
    height: 100%;
    width: 100%;
    background: var(--accent);
    transform-origin: left center;
    transition: background 2s;
}
/* Últimos 30 s (facultativo): âmbar subtil, sem vermelho e sem piscar. */
.lp-stage.warm .st-progress i {
    background: var(--amber);
}
.lp-stage .warm-veil {
    position: absolute;
    inset: 0;
    background: #f4bb57;
    opacity: 0;
    transition: opacity 20s linear;
    pointer-events: none;
    z-index: 0;
}
.lp-stage.warm .warm-veil {
    opacity: 0.06;
}
.st-status-live {
    position: absolute;
    top: 0;
    left: 0;
    right: 0;
    height: 0;
    z-index: 2;
    pointer-events: none;
}
.st-status {
    position: absolute;
    top: 4.2vh;
    left: 50%;
    transform: translateX(-50%);
    font-size: max(14px, 2.2vh);
    font-weight: 600;
    letter-spacing: 0.1em;
    text-transform: uppercase;
    color: var(--fg2);
    padding: 0.5vh 1.2vw;
    border-radius: 999px;
    background: var(--track);
    z-index: 2;
}
.lp-stage[data-state='ended'] .st-main {
    opacity: 0;
    pointer-events: none;
}
.lp-stage[data-state='ended'] .st-closing {
    opacity: 1;
    transition-delay: 1.1s;
}
.lp-stage[data-state='ended'] .st-progress {
    opacity: 0;
    transition: opacity 1.6s;
}
.lp-stage.hide-time .st-timer,
.lp-stage.hide-time .st-progress {
    display: none;
}
.lp-stage.hide-time .st-label {
    font-size: max(26px, 5vh);
    font-family: var(--serif);
    font-weight: 400;
}
.lp-stage.hide-phrase .st-phrase {
    display: none;
}
.lp-stage[data-kind='text'] .st-main,
.lp-stage[data-kind='text'] .st-progress {
    display: none;
}
.lp-stage[data-kind='open'] .st-progress,
.lp-stage[data-kind='clock'] .st-progress {
    display: none;
}
.lp-stage[data-kind='neutral'] .st-timer,
.lp-stage[data-kind='neutral'] .st-progress,
.lp-stage[data-kind='neutral'] .st-label {
    display: none;
}
.lp-stage[data-kind='open'] .st-timer {
    display: none;
}

/* Contraste reforçado (projetor fraco, muita luz) */
.lp-stage.boost {
    --fg: #0b1220;
    --fg2: #141c2c;
}
.lp-stage.boost .st-timer,
.lp-stage.boost .st-label {
    font-weight: 600;
}
.lp-stage.boost .st-main > *:not(:empty),
.lp-stage.boost .st-closing > *:not(:empty) {
    background: rgba(255, 255, 255, 0.86);
    border-radius: 14px;
    padding: 0.4vh 1.6vw;
}
.lp-stage.boost.dark {
    --fg: #ffffff;
    --fg2: #f2f2f2;
}
.lp-stage.boost.dark .st-main > *:not(:empty),
.lp-stage.boost.dark .st-closing > *:not(:empty) {
    background: rgba(5, 9, 20, 0.72);
}

/* Barra de controlos */
.st-controls {
    position: absolute;
    left: 50%;
    bottom: 3vh;
    transform: translateX(-50%);
    display: flex;
    gap: 6px;
    align-items: center;
    padding: 7px;
    border-radius: 14px;
    background: var(--ctrl-bg);
    color: var(--ctrl-fg);
    box-shadow:
        0 0 0 1px var(--ctrl-line),
        0 6px 24px rgba(0, 0, 0, 0.12);
    transition: opacity 0.35s;
    z-index: 5;
    flex-wrap: nowrap;
    max-width: 96vw;
    overflow-x: auto;
}
.lp-stage.idle .st-controls,
.lp-stage.idle .st-unlock {
    opacity: 0;
    pointer-events: none;
}
.st-controls button {
    min-height: 44px;
    min-width: 44px;
    padding: 0 13px;
    border-radius: 10px;
    border: 0;
    background: transparent;
    color: inherit;
    cursor: pointer;
    font-weight: 500;
    font-size: 15px;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}
.st-controls button:hover {
    background: rgba(127, 127, 127, 0.14);
}
.st-controls button.pri {
    background: hsl(221 78% 50%);
    color: #fff;
}
.st-controls button:disabled {
    opacity: 0.35;
    cursor: default;
}
.st-controls .sep {
    width: 1px;
    align-self: stretch;
    background: var(--ctrl-line);
    margin: 4px 3px;
}
.st-elapsed,
.st-pager {
    padding: 0 10px;
    font-size: 14px;
    opacity: 0.85;
    white-space: nowrap;
    font-variant-numeric: tabular-nums;
}
.lp-stage button:focus-visible,
.lp-stage input:focus-visible {
    outline: 3px solid hsl(221 78% 50%);
    outline-offset: 2px;
}
.st-pop {
    position: absolute;
    bottom: calc(3vh + 66px);
    left: 50%;
    transform: translateX(-50%);
    min-width: 320px;
    max-width: 94vw;
    max-height: calc(100vh - 3vh - 90px);
    overflow-y: auto;
    background: var(--ctrl-bg);
    color: var(--ctrl-fg);
    border-radius: 14px;
    padding: 8px;
    box-shadow:
        0 0 0 1px var(--ctrl-line),
        0 10px 30px rgba(0, 0, 0, 0.18);
    z-index: 6;
    font-size: 15px;
}
.st-pop > button {
    display: flex;
    width: 100%;
    justify-content: space-between;
    gap: 16px;
    text-align: left;
    border: 0;
    background: none;
    color: inherit;
    padding: 10px 12px;
    border-radius: 9px;
    cursor: pointer;
    min-height: 44px;
    align-items: center;
}
.st-pop > button:hover {
    background: rgba(127, 127, 127, 0.14);
}
.st-pop .muted {
    opacity: 0.7;
}
/* Num ecrã estreito a barra de controlos ocupa duas linhas: o menu abre acima
   dela, sem a tapar. */
@media (max-width: 640px) {
    .st-pop {
        bottom: calc(3vh + 124px);
        max-height: calc(100vh - 3vh - 140px);
    }
}
/* Com toque (tablet, telemóvel) não há teclado: os atalhos não se mostram. */
@media (pointer: coarse) {
    .st-pop kbd {
        display: none;
    }
}
.st-pop kbd,
.st-help kbd {
    font-family: var(--sans);
    font-size: 12px;
    border: 1px solid var(--ctrl-line);
    border-bottom-width: 2px;
    border-radius: 5px;
    padding: 0 6px;
}
.st-pop .grp {
    font-size: 12px;
    letter-spacing: 0.08em;
    text-transform: uppercase;
    opacity: 0.7;
    padding: 8px 12px 2px;
}
.st-pop .chips,
.st-duration {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    padding: 6px 8px;
    align-items: center;
}
.st-duration > span {
    padding: 0 4px;
}
.st-pop .chip {
    min-height: 44px;
    min-width: 52px;
    padding: 0 12px;
    border-radius: 999px;
    border: 1px solid var(--ctrl-line);
    background: transparent;
    color: inherit;
    cursor: pointer;
    font-size: 14px;
    font-weight: 500;
}
.st-pop .chip[aria-pressed='true'] {
    background: hsl(221 78% 50%);
    border-color: hsl(221 78% 50%);
    color: #fff;
}
.st-duration input {
    width: 80px;
    min-height: 44px;
    border-radius: 10px;
    border: 1px solid var(--ctrl-line);
    background: transparent;
    color: inherit;
    padding: 0 8px;
    font: inherit;
}
.st-curtain {
    position: absolute;
    inset: 0;
    z-index: 20;
    background: #0f1626;
    color: #eae7de;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 2vh;
}
.st-curtain .ic {
    height: 7vh;
    width: auto;
    color: #ffffff;
}
.st-curtain .cc {
    font-size: max(18px, 3vh);
    opacity: 0.8;
}
.st-curtain .ch {
    font-size: max(30px, 9vh);
    font-weight: 500;
    font-variant-numeric: tabular-nums;
}
.st-curtain .st-lift {
    margin-top: 4vh;
    min-height: 44px;
    border: 1px solid rgba(234, 231, 222, 0.35);
    background: transparent;
    color: #eae7de;
    border-radius: 999px;
    padding: 10px 18px;
    font: inherit;
    font-size: 15px;
    cursor: pointer;
    opacity: 0.75;
}
.st-curtain .st-lift:hover,
.st-curtain .st-lift:focus-visible {
    opacity: 1;
}
.st-help {
    position: absolute;
    inset: 0;
    z-index: 15;
    display: flex;
    align-items: center;
    justify-content: center;
    background: rgba(15, 22, 38, 0.5);
}
.st-help .box {
    background: #fff;
    color: #152032;
    border-radius: 16px;
    padding: 22px 26px;
    max-width: 640px;
    width: 92vw;
    font-size: 15px;
    max-height: 90vh;
    overflow-y: auto;
}
.st-help h2 {
    font-size: 18px;
    font-weight: 600;
    margin: 0 0 10px;
}
.st-help table {
    width: 100%;
    border-collapse: collapse;
}
.st-help td {
    padding: 6px 4px;
    border-top: 1px solid #e8e4da;
}
.st-help td:first-child {
    white-space: nowrap;
    width: 40%;
}
.st-help .note {
    font-size: 13px;
    color: #5c6577;
    margin: 12px 0;
}
.st-help .lead {
    font-size: 17px;
    line-height: 1.45;
    margin: 12px 0;
}
.st-help .actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 8px;
}
.st-help .close {
    min-height: 44px;
    padding: 0 18px;
    border-radius: 10px;
    border: 1px solid #e8e4da;
    background: #fff;
    cursor: pointer;
    font: inherit;
}
.st-unlock {
    position: absolute;
    top: 2vh;
    right: 2vw;
    z-index: 8;
    font-size: 14px;
    min-height: 44px;
    border: 0;
    border-radius: 999px;
    padding: 8px 16px;
    background: var(--ctrl-bg);
    color: var(--ctrl-fg);
    box-shadow: 0 0 0 1px var(--ctrl-line);
    cursor: pointer;
    transition: opacity 0.35s;
}
.st-notice {
    position: absolute;
    left: 50%;
    bottom: 18px;
    transform: translateX(-50%);
    z-index: 12;
    display: flex;
    align-items: center;
    gap: 10px;
    max-width: min(92vw, 640px);
    padding: 8px 14px;
    border-radius: 10px;
    background: rgba(255, 255, 255, 0.92);
    color: #152032;
    font-size: 14px;
}
.st-notice button {
    min-height: 36px;
    padding: 0 10px;
    border: 1px solid #e8e4da;
    border-radius: 8px;
    background: #fff;
    cursor: pointer;
    font: inherit;
}
.st-toast {
    position: absolute;
    top: 24px;
    left: 50%;
    transform: translateX(-50%);
    z-index: 9;
    background: var(--ctrl-bg);
    color: var(--ctrl-fg);
    box-shadow:
        0 0 0 1px var(--ctrl-line),
        0 6px 24px rgba(0, 0, 0, 0.12);
    border-radius: 12px;
    padding: 10px 16px;
    font-size: 15px;
}

.lp-stage.has-instr .st-timer {
    font-size: min(19vh, 13vw);
}
.lp-stage.has-instr .st-label {
    margin-top: 0.8vh;
}
.lp-stage.has-instr .st-phrase {
    font-size: max(20px, 3.4vh);
    margin-top: 3vh;
}

/* Ambientes */
.lp-stage.amb-imaginacao {
    --accent: #c9d7ff;
}
.lp-stage.dark .st-ctx {
    color: var(--fg);
}
.lp-stage.amb-biblioteca {
    background: #f7eddb;
    --fg: #2e2014;
    --fg2: #4a3826;
    --accent: #7a4b22;
    --track: rgba(46, 32, 20, 0.14);
}
.lp-stage.amb-biblioteca .st-main,
.lp-stage.amb-biblioteca .st-closing,
.lp-stage.amb-biblioteca .st-text {
    padding-bottom: 22vh;
}
.lp-stage.amb-biblioteca .st-timer {
    font-size: min(27vh, 19vw);
}
.lp-stage.amb-biblioteca .bg {
    transition: transform 1.6s ease;
    top: -10vh;
}
.lp-stage.amb-biblioteca[data-state='ended'] .bg {
    transform: translateY(9vh);
}
.lp-stage.amb-biblioteca[data-state='ended'] .st-closing {
    padding-bottom: 12vh;
}
.lp-stage.amb-biblioteca[data-state='ended'] .st-bottom {
    opacity: 0;
    transition: opacity 1.6s;
}
.lp-stage.amb-biblioteca .st-bottom,
.lp-stage.amb-biblioteca .st-ctx {
    color: #f6ebd8;
}
.lp-stage.amb-biblioteca .st-progress {
    background: rgba(246, 235, 216, 0.22);
}
.lp-stage.amb-biblioteca .st-progress i {
    background: #f6ebd8;
}
.lp-stage.amb-biblioteca.warm .st-progress i {
    background: var(--amber);
}
.lp-stage.amb-natureza {
    --fg: #1c342d;
    --fg2: #2d4a40;
    --accent: #2f6b52;
    --track: rgba(28, 52, 45, 0.14);
}
.lp-stage.amb-natureza .st-main,
.lp-stage.amb-natureza .st-closing,
.lp-stage.amb-natureza .st-text {
    padding-bottom: 22vh;
}
.lp-stage.amb-natureza .st-ctx {
    color: #f4f1e6;
}
.lp-stage.amb-imaginacao .st-main,
.lp-stage.amb-imaginacao .st-closing,
.lp-stage.amb-imaginacao .st-text {
    padding-bottom: 14vh;
}
.lp-stage.amb-classico {
    --fg: #2b2118;
    --fg2: #4a3b2c;
    --accent: #1f3a6b;
    --track: rgba(43, 33, 24, 0.14);
}
.lp-stage.amb-classico .st-timer {
    font-family: var(--serif);
    font-weight: 400;
}
.lp-stage.amb-classico .st-eyebrow {
    font-family: var(--serif);
    font-weight: 400;
    letter-spacing: 0.28em;
    font-size: max(16px, 2.6vh);
    color: var(--fg2);
}
.lp-stage.amb-classico .st-top {
    justify-content: center;
    padding-top: 7.5vh;
}
.lp-stage.amb-classico .st-top .st-clock {
    position: absolute;
    right: 7vw;
    top: 7.5vh;
}
.lp-stage.amb-classico .st-label {
    font-family: var(--serif);
    font-style: italic;
    font-weight: 400;
}
.lp-stage.amb-classico .st-phrase::before {
    content: '';
    display: block;
    width: min(14vw, 160px);
    height: max(9px, 1.2vh);
    margin: 0 auto 2.4vh;
    background:
        linear-gradient(var(--fg2), var(--fg2)) center/100% 1px no-repeat,
        radial-gradient(circle, var(--fg2) 0 46%, transparent 50%) center /
            max(9px, 1.2vh) max(9px, 1.2vh) no-repeat;
    opacity: 0.7;
}
.lp-stage.amb-classico .st-bottom {
    padding: 0 7vw 8vh;
}
.lp-stage.amb-classico .st-progress {
    left: 7vw;
    right: 7vw;
    bottom: 5.4vh;
    height: 2px;
}

/* Marcador: nenhum texto atravessa a lombada. */
.lp-stage.amb-marcador {
    --fg: #152032;
    --fg2: #3a465c;
    --accent: hsl(221 70% 46%);
}
.lp-stage.amb-marcador .st-main {
    display: grid;
    grid-template-columns: 1fr 1fr;
    column-gap: 10vw;
    align-items: center;
    align-content: center;
    padding: 0 8vw;
}
.lp-stage.amb-marcador .st-main .st-phrase {
    grid-column: 1;
    grid-row: 1 / span 3;
    text-align: left;
    margin: 0;
    max-width: none;
    font-size: max(24px, 5vh);
}
.lp-stage.amb-marcador .st-main .st-timer {
    grid-column: 2;
    grid-row: 1;
    font-size: min(26vh, 15vw);
}
.lp-stage.amb-marcador .st-main .st-label {
    grid-column: 2;
    grid-row: 2;
    align-self: start;
}
.lp-stage.amb-marcador .st-main .st-instr {
    grid-column: 2;
    grid-row: 3;
    max-width: none;
}
.lp-stage.amb-marcador.hide-phrase .st-main {
    grid-template-columns: 1fr;
}
.lp-stage.amb-marcador.hide-phrase .st-main > * {
    grid-column: 1;
}
.lp-stage.amb-marcador .st-top {
    padding: 9vh 9vw 0;
}
.lp-stage.amb-marcador .st-bottom {
    padding: 0 9vw 9vh;
}
.lp-stage.amb-marcador .st-progress {
    display: none;
}
.lp-stage.amb-marcador .st-closing {
    padding: 0 8vw 0 55vw;
}
.lp-stage.amb-marcador .st-closing .st-thanks {
    font-size: max(28px, 6vh);
}
.lp-stage.amb-marcador .st-text {
    padding: 0 55vw 0 9vw;
}
.lp-stage.amb-marcador .st-text .tt-body,
.lp-stage.amb-marcador .st-text .tt-sub {
    font-size: max(18px, 3.2vh);
}
.lp-stage .ribbon {
    display: none;
}
/* A fita âmbar do Marcador (exceção aprovada ao âmbar só como aviso). */
.lp-stage.amb-marcador .ribbon {
    display: block;
    position: absolute;
    top: 6.5%;
    left: 50%;
    width: max(18px, 2.2vh);
    margin-left: calc(max(18px, 2.2vh) / -2);
    height: 76%;
    z-index: 1;
}
.lp-stage.amb-marcador .ribbon i {
    display: block;
    width: 100%;
    height: 100%;
    background: var(--amber);
    clip-path: polygon(
        0 0,
        100% 0,
        100% 100%,
        50% calc(100% - max(14px, 1.8vh)),
        0 100%
    );
    transform-origin: top;
    box-shadow: 0 0 0 1px rgba(0, 0, 0, 0.04);
}
.lp-stage.amb-marcador[data-state='ended'] .ribbon i {
    transform: scaleY(1) !important;
    transition: transform 1.6s ease;
}
.lp-stage.amb-marcador[data-kind='text'] .ribbon,
.lp-stage.amb-marcador[data-kind='open'] .ribbon,
.lp-stage.amb-marcador[data-kind='clock'] .ribbon,
.lp-stage.amb-marcador[data-kind='neutral'] .ribbon,
.lp-stage.amb-marcador.hide-time .ribbon,
.lp-stage.clock-only .ribbon,
.lp-stage.clock-only .st-progress {
    display: none;
}
.st-closing-art {
    display: none;
}
/* Marcador, variante A: pequena ilustração na página esquerda, mensagem na direita. */
.lp-stage.amb-marcador.fecho-a .st-closing-art {
    display: block;
    position: absolute;
    left: 27.5%;
    top: 50%;
    width: min(16vh, 12vw);
    transform: translate(-50%, -50%);
    color: #3a465c;
    opacity: 0;
    transition: opacity 1.6s ease 1.1s;
    z-index: 1;
}
.lp-stage.amb-marcador.fecho-a[data-state='ended'] .st-closing-art {
    opacity: 0.8;
}
/* Marcador, variante B: agradecimento numa página, frase de fecho na outra. */
.lp-stage.amb-marcador.fecho-b .st-closing {
    display: grid;
    grid-template-columns: 1fr 1fr;
    column-gap: 10vw;
    padding: 0 9vw;
    align-items: center;
}
.lp-stage.amb-marcador.fecho-b .st-closing .st-thanks {
    text-align: left;
    max-width: none;
}
.lp-stage.amb-marcador.fecho-b .st-closing .st-closing-phrase {
    text-align: left;
    margin: 0;
    max-width: none;
}
.lp-stage.amb-marcador[data-kind='text'] .st-main {
    display: none;
}
@media (max-aspect-ratio: 4/3) {
    .lp-stage.amb-marcador .st-closing,
    .lp-stage.amb-marcador .st-text,
    .lp-stage.amb-marcador.fecho-b .st-closing {
        padding: 0 12vw;
        grid-template-columns: 1fr;
    }
    .lp-stage.amb-marcador .st-main {
        grid-template-columns: 1fr;
        text-align: center;
    }
    .lp-stage.amb-marcador .st-main > * {
        grid-column: 1 !important;
    }
    .lp-stage.amb-marcador .st-main .st-phrase {
        grid-row: 4;
        text-align: center;
        margin-top: 3vh;
    }
    .lp-stage.amb-marcador .ribbon {
        left: 92%;
    }
    .lp-stage.amb-marcador.fecho-a .st-closing-art {
        display: none;
    }
}
/* Ecrãs estreitos (telemóvel em pé) */
@media (max-aspect-ratio: 3/4) {
    .st-timer {
        font-size: 24vw;
    }
    .st-controls {
        bottom: 1.5vh;
        flex-wrap: wrap;
        justify-content: center;
        width: 94vw;
    }
    .st-controls button {
        padding: 0 9px;
        font-size: 14px;
    }
    .st-controls .sep {
        display: none;
    }
    .st-top {
        padding: 3vh 5vw 0;
    }
    .st-eyebrow {
        font-size: 13px;
    }
}
@media (prefers-reduced-motion: reduce) {
    .lp-stage,
    .lp-stage * {
        transition-duration: 0.01ms !important;
        transition-delay: 0s !important;
    }
}
</style>
