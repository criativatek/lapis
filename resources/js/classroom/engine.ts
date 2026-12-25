/**
 * O motor do palco da Sala de Aula — puro, serializável e testável.
 *
 * Regras que este ficheiro cumpre (vindas do protótipo validado, palco.js):
 *  • o tempo vem SEMPRE de uma âncora absoluta (`endAt − now`), nunca de um
 *    contador decrementado: não deriva com separadores em segundo plano, com
 *    computadores lentos nem com a suspensão do portátil;
 *  • o relógio (`now`) é sempre injetado — nenhuma função lê `Date.now()`;
 *  • o sinal toca no máximo uma vez por fim de contagem (`chimed`, persistido),
 *    e nunca ao reabrir/recuperar uma sessão que já tinha acabado;
 *  • as funções não mutam o estado recebido: devolvem um novo.
 */

export const MINUTE = 60_000;

/** Janela em que um fim de contagem ainda «acabou agora» e pode tocar. */
export const CHIME_WINDOW_MS = 8_000;

/** Teto de qualquer contagem: nem o total nem o que falta passam disto. */
export const MAX_MINUTES = 240;
const MAX_MS = MAX_MINUTES * MINUTE;

/** Uma sessão guardada há mais do que isto não se recupera. */
export const RESTORE_MAX_AGE_MS = 4 * 60 * MINUTE;

/** Uma contagem acabada há mais do que isto não se recupera. */
export const RESTORE_MAX_ENDED_MS = 30 * MINUTE;

export type StageKind = 'timer' | 'open' | 'clock' | 'text' | 'neutral';
export type StageStatus = 'running' | 'paused' | 'ended' | 'open';

/** Ambiente da sessão, ou `pref` para usar o ambiente por omissão. */
export type StageAmbient = string;

export type StageConfig = {
    kind: StageKind;
    /** Nome interno da atividade (não é mostrado como título, salvo nos textos). */
    name: string;
    /** Título discreto no canto superior (pode ficar vazio). */
    eyebrow?: string;
    /** Legenda por baixo do tempo. */
    label?: string;
    instructions?: string | null;
    durationMinutes?: number | null;
    ambient?: StageAmbient;
    /** Categoria de frases, ou `nenhuma`. */
    category?: string;
    /** Frase fixa no início (substitui a escolhida da biblioteca). */
    startMessage?: string | null;
    endTitle?: string | null;
    endMessage?: string | null;
    /** Sinal sonoro desta atividade, ou `pref`. */
    sound?: string;
    showClock?: boolean;
    hideTime?: boolean;
    /** Só para `kind = text`. */
    textHeading?: string;
    text?: string;
    sub?: { heading: string; text: string } | null;
    /** Atividade de origem (`leitura` ou o id de uma atividade minha). */
    activityId?: string | null;
    /**
     * De onde veio (opção C): é o que permite retomar depois de recarregar sem
     * guardar texto nenhum no navegador — o texto reconstrói-se a partir daqui.
     */
    origin?: StageOrigin;
};

/**
 * `once` (atividade «só desta vez») e `message` (mensagem escrita no momento)
 * têm texto que não está guardado em lado nenhum: não se retomam com texto.
 */
export type StageOrigin =
    | 'reading'
    | 'autonomous'
    | 'mine'
    | 'once'
    | 'quick'
    | 'clock'
    | 'neutral'
    | 'summary'
    | 'homework'
    | 'message';

export type StagePhrase = { id: string; text: string };
export type StageClosing = { title: string; phrase: string };

export type StageSession = {
    sid: string;
    cfg: StageConfig;
    kind: StageKind;
    ambient: string;
    /** Duração total, em ms (cresce com +1/+5…). */
    total: number;
    /** Âncora: instante absoluto em que a contagem acaba. */
    endAt: number;
    /** Tempo restante congelado enquanto em pausa. */
    rem: number;
    state: StageStatus;
    startedAt: number;
    endedAt: number | null;
    chimed: boolean;
    closing: StageClosing | null;
    hideTime: boolean;
    showClock: boolean;
    hidePhrase: boolean;
    curtain: boolean;
    clockOnly: boolean;
    instrPage: number;
    phrase: StagePhrase | null;
    phraseAt: number;
    /** Contraste reforçado só desta vez (a preferência só muda com gesto explícito). */
    contrast: boolean;
    /** A aula em que a sessão começou (ou `null`, sem aula). */
    lessonUlid: string | null;
    /** Último instante em que a sessão foi guardada. */
    savedAt: number;
};

export type CreateSessionOptions = {
    sid?: string;
    /** Ambiente já resolvido (sem `pref`). */
    ambient: string;
    showClock: boolean;
    /** A cortina posta passa para a atividade seguinte. */
    curtain?: boolean;
    phrase?: StagePhrase | null;
    contrast?: boolean;
    lessonUlid?: string | null;
};

const randomSid = (): string =>
    Math.random().toString(36).slice(2) + Date.now().toString(36);

export function createSession(
    cfg: StageConfig,
    now: number,
    options: CreateSessionOptions,
): StageSession {
    const durationMs = Math.min(
        MAX_MS,
        Math.max(0, (cfg.durationMinutes ?? 0) * MINUTE),
    );
    const kind: StageKind =
        cfg.kind === 'timer' && durationMs <= 0 ? 'open' : cfg.kind;

    return {
        sid: options.sid ?? randomSid(),
        cfg,
        kind,
        ambient: options.ambient,
        total: kind === 'timer' ? durationMs : 0,
        endAt: now + (kind === 'timer' ? durationMs : 0),
        rem: kind === 'timer' ? durationMs : 0,
        state: kind === 'timer' ? 'running' : 'open',
        startedAt: now,
        endedAt: null,
        chimed: false,
        closing: null,
        hideTime: cfg.hideTime ?? false,
        showClock: options.showClock,
        hidePhrase: false,
        curtain: options.curtain ?? false,
        clockOnly: false,
        instrPage: 0,
        phrase: options.phrase ?? null,
        phraseAt: now,
        contrast: options.contrast ?? false,
        lessonUlid: options.lessonUlid ?? null,
        savedAt: now,
    };
}

/**
 * Uma sessão guardada só se recupera se for da MESMA aula (ou ambas sem
 * aula), tiver sido guardada há menos de 4 h e não tiver acabado há mais de
 * 30 min. Caso contrário descarta-se — e a cortina com ela.
 */
export function isRestorable(
    session: StageSession,
    lessonUlid: string | null,
    now: number,
): boolean {
    if ((session.lessonUlid ?? null) !== (lessonUlid ?? null)) {
        return false;
    }

    if (!(now - session.savedAt < RESTORE_MAX_AGE_MS)) {
        return false;
    }

    const endedAt =
        session.state === 'ended'
            ? (session.endedAt ?? session.endAt)
            : session.kind === 'timer' && session.state === 'running'
              ? session.endAt
              : null;

    return endedAt === null || now - endedAt <= RESTORE_MAX_ENDED_MS;
}

/** Tempo que falta, em ms. Nunca negativo. */
export function remaining(session: StageSession, now: number): number {
    if (session.kind !== 'timer') {
        return 0;
    }

    if (session.state === 'paused') {
        return Math.max(0, session.rem);
    }

    if (session.state === 'ended') {
        return 0;
    }

    return Math.max(0, session.endAt - now);
}

/** Fração do tempo que falta (1 → 0), para a linha/fita de progresso. */
export function remainingFraction(session: StageSession, now: number): number {
    if (session.kind !== 'timer' || session.total <= 0) {
        return 0;
    }

    return Math.max(0, Math.min(1, remaining(session, now) / session.total));
}

export function isTimerActive(session: StageSession): boolean {
    return session.kind === 'timer' && session.state !== 'ended';
}

/** A contagem chegou a zero e ainda não foi dada como terminada. */
export function hasReachedEnd(session: StageSession, now: number): boolean {
    return (
        session.kind === 'timer' &&
        session.state === 'running' &&
        session.endAt <= now
    );
}

/** Dá a contagem por terminada (sem decidir se toca — ver `shouldChime`). */
export function finish(
    session: StageSession,
    now: number,
    closing: StageClosing | null = null,
): StageSession {
    if (session.state === 'ended') {
        return session;
    }

    return {
        ...session,
        kind: 'timer',
        state: 'ended',
        rem: 0,
        endedAt: now,
        closing,
    };
}

/**
 * Toca só se a contagem cruzou o fim AGORA (há menos de 8 s) e ainda não
 * tocou. Depois de uma suspensão longa ou ao recuperar uma sessão acabada há
 * muito, não toca.
 */
export function shouldChime(session: StageSession, now: number): boolean {
    if (session.kind !== 'timer' || session.chimed) {
        return false;
    }

    if (session.state !== 'running' && session.state !== 'ended') {
        return false;
    }

    if (session.endAt > now) {
        return false;
    }

    return now - session.endAt < CHIME_WINDOW_MS;
}

export function markChimed(session: StageSession): StageSession {
    return session.chimed ? session : { ...session, chimed: true };
}

/**
 * Ao recuperar uma sessão (recarregar a página, reabrir o separador): se a
 * contagem já tinha acabado, marca-a como tocada — nunca se toca ao abrir.
 */
export function restoreSession(
    session: StageSession,
    now: number,
): StageSession {
    if (
        session.kind === 'timer' &&
        (session.state === 'ended' ||
            (session.state === 'running' && session.endAt <= now))
    ) {
        return { ...session, chimed: true };
    }

    return session;
}

export function toggle(session: StageSession, now: number): StageSession {
    if (session.kind !== 'timer' || session.state === 'ended') {
        return session;
    }

    if (session.state === 'paused') {
        return { ...session, state: 'running', endAt: now + session.rem };
    }

    return { ...session, state: 'paused', rem: remaining(session, now) };
}

/**
 * Acrescenta minutos. Num ecrã sem tempo ou depois de «Sem limite» volta a
 * contar; depois do fim, prolonga no mesmo ambiente (sem tocar outra vez
 * até ao novo fim).
 */
export function add(
    session: StageSession,
    minutes: number,
    now: number,
): StageSession {
    if (!(minutes > 0)) {
        return session;
    }

    const ms = Math.min(MAX_MS, minutes * MINUTE);

    if (session.kind !== 'timer' || session.state === 'ended') {
        return {
            ...session,
            kind: 'timer',
            state: 'running',
            total: ms,
            endAt: now + ms,
            rem: ms,
            chimed: false,
            closing: null,
            endedAt: null,
        };
    }

    const left = remaining(session, now);
    const delta = Math.max(0, Math.min(ms, MAX_MS - left));

    if (delta <= 0) {
        return session;
    }

    const total = Math.max(
        left + delta,
        Math.min(MAX_MS, session.total + delta),
    );

    if (session.state === 'paused') {
        return { ...session, rem: session.rem + delta, total };
    }

    return { ...session, endAt: session.endAt + delta, total };
}

/** −N min só se sobrar mais do que N min: nunca negativo, nunca acaba por isto. */
export function canSubtract(
    session: StageSession,
    minutes: number,
    now: number,
): boolean {
    return isTimerActive(session) && remaining(session, now) > minutes * MINUTE;
}

export function sub(
    session: StageSession,
    minutes: number,
    now: number,
): StageSession {
    if (!(minutes > 0) || !canSubtract(session, minutes, now)) {
        return session;
    }

    const ms = minutes * MINUTE;
    const next: StageSession =
        session.state === 'paused'
            ? { ...session, rem: session.rem - ms }
            : { ...session, endAt: session.endAt - ms };

    return {
        ...next,
        total: Math.max(session.total - ms, remaining(next, now)),
    };
}

/** Nova duração: passa a faltar exatamente isto (também depois do fim). */
export function setDuration(
    session: StageSession,
    minutes: number,
    now: number,
): StageSession {
    if (!(minutes > 0)) {
        return session;
    }

    const ms = Math.min(MAX_MS, minutes * MINUTE);

    return {
        ...session,
        kind: 'timer',
        state: 'running',
        total: ms,
        endAt: now + ms,
        rem: ms,
        chimed: false,
        closing: null,
        endedAt: null,
    };
}

export function noLimit(session: StageSession): StageSession {
    if (session.kind === 'open') {
        return session;
    }

    return {
        ...session,
        kind: 'open',
        state: 'open',
        closing: null,
        clockOnly: false,
        endedAt: null,
    };
}

export function restart(session: StageSession, now: number): StageSession {
    if (session.kind !== 'timer') {
        return session;
    }

    const configured = (session.cfg.durationMinutes ?? 0) * MINUTE;
    const ms = configured > 0 ? configured : session.total;

    if (!(ms > 0)) {
        return session;
    }

    return {
        ...session,
        state: 'running',
        total: ms,
        endAt: now + ms,
        rem: ms,
        chimed: false,
        closing: null,
        startedAt: now,
        endedAt: null,
    };
}

/**
 * Terminar agora, com a mensagem de fim. Num ecrã sem limite passa a ser uma
 * contagem que acabou agora — e, por ter sido um gesto do professor, toca.
 */
export function endNow(
    session: StageSession,
    now: number,
    closing: StageClosing | null = null,
): StageSession {
    if (session.state === 'ended') {
        return session;
    }

    return finish(
        {
            ...session,
            kind: 'timer',
            state: 'running',
            total: session.kind === 'timer' ? session.total : 1,
            endAt: now,
            chimed: false,
        },
        now,
        closing,
    );
}

export function toggleClockOnly(session: StageSession): StageSession {
    if (!isTimerActive(session)) {
        return session;
    }

    return { ...session, clockOnly: !session.clockOnly };
}

export function toggleHideTime(session: StageSession): StageSession {
    return { ...session, hideTime: !session.hideTime };
}

export function toggleShowClock(session: StageSession): StageSession {
    return { ...session, showClock: !session.showClock };
}

export function toggleContrast(session: StageSession): StageSession {
    return { ...session, contrast: !session.contrast };
}

export function toggleHidePhrase(session: StageSession): StageSession {
    return { ...session, hidePhrase: !session.hidePhrase };
}

/** A cortina só muda por este caminho — e só um gesto explícito o chama. */
export function setCurtain(session: StageSession, on: boolean): StageSession {
    return session.curtain === on ? session : { ...session, curtain: on };
}

export function setAmbient(
    session: StageSession,
    ambient: string,
): StageSession {
    return { ...session, ambient };
}

export function setPhrase(
    session: StageSession,
    phrase: StagePhrase | null,
    now: number,
): StageSession {
    return { ...session, phrase, phraseAt: now, hidePhrase: false };
}

export function setInstrPage(
    session: StageSession,
    page: number,
    pages: number,
): StageSession {
    const bounded = Math.max(0, Math.min(Math.max(1, pages) - 1, page));

    return bounded === session.instrPage
        ? session
        : { ...session, instrPage: bounded };
}

/** Formato do tempo: mm:ss, ou h:mm:ss acima de uma hora. */
export function formatRemaining(ms: number): string {
    const totalSeconds = Math.max(0, Math.ceil(ms / 1000));
    const hours = Math.floor(totalSeconds / 3600);
    const minutes = Math.floor((totalSeconds % 3600) / 60);
    const seconds = totalSeconds % 60;
    const pad = (value: number) => String(value).padStart(2, '0');

    return hours
        ? `${hours}:${pad(minutes)}:${pad(seconds)}`
        : `${pad(minutes)}:${pad(seconds)}`;
}

export function formatMinutes(ms: number): string {
    const minutes = Math.round(ms / MINUTE);

    return `${minutes} min`;
}

export function formatClock(now: number): string {
    return new Date(now).toLocaleTimeString('pt-PT', {
        hour: '2-digit',
        minute: '2-digit',
    });
}

const KINDS: StageKind[] = ['timer', 'open', 'clock', 'text', 'neutral'];
const STATES: StageStatus[] = ['running', 'paused', 'ended', 'open'];

/**
 * Valida uma sessão lida do localStorage. Devolve `null` se não tiver a forma
 * esperada (versão antiga, edição manual, dados corrompidos).
 */
export function parseSession(value: unknown): StageSession | null {
    if (!value || typeof value !== 'object') {
        return null;
    }

    const candidate = value as Partial<StageSession>;
    const numbers: (keyof StageSession)[] = [
        'total',
        'endAt',
        'rem',
        'startedAt',
        'phraseAt',
        'instrPage',
    ];

    if (
        typeof candidate.sid !== 'string' ||
        !candidate.cfg ||
        typeof candidate.cfg !== 'object' ||
        typeof candidate.ambient !== 'string' ||
        !KINDS.includes(candidate.kind as StageKind) ||
        !STATES.includes(candidate.state as StageStatus) ||
        numbers.some((key) => !Number.isFinite(candidate[key]))
    ) {
        return null;
    }

    const cfg = candidate.cfg as StageConfig;

    if (!KINDS.includes(cfg.kind) || typeof cfg.name !== 'string') {
        return null;
    }

    const phrase =
        candidate.phrase &&
        typeof candidate.phrase === 'object' &&
        typeof candidate.phrase.text === 'string'
            ? {
                  id: String(candidate.phrase.id ?? ''),
                  text: candidate.phrase.text,
              }
            : null;
    const closing =
        candidate.closing &&
        typeof candidate.closing === 'object' &&
        typeof candidate.closing.title === 'string'
            ? {
                  title: candidate.closing.title,
                  phrase: String(candidate.closing.phrase ?? ''),
              }
            : null;

    return {
        sid: candidate.sid,
        cfg,
        kind: candidate.kind as StageKind,
        ambient: candidate.ambient,
        total: candidate.total as number,
        endAt: candidate.endAt as number,
        rem: candidate.rem as number,
        state: candidate.state as StageStatus,
        startedAt: candidate.startedAt as number,
        endedAt: Number.isFinite(candidate.endedAt)
            ? (candidate.endedAt as number)
            : null,
        chimed: candidate.chimed === true,
        closing,
        hideTime: candidate.hideTime === true,
        showClock: candidate.showClock === true,
        hidePhrase: candidate.hidePhrase === true,
        curtain: candidate.curtain === true,
        clockOnly: candidate.clockOnly === true,
        instrPage: Math.max(0, Math.floor(candidate.instrPage as number)),
        phrase,
        phraseAt: candidate.phraseAt as number,
        contrast: candidate.contrast === true,
        lessonUlid:
            typeof candidate.lessonUlid === 'string'
                ? candidate.lessonUlid
                : null,
        savedAt: Number.isFinite(candidate.savedAt)
            ? (candidate.savedAt as number)
            : 0,
    };
}
