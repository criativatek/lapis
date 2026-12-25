import type { ClassroomContext } from './activities';
import {
    autonomousConfig,
    clockConfig,
    homeworkConfig,
    messageConfig,
    myActivityConfig,
    neutralConfig,
    quickTimerConfig,
    readingConfig,
    summaryConfig,
} from './activities';
import type { StageConfig, StageOrigin, StageSession } from './engine';
import { MINUTE, parseSession } from './engine';
import { closingFor, PHRASES } from './phrases';
import type { ClassroomState } from './preferences';

/**
 * A atividade em curso, guardada SEM TEXTO (opção C).
 *
 * Fica no `sessionStorage` do separador: o tipo de atividade, o identificador da
 * atividade guardada (se for uma das «minhas»), a aula, os instantes e a cortina.
 * Nunca o texto. Ao retomar, o texto reconstrói-se:
 *  - leitura, temporizador, relógio e ecrã neutro não têm texto;
 *  - uma atividade guardada traz o texto da conta;
 *  - o sumário e o TPC trazem o texto da aula, que a página volta a receber do
 *    servidor (`?aula=`);
 *  - uma mensagem escrita no momento, ou uma atividade «só desta vez», NÃO se
 *    retoma com texto (`withoutText`).
 */

const ORIGINS: readonly StageOrigin[] = [
    'reading',
    'autonomous',
    'mine',
    'once',
    'quick',
    'clock',
    'neutral',
    'summary',
    'homework',
    'message',
];

/** As origens cujo texto não está guardado em lado nenhum. */
export const ORIGINS_WITHOUT_TEXT: readonly StageOrigin[] = ['once', 'message'];

export type RunReference = Omit<StageSession, 'cfg' | 'phrase' | 'closing'> & {
    v: 2;
    cfg: {
        origin: StageOrigin;
        kind: StageConfig['kind'];
        /** Só o identificador de uma atividade «minha» (o ulid da conta) ou `leitura`. */
        activityId: string | null;
        durationMinutes: number | null;
    };
    /** O identificador da frase (da biblioteca ou própria), nunca o texto. */
    phraseId: string | null;
};

/** Uma configuração sem origem conhecida trata-se como texto que não se guarda. */
export function originOf(cfg: StageConfig): StageOrigin {
    return cfg.origin && ORIGINS.includes(cfg.origin) ? cfg.origin : 'message';
}

export function toReference(session: StageSession): RunReference {
    const rest: Partial<StageSession> = { ...session };
    const { cfg, phrase } = session;

    // O fecho (agradecimento e frase) tem texto: reconstrói-se ao retomar.
    delete rest.cfg;
    delete rest.phrase;
    delete rest.closing;
    const origin = originOf(cfg);

    return {
        ...(rest as Omit<StageSession, 'cfg' | 'phrase' | 'closing'>),
        v: 2,
        cfg: {
            origin,
            kind: cfg.kind,
            activityId:
                origin === 'mine' || origin === 'reading'
                    ? (cfg.activityId ?? null)
                    : null,
            durationMinutes: cfg.durationMinutes ?? null,
        },
        // A frase inicial de uma atividade (`start`) é texto da própria atividade.
        phraseId: phrase && phrase.id !== 'start' ? phrase.id : null,
    };
}

export type RebuiltRun = {
    session: StageSession;
    /** O texto não se guardou: «Retomar» sem ele, ou escrever de novo. */
    withoutText: boolean;
    origin: StageOrigin;
};

function configFor(
    reference: RunReference,
    state: ClassroomState,
    context: ClassroomContext,
): { cfg: StageConfig; withoutText: boolean } | null {
    const minutes =
        reference.cfg.durationMinutes ??
        (reference.total > 0 ? Math.round(reference.total / MINUTE) : null);

    switch (reference.cfg.origin) {
        case 'reading':
            return {
                cfg: readingConfig(state, minutes ?? undefined),
                withoutText: false,
            };
        case 'autonomous':
            return { cfg: autonomousConfig(), withoutText: false };
        case 'quick':
            return {
                cfg: quickTimerConfig(state, minutes ?? 1),
                withoutText: false,
            };
        case 'clock':
            return { cfg: clockConfig(), withoutText: false };
        case 'neutral':
            return { cfg: neutralConfig(), withoutText: false };
        case 'summary':
        case 'homework': {
            if (!context || context.lesson_ulid !== reference.lessonUlid) {
                return null;
            }

            return {
                cfg:
                    reference.cfg.origin === 'summary'
                        ? summaryConfig(context)
                        : homeworkConfig(context),
                withoutText: false,
            };
        }
        case 'mine': {
            const mine = state.minhas.find(
                (item) => item.id === reference.cfg.activityId,
            );

            if (mine) {
                return {
                    cfg: myActivityConfig(mine, minutes ?? undefined),
                    withoutText: false,
                };
            }

            // Apagada entretanto: o tempo continua, o texto não volta.
            break;
        }
        default:
            break;
    }

    if (reference.cfg.kind === 'text') {
        return {
            cfg: { ...messageConfig(''), name: 'Mensagem' },
            withoutText: true,
        };
    }

    return {
        cfg: {
            kind: reference.cfg.kind,
            name: 'Atividade',
            label: '',
            durationMinutes: minutes,
            instructions: null,
            ambient: reference.ambient,
            category: 'nenhuma',
            activityId: null,
            origin: 'once',
        },
        withoutText: true,
    };
}

/**
 * Volta a montar a sessão a partir da referência e do que a página recebeu (a
 * conta e a aula). Devolve `null` se a referência não for válida ou se o texto
 * de que depende já não vier (o sumário de outra aula).
 */
export function fromReference(
    value: unknown,
    state: ClassroomState,
    context: ClassroomContext,
): RebuiltRun | null {
    if (!value || typeof value !== 'object') {
        return null;
    }

    const reference = value as Partial<RunReference>;

    if (
        reference.v !== 2 ||
        !reference.cfg ||
        typeof reference.cfg !== 'object' ||
        !ORIGINS.includes(reference.cfg.origin as StageOrigin)
    ) {
        return null;
    }

    const built = configFor(reference as RunReference, state, context);

    if (!built) {
        return null;
    }

    const phraseId =
        typeof reference.phraseId === 'string' ? reference.phraseId : null;
    const phraseText = phraseId
        ? ([...PHRASES, ...state.frases.proprias].find(
              (phrase) => phrase.id === phraseId,
          )?.text ?? null)
        : null;
    const phrase =
        phraseId && phraseText ? { id: phraseId, text: phraseText } : null;
    const session = parseSession({
        ...reference,
        cfg: built.cfg,
        phrase,
        closing: null,
    });

    if (!session) {
        return null;
    }

    if (session.state === 'ended') {
        const closing = closingFor(
            built.cfg,
            state.prefs,
            state.frases,
            session.endedAt ?? Date.now(),
        );

        session.closing = { title: closing.title, phrase: closing.phrase };
    }

    return {
        session,
        withoutText: built.withoutText,
        origin: reference.cfg.origin as StageOrigin,
    };
}
