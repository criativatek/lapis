import { reactive } from 'vue';
import type { AmbientId } from './ambients';
import { isAmbientId } from './ambients';
import type { StageSession } from './engine';
import { isRestorable, MAX_MINUTES, parseSession } from './engine';
import type {
    ClosingGender,
    Phrase,
    PhraseLibraryState,
    PhraseMode,
} from './phrases';
import { isPhraseCategory } from './phrases';
import type { SoundPreference } from './sound';
import { isSoundPreference } from './sound';

/**
 * Preferências e memória local da Sala de Aula.
 *
 * Tudo fica no localStorage deste navegador, numa chave por utilizador e
 * organização (`storage_scope`, um hash opaco vindo do servidor): os PCs das
 * escolas são partilhados, e um professor não pode herdar as preferências —
 * nem a sessão em curso — de outro. Nada daqui sai do navegador e nada daqui
 * é sobre alunos.
 *
 * Cada valor lido é validado: um valor inválido (versão antiga, edição
 * manual) cai no valor por omissão em vez de rebentar o palco.
 */

export const STORAGE_PREFIX = 'lapispro.classroom.v1';

export function storageKey(scope: string): string {
    return `${STORAGE_PREFIX}:${scope}`;
}

export type InitialActivity =
    'leitura' | 'autonomo' | 'personalizada' | 'temporizador' | 'nenhuma';
export type AfterEnd = 'manter' | 'sumario' | 'neutro';
export type MarkerClosing = 'atual' | 'a' | 'b';

export type ClassroomPreferences = {
    ambiente: AmbientId;
    som: SoundPreference;
    volume: number;
    mostrarHora: boolean;
    aviso30: boolean;
    fraseModo: PhraseMode;
    /** A frase de «Sempre a que eu escolher». */
    fraseFixa: string | null;
    /** Troca suave da frase a cada N min (0 = mantém-se). */
    rotacao: 0 | 5 | 10;
    depoisDoFim: AfterEnd;
    genero: ClosingGender;
    agradecimentoProprio: string;
    fraseFimFixa: string | null;
    contraste: boolean;
    ecraInteiro: boolean;
    /** Esconder os controlos ao fim de N s sem rato. */
    esconderApos: 2 | 3 | 5 | 8;
    inicial: InitialActivity;
    inicialDestaque: boolean;
    marcadorFecho: MarkerClosing;
};

export type ReadingActivity = {
    nome: string;
    /** Título discreto. Vazio por omissão; ex.: «Prazer de Ler para Aprender». */
    eyebrow: string;
    dur: number;
    amb: AmbientId;
};

export type MyActivity = {
    id: string;
    nome: string;
    dur: number | null;
    instr: string;
    amb: AmbientId | 'pref';
};

export type ClassroomState = {
    v: 1;
    prefs: ClassroomPreferences;
    frases: PhraseLibraryState;
    leitura: ReadingActivity;
    minhas: MyActivity[];
    /** A sessão do palco em curso, para recuperar ao recarregar (sem tocar). */
    run: StageSession | null;
};

export { MAX_MINUTES };
const MAX_MY_ACTIVITIES = 50;
const MAX_OWN_PHRASES = 200;

export function defaultPreferences(): ClassroomPreferences {
    return {
        ambiente: 'minimal',
        som: 'cristal',
        volume: 0.55,
        mostrarHora: false,
        aviso30: true,
        fraseModo: 'sessao',
        fraseFixa: null,
        rotacao: 0,
        depoisDoFim: 'manter',
        genero: 'o',
        agradecimentoProprio: '',
        fraseFimFixa: null,
        contraste: false,
        ecraInteiro: true,
        esconderApos: 3,
        inicial: 'leitura',
        inicialDestaque: true,
        marcadorFecho: 'atual',
    };
}

export function defaultReading(): ReadingActivity {
    return {
        nome: 'Leitura individual',
        eyebrow: '',
        dur: 15,
        amb: 'biblioteca',
    };
}

export function defaultState(): ClassroomState {
    return {
        v: 1,
        prefs: defaultPreferences(),
        frases: { fav: [], proprias: [], ocultas: [], recentes: [] },
        leitura: defaultReading(),
        minhas: [],
        run: null,
    };
}

const isRecord = (value: unknown): value is Record<string, unknown> =>
    !!value && typeof value === 'object' && !Array.isArray(value);

const oneOf = <T>(value: unknown, allowed: readonly T[], fallback: T): T =>
    allowed.includes(value as T) ? (value as T) : fallback;

const bool = (value: unknown, fallback: boolean): boolean =>
    typeof value === 'boolean' ? value : fallback;

const nullableString = (value: unknown): string | null =>
    typeof value === 'string' && value !== '' ? value : null;

const stringList = (value: unknown, limit = 500): string[] =>
    Array.isArray(value)
        ? value
              .filter((item): item is string => typeof item === 'string')
              .slice(0, limit)
        : [];

/** Minutos inteiros entre 1 e 240, ou `null`. */
export function parseMinutes(value: unknown): number | null {
    const number = typeof value === 'string' ? Number(value) : value;

    if (typeof number !== 'number' || !Number.isFinite(number)) {
        return null;
    }

    const rounded = Math.round(number);

    return rounded >= 1 && rounded <= MAX_MINUTES ? rounded : null;
}

export function parsePreferences(value: unknown): ClassroomPreferences {
    const defaults = defaultPreferences();

    if (!isRecord(value)) {
        return defaults;
    }

    const volume =
        typeof value.volume === 'number' && Number.isFinite(value.volume)
            ? Math.max(0, Math.min(1, value.volume))
            : defaults.volume;

    return {
        ambiente: isAmbientId(value.ambiente)
            ? value.ambiente
            : defaults.ambiente,
        som: isSoundPreference(value.som) ? value.som : defaults.som,
        volume,
        mostrarHora: bool(value.mostrarHora, defaults.mostrarHora),
        aviso30: bool(value.aviso30, defaults.aviso30),
        fraseModo: oneOf(
            value.fraseModo,
            ['sessao', 'dia', 'favoritas', 'escolhida', 'nenhuma'] as const,
            defaults.fraseModo,
        ),
        fraseFixa: nullableString(value.fraseFixa),
        rotacao: oneOf(value.rotacao, [0, 5, 10] as const, defaults.rotacao),
        depoisDoFim: oneOf(
            value.depoisDoFim,
            ['manter', 'sumario', 'neutro'] as const,
            defaults.depoisDoFim,
        ),
        genero: oneOf(
            value.genero,
            ['o', 'a', 'neutro', 'propria', 'nenhuma'] as const,
            defaults.genero,
        ),
        agradecimentoProprio:
            typeof value.agradecimentoProprio === 'string'
                ? value.agradecimentoProprio.slice(0, 200)
                : defaults.agradecimentoProprio,
        fraseFimFixa: nullableString(value.fraseFimFixa),
        contraste: bool(value.contraste, defaults.contraste),
        ecraInteiro: bool(value.ecraInteiro, defaults.ecraInteiro),
        esconderApos: oneOf(
            value.esconderApos,
            [2, 3, 5, 8] as const,
            defaults.esconderApos,
        ),
        inicial: oneOf(
            value.inicial,
            [
                'leitura',
                'autonomo',
                'personalizada',
                'temporizador',
                'nenhuma',
            ] as const,
            defaults.inicial,
        ),
        inicialDestaque: bool(value.inicialDestaque, defaults.inicialDestaque),
        marcadorFecho: oneOf(
            value.marcadorFecho,
            ['atual', 'a', 'b'] as const,
            defaults.marcadorFecho,
        ),
    };
}

function parsePhraseLibrary(value: unknown): PhraseLibraryState {
    if (!isRecord(value)) {
        return { fav: [], proprias: [], ocultas: [], recentes: [] };
    }

    const proprias: Phrase[] = Array.isArray(value.proprias)
        ? value.proprias
              .filter(
                  (item): item is Record<string, unknown> =>
                      isRecord(item) &&
                      typeof item.id === 'string' &&
                      typeof item.text === 'string' &&
                      item.text.trim() !== '' &&
                      isPhraseCategory(item.category),
              )
              .slice(0, MAX_OWN_PHRASES)
              .map((item) => ({
                  id: item.id as string,
                  category: item.category as Phrase['category'],
                  text: (item.text as string).slice(0, 300),
                  origin: 'professor' as const,
              }))
        : [];

    return {
        fav: stringList(value.fav),
        proprias,
        ocultas: stringList(value.ocultas),
        recentes: stringList(value.recentes, 40),
    };
}

function parseReading(value: unknown): ReadingActivity {
    const defaults = defaultReading();

    if (!isRecord(value)) {
        return defaults;
    }

    return {
        nome:
            typeof value.nome === 'string' && value.nome.trim()
                ? value.nome.slice(0, 120)
                : defaults.nome,
        eyebrow:
            typeof value.eyebrow === 'string'
                ? value.eyebrow.slice(0, 120)
                : defaults.eyebrow,
        dur: parseMinutes(value.dur) ?? defaults.dur,
        amb: isAmbientId(value.amb) ? value.amb : defaults.amb,
    };
}

function parseMyActivities(value: unknown): MyActivity[] {
    if (!Array.isArray(value)) {
        return [];
    }

    return value
        .filter(
            (item): item is Record<string, unknown> =>
                isRecord(item) &&
                typeof item.id === 'string' &&
                typeof item.nome === 'string' &&
                item.nome.trim() !== '',
        )
        .slice(0, MAX_MY_ACTIVITIES)
        .map((item) => ({
            id: item.id as string,
            nome: (item.nome as string).slice(0, 120),
            dur: parseMinutes(item.dur),
            instr:
                typeof item.instr === 'string' ? item.instr.slice(0, 4000) : '',
            amb: isAmbientId(item.amb) ? item.amb : 'pref',
        }));
}

export function parseState(value: unknown): ClassroomState {
    if (!isRecord(value) || value.v !== 1) {
        return defaultState();
    }

    return {
        v: 1,
        prefs: parsePreferences(value.prefs),
        frases: parsePhraseLibrary(value.frases),
        leitura: parseReading(value.leitura),
        minhas: parseMyActivities(value.minhas),
        run: parseSession(value.run),
    };
}

function resolveStorage(storage?: Storage | null): Storage | null {
    if (storage) {
        return storage;
    }

    try {
        return typeof window !== 'undefined' ? window.localStorage : null;
    } catch {
        return null;
    }
}

export function loadState(
    scope: string,
    storage?: Storage | null,
): ClassroomState {
    const target = resolveStorage(storage);

    if (!target || !scope) {
        return defaultState();
    }

    try {
        const raw = target.getItem(storageKey(scope));

        return raw ? parseState(JSON.parse(raw)) : defaultState();
    } catch {
        return defaultState();
    }
}

export function saveState(
    scope: string,
    state: ClassroomState,
    storage?: Storage | null,
): boolean {
    const target = resolveStorage(storage);

    if (!target || !scope) {
        return false;
    }

    try {
        target.setItem(storageKey(scope), JSON.stringify(state));

        return true;
    } catch {
        // Cheio ou bloqueado (modo privado): continua a funcionar sem memória.
        return false;
    }
}

export type ClassroomStore = ReturnType<typeof createClassroomStore>;

/**
 * Estado reativo da Sala de Aula. Começa nos valores por omissão (igual no
 * servidor e no cliente, para não haver diferenças de hidratação) e só lê o
 * localStorage em `load()`, chamado depois de montar.
 */
export function createClassroomStore(scope: string, storage?: Storage | null) {
    const state = reactive<ClassroomState>(defaultState());
    const persist = () => saveState(scope, state as ClassroomState, storage);

    return {
        state,
        /**
         * Lê o localStorage. A sessão guardada só se recupera se for desta
         * aula e recente (ver `isRestorable`); caso contrário descarta-se,
         * com a cortina que tivesse.
         */
        load(lessonUlid: string | null = null, now: number = Date.now()): void {
            const loaded = loadState(scope, storage);
            const stale =
                loaded.run !== null &&
                !isRestorable(loaded.run, lessonUlid, now);

            if (stale) {
                loaded.run = null;
            }

            Object.assign(state, loaded);

            if (stale) {
                persist();
            }
        },
        persist,
        setRun(run: StageSession | null): void {
            state.run = run ? { ...run, savedAt: Date.now() } : null;
            persist();
        },
        updatePrefs(patch: Partial<ClassroomPreferences>): void {
            state.prefs = parsePreferences({ ...state.prefs, ...patch });
            persist();
        },
        updatePhrases(patch: Partial<PhraseLibraryState>): void {
            state.frases = { ...state.frases, ...patch };
            persist();
        },
        updateReading(patch: Partial<ReadingActivity>): void {
            state.leitura = parseReading({ ...state.leitura, ...patch });
            persist();
        },
        saveActivity(activity: MyActivity): void {
            const index = state.minhas.findIndex(
                (item) => item.id === activity.id,
            );
            const next = [...state.minhas];

            if (index >= 0) {
                next[index] = activity;
            } else {
                next.unshift(activity);
            }

            state.minhas = parseMyActivities(next);
            persist();
        },
        removeActivity(id: string): void {
            state.minhas = state.minhas.filter((item) => item.id !== id);
            persist();
        },
    };
}
