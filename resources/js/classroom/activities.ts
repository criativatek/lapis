import type { StageConfig, StageSession } from './engine';
import { createSession, MINUTE } from './engine';
import { pickPhrase } from './phrases';
import type { ClassroomState, MyActivity } from './preferences';

/**
 * O contexto da aula que o servidor passa à página. Só a aula do professor —
 * nunca dados de alunos.
 */
export type ClassroomContext = {
    lesson_ulid: string;
    class_label: string;
    subject: string | null;
    lesson_number: number | null;
    date_label: string;
    ends_at: string | null;
    summary: string | null;
    /** `summary` é o planeado, por ainda não haver sumário escrito. */
    summary_is_planned?: boolean;
    homework: string | null;
    lesson_url: string;
} | null;

export const QUICK_DURATIONS = [5, 10, 15, 20, 25, 30, 45, 50] as const;

/** «7.º B · Português» — o rodapé discreto do palco e da cortina. */
export function contextLabel(context: ClassroomContext): string {
    if (!context) {
        return '';
    }

    return [context.class_label, context.subject].filter(Boolean).join(' · ');
}

/** «Aula n.º 42 · hoje». */
export function lessonLabel(context: ClassroomContext): string {
    if (!context) {
        return '';
    }

    return [
        context.lesson_number ? `Aula n.º ${context.lesson_number}` : null,
        context.date_label || null,
    ]
        .filter(Boolean)
        .join(' · ');
}

export function readingConfig(
    state: ClassroomState,
    durationMinutes?: number,
): StageConfig {
    const reading = state.leitura;

    return {
        kind: 'timer',
        name: reading.nome,
        eyebrow: reading.eyebrow,
        label: 'Tempo de leitura individual',
        durationMinutes: durationMinutes ?? reading.dur,
        ambient: reading.amb,
        category: 'leitura',
        activityId: 'leitura',
        origin: 'reading',
    };
}

export function quickTimerConfig(
    state: ClassroomState,
    minutes: number,
): StageConfig {
    return {
        kind: 'timer',
        name: 'Temporizador',
        label: '',
        durationMinutes: minutes,
        // A biblioteca é o ambiente da leitura: um temporizador simples fica no papel.
        ambient: state.prefs.ambiente === 'biblioteca' ? 'minimal' : 'pref',
        category: 'nenhuma',
        origin: 'quick',
    };
}

/** O trabalho autónomo de base (modelo do protótipo, não editável). */
export function autonomousConfig(): StageConfig {
    return {
        kind: 'timer',
        name: 'Trabalho autónomo',
        label: 'Estudo autónomo',
        durationMinutes: 25,
        ambient: 'pref',
        category: 'estudo',
        instructions:
            'Escolham um tema da lista do quadro.\nAnotem as dúvidas para o fim.',
        activityId: 'autonomo',
        origin: 'autonomous',
    };
}

export function myActivityConfig(
    activity: Pick<MyActivity, 'nome' | 'dur' | 'instr' | 'amb'> & {
        id?: string;
    },
    durationOverride?: number,
): StageConfig {
    const duration = durationOverride ?? activity.dur;

    return {
        kind: duration ? 'timer' : 'open',
        name: activity.nome,
        label: activity.nome,
        durationMinutes: duration ?? null,
        instructions: activity.instr?.trim() ? activity.instr : null,
        ambient: activity.amb,
        category: 'nenhuma',
        activityId: activity.id ?? null,
        origin: 'mine',
    };
}

/**
 * «Iniciar só desta vez»: a mesma atividade, mas com um texto que não fica
 * guardado — depois de recarregar não se retoma com ele.
 */
export function onceActivityConfig(
    activity: Pick<MyActivity, 'nome' | 'dur' | 'instr' | 'amb'>,
): StageConfig {
    return { ...myActivityConfig(activity), activityId: null, origin: 'once' };
}

export function clockConfig(): StageConfig {
    return {
        kind: 'clock',
        name: 'Relógio',
        label: 'Hora atual',
        ambient: 'pref',
        category: 'nenhuma',
        origin: 'clock',
    };
}

export function neutralConfig(): StageConfig {
    return {
        kind: 'neutral',
        name: 'Ecrã neutro',
        label: '',
        ambient: 'pref',
        category: 'nenhuma',
        origin: 'neutral',
    };
}

/** Mensagem livre: a primeira linha fica como título. */
export function messageConfig(text: string): StageConfig {
    const lines = text.trim().split('\n');

    return {
        kind: 'text',
        name: lines[0]?.trim() ?? '',
        textHeading: '',
        text: lines.slice(1).join('\n').trim(),
        ambient: 'pref',
        category: 'nenhuma',
        origin: 'message',
    };
}

export function summaryConfig(context: ClassroomContext): StageConfig {
    return {
        kind: 'text',
        name: lessonLabel(context),
        textHeading: 'Sumário',
        text: context?.summary?.trim() || 'Ainda sem sumário escrito.',
        sub: context?.homework?.trim()
            ? { heading: 'Trabalho de casa', text: context.homework.trim() }
            : null,
        ambient: 'pref',
        category: 'nenhuma',
        origin: 'summary',
    };
}

export function homeworkConfig(context: ClassroomContext): StageConfig {
    return {
        kind: 'text',
        name: lessonLabel(context),
        textHeading: 'Trabalho de casa',
        text: context?.homework?.trim() || 'Sem trabalho de casa.',
        ambient: 'pref',
        category: 'nenhuma',
        origin: 'homework',
    };
}

/**
 * Abre uma sessão nova a partir de uma configuração: resolve o ambiente,
 * escolhe a frase e herda a cortina da sessão anterior (uma cortina posta só
 * se levanta com um gesto explícito — mudar de atividade não conta).
 */
export function beginSession(
    cfg: StageConfig,
    state: ClassroomState,
    now: number,
    previous: StageSession | null,
    options: { lessonUlid?: string | null; random?: () => number } = {},
): { session: StageSession; recentes: string[] } {
    const random = options.random ?? Math.random;
    const ambient =
        cfg.ambient && cfg.ambient !== 'pref'
            ? cfg.ambient
            : state.prefs.ambiente;
    let recentes = state.frases.recentes;
    let phrase: StageSession['phrase'] = null;

    if (cfg.startMessage) {
        phrase = { id: 'start', text: cfg.startMessage };
    } else {
        const pick = pickPhrase(
            { category: cfg.category, durationMinutes: cfg.durationMinutes },
            state.prefs,
            state.frases,
            now,
            random,
        );

        phrase = pick.phrase
            ? { id: pick.phrase.id, text: pick.phrase.text }
            : null;
        recentes = pick.recentes;
    }

    const session = createSession(cfg, now, {
        ambient,
        showClock: cfg.showClock ?? state.prefs.mostrarHora,
        curtain: previous?.curtain ?? false,
        // O contraste reforçado posto durante a aula acompanha a aula; a
        // preferência só muda com «Guardar como preferência».
        contrast: previous?.contrast ?? state.prefs.contraste,
        lessonUlid: options.lessonUlid ?? previous?.lessonUlid ?? null,
        phrase,
    });

    return { session, recentes };
}

export function elapsedMinutes(session: StageSession, now: number): number {
    return Math.max(0, Math.round((now - session.startedAt) / MINUTE));
}
