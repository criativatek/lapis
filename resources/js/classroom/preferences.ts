import { reactive, readonly } from 'vue';
import type {
    ClassroomAccount,
    ClassroomAccountItem,
    ClassroomItemPayload,
    ClassroomTransport,
} from './account';
import {
    createHttpTransport,
    createSyncQueue,
    emptyAccount,
    newClientKey,
} from './account';
import type { ClassroomContext } from './activities';
import type { AmbientId } from './ambients';
import { isAmbientId } from './ambients';
import {
    DEVICE_STORAGE_KEY,
    purgeLegacyClassroomStorage,
    runStorageKey,
} from './browserData';
import type { StageSession } from './engine';
import { isRestorable, MAX_MINUTES, parseSession } from './engine';
import type {
    ClosingGender,
    Phrase,
    PhraseLibraryState,
    PhraseMode,
} from './phrases';
import { isPhraseCategory } from './phrases';
import { fromReference, toReference } from './runReference';
import type { SoundPreference } from './sound';
import { isSoundPreference } from './sound';

/**
 * Preferências e memória da Sala de Aula — persistência híbrida (opção C).
 *
 *  - Recursos reutilizáveis (frases próprias, favoritas e ocultas; mensagem
 *    final própria; leitura; «As minhas atividades»; ambiente, som e as outras
 *    preferências do ecrã): na CONTA do professor, no servidor (`account.ts`).
 *    Seguem a pessoa e encontram-se em qualquer computador.
 *  - Configuração do equipamento (volume, ecrã inteiro, contraste, esconder os
 *    controlos): no `localStorage`, numa chave SEM âmbito de pessoa e sem texto
 *    nenhum (`DEVICE_STORAGE_KEY`). Não é sensível.
 *  - A atividade em curso: em memória, mais uma referência SEM TEXTO no
 *    `sessionStorage` do separador (`runReference.ts`), na chave do professor
 *    (`storage_scope`, um HMAC opaco vindo do servidor). Morre com o separador
 *    e apaga-se ao terminar a sessão.
 *  - O sumário, o TPC e a mensagem escrita no momento: só em memória.
 *
 * No navegador não fica nenhum texto do professor: outra pessoa no mesmo
 * computador não recupera nada. Nada daqui é sobre alunos.
 *
 * Cada valor lido é validado: um valor inválido (versão antiga, edição
 * manual) cai no valor por omissão em vez de rebentar o palco.
 */

export {
    DEVICE_STORAGE_KEY,
    forgetClassroomBrowserData,
    forgetThisDevice,
    LEGACY_STORAGE_PREFIX,
    purgeLegacyClassroomStorage,
    RUN_STORAGE_PREFIX,
    runStorageKey,
} from './browserData';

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
    /** A sessão do palco em curso (em memória; no separador só a referência sem texto). */
    run: StageSession | null;
};

export { MAX_MINUTES };
export const MAX_MY_ACTIVITIES = 50;
export const MAX_OWN_PHRASES = 200;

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
        // D-7: o sumário já não se mostra sozinho no fim; «sumario» passa a neutro.
        depoisDoFim:
            value.depoisDoFim === 'sumario'
                ? 'neutro'
                : oneOf(
                      value.depoisDoFim,
                      ['manter', 'neutro'] as const,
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

function resolveStorage(
    kind: 'local' | 'session',
    storage?: Storage | null,
): Storage | null {
    if (storage !== undefined) {
        return storage;
    }

    try {
        if (typeof window === 'undefined') {
            return null;
        }

        return kind === 'local' ? window.localStorage : window.sessionStorage;
    } catch {
        return null;
    }
}

// ── Configuração do equipamento ─────────────────────────

/** Os únicos campos que ficam no navegador: nenhum é texto. */
export const DEVICE_FIELDS = [
    'volume',
    'ecraInteiro',
    'contraste',
    'esconderApos',
] as const;

type DeviceField = (typeof DEVICE_FIELDS)[number];
export type DevicePreferences = Pick<ClassroomPreferences, DeviceField>;

/** As preferências que vão para a conta (o resto do ecrã, sem os textos). */
export const ACCOUNT_PREFERENCE_FIELDS = [
    'ambiente',
    'som',
    'mostrarHora',
    'aviso30',
    'fraseModo',
    'fraseFixa',
    'rotacao',
    'depoisDoFim',
    'genero',
    'fraseFimFixa',
    'inicial',
    'inicialDestaque',
    'marcadorFecho',
] as const satisfies readonly (keyof ClassroomPreferences)[];

function pick<T extends object, K extends keyof T>(
    source: T,
    keys: readonly K[],
): Pick<T, K> {
    const result = {} as Pick<T, K>;

    for (const key of keys) {
        result[key] = source[key];
    }

    return result;
}

export function loadDevicePreferences(
    storage?: Storage | null,
): DevicePreferences {
    const defaults = pick(defaultPreferences(), DEVICE_FIELDS);
    const target = resolveStorage('local', storage);

    if (!target) {
        return defaults;
    }

    try {
        const raw = target.getItem(DEVICE_STORAGE_KEY);
        const parsed = raw ? (JSON.parse(raw) as unknown) : null;

        return pick(
            parsePreferences(isRecord(parsed) ? parsed : {}),
            DEVICE_FIELDS,
        );
    } catch {
        return defaults;
    }
}

export function saveDevicePreferences(
    preferences: ClassroomPreferences,
    storage?: Storage | null,
): boolean {
    const target = resolveStorage('local', storage);

    if (!target) {
        return false;
    }

    try {
        target.setItem(
            DEVICE_STORAGE_KEY,
            JSON.stringify(pick(preferences, DEVICE_FIELDS)),
        );

        return true;
    } catch {
        return false;
    }
}

// ── A conta ─────────────────────────────────────────────

/** O estado da Sala de Aula a partir do que a conta trouxe (e do equipamento). */
export function stateFromAccount(
    account: ClassroomAccount,
    device: Partial<DevicePreferences> = {},
): ClassroomState {
    const items = account.items ?? [];
    const remote = isRecord(account.preferences) ? account.preferences : {};
    const closing = items.find((item) => item.kind === 'closing');
    const reading = items.find((item) => item.kind === 'reading');

    return {
        v: 1,
        prefs: parsePreferences({
            ...remote,
            ...device,
            agradecimentoProprio: closing?.body ?? '',
        }),
        frases: parsePhraseLibrary({
            fav: remote.fav,
            ocultas: remote.ocultas,
            recentes: [],
            proprias: items
                .filter((item) => item.kind === 'phrase')
                .sort((a, b) => a.position - b.position)
                .map((item) => ({
                    id: item.ulid,
                    category: item.title,
                    text: item.body ?? '',
                })),
        }),
        leitura: reading
            ? parseReading({
                  nome: reading.title,
                  eyebrow: reading.body ?? '',
                  dur: reading.duration_minutes,
                  amb: reading.ambient,
              })
            : defaultReading(),
        // A atividade mais recente primeiro (posição maior), como na página.
        minhas: parseMyActivities(
            items
                .filter((item) => item.kind === 'activity')
                .sort((a, b) => b.position - a.position)
                .map((item) => ({
                    id: item.ulid,
                    nome: item.title,
                    dur: item.duration_minutes,
                    instr: item.body ?? '',
                    amb: item.ambient ?? 'pref',
                })),
        ),
        run: null,
    };
}

/** O que se grava nas preferências da conta: sem textos, só escolhas e ids. */
export function accountPreferencesOf(
    state: ClassroomState,
): Record<string, unknown> {
    return {
        ...pick(state.prefs, ACCOUNT_PREFERENCE_FIELDS),
        fav: [...state.frases.fav],
        ocultas: [...state.frases.ocultas],
    };
}

export type ClassroomStore = ReturnType<typeof createClassroomStore>;

export type ClassroomStoreOptions = {
    account?: ClassroomAccount | null;
    context?: ClassroomContext;
    transport?: ClassroomTransport;
    notify?: (message: string) => void;
    local?: Storage | null;
    /** O âmbito só da pessoa, enviado nas gravações (`X-Classroom-Scope`). */
    accountScope?: string;
    session?: Storage | null;
};

type TrackedItem = {
    ulid: string | null;
    revision: number;
    /** A chave de idempotência da criação, a mesma em todas as tentativas. */
    clientKey?: string;
    /** O último conteúdo enviado (para saber o ulid de uma criação sem resposta). */
    lastPayload?: ClassroomItemPayload;
    /** O que se enviou e ainda não teve resposta, em forma comparável. */
    unacked?: Set<string>;
    /** Uma gravação que ficou por fazer porque o item saiu da página (apagar). */
    dropped?: boolean;
};

/** A leitura ou a mensagem final com duas versões: a desta página e a do servidor. */
export type ClassroomConflict = {
    id: string;
    kind: 'reading' | 'closing';
    mine: ClassroomItemPayload;
    theirs: ClassroomAccountItem;
};

const REINSTATED_MESSAGE =
    'Este texto foi alterado noutro aparelho depois de o apagar aqui. Voltou a versão mais recente; pode apagá-lo outra vez, se quiser.';

/** O mesmo texto (sem contar a posição). */
function sameContent(
    mine: ClassroomItemPayload,
    theirs: ClassroomAccountItem,
): boolean {
    return (
        comparable({ ...mine, position: 0 }) ===
        comparable({ ...theirs, position: 0 })
    );
}

/** O conteúdo de um item tal como o servidor o guarda ('' passa a null). */
function comparable(item: ClassroomItemPayload | ClassroomAccountItem): string {
    // Como o servidor guarda: sem espaços nas pontas (TrimStrings) e '' como null.
    const empty = (value: string | null) => {
        const trimmed = typeof value === 'string' ? value.trim() : value;

        return trimmed === '' ? null : trimmed;
    };

    return JSON.stringify([
        item.kind,
        empty(item.title),
        empty(item.body),
        item.duration_minutes ?? null,
        item.ambient ?? null,
        item.position,
    ]);
}

/** JSON com as chaves por ordem (o MySQL devolve o JSON reordenado). */
function canonical(value: unknown): string {
    return JSON.stringify(value, (_key, item: unknown) =>
        isRecord(item)
            ? Object.fromEntries(
                  Object.keys(item)
                      .sort()
                      .map((key) => [key, item[key]]),
              )
            : item,
    );
}

const sameList = (a: string[], b: string[]) =>
    a.length === b.length && a.every((item, index) => item === b[index]);

/**
 * Estado reativo da Sala de Aula. Começa no que a conta trouxe (igual no
 * servidor e no cliente, para não haver diferenças de hidratação) e só lê o
 * navegador em `load()`, chamado depois de montar.
 */
export function createClassroomStore(
    scope: string,
    options: ClassroomStoreOptions = {},
) {
    const account = options.account ?? emptyAccount();
    const transport =
        options.transport ?? createHttpTransport(options.accountScope ?? scope);
    const context = options.context ?? null;
    const state = reactive<ClassroomState>(stateFromAccount(account));
    // O estado das gravações, para a página mostrar uma linha neutra (sem
    // conteúdo) enquanto há alguma por fazer ou depois de uma falhar.
    const sync = reactive({
        pending: 0,
        problem: null as string | null,
        /** O instante da última gravação com êxito (para o «Guardado»). */
        savedAt: 0,
    });
    const markSaved = () => {
        sync.savedAt = Date.now();
    };
    const queue = createSyncQueue((message) => {
        sync.problem = message;
        options.notify?.(message);
    });
    const report = (message: string) => options.notify?.(message);
    /**
     * A leitura ou a mensagem final alteradas aqui e noutro dispositivo ao mesmo
     * tempo: nenhuma das duas versões se perde em silêncio — o professor escolhe.
     */
    const conflicts = reactive<ClassroomConflict[]>([]);
    const deleteGenerations = new Map<string, number>();
    let settingsRevision = account.revision ?? 0;
    // O que se enviou e ainda não teve resposta (preferências, em forma canónica).
    const unackedSettings = new Set<string>();
    // Cada item escrito pelo professor, pelo id que o estado usa. Um item criado
    // agora tem um id provisório até o servidor responder com o ulid.
    const tracked = new Map<string, TrackedItem>();
    const queuedKeys = new Set<string>();
    // Provisório → ulid, para os pedidos que já estavam na fila com o provisório.
    const aliases = new Map<string, string>();
    const resolve = (id: string): string => aliases.get(id) ?? id;
    let withoutText = false;
    let readingId: string | null = null;
    let closingId: string | null = null;
    let sequence = 0;

    const positions = new Map<string, number>();
    let nextPhrasePosition = 0;
    let nextActivityPosition = 0;

    for (const item of account.items ?? []) {
        tracked.set(item.ulid, { ulid: item.ulid, revision: item.revision });
        positions.set(item.ulid, item.position);

        if (item.kind === 'phrase') {
            nextPhrasePosition = Math.max(
                nextPhrasePosition,
                item.position + 1,
            );
        }

        if (item.kind === 'activity') {
            nextActivityPosition = Math.max(
                nextActivityPosition,
                item.position + 1,
            );
        }

        if (item.kind === 'reading') {
            readingId = item.ulid;
        }

        if (item.kind === 'closing') {
            closingId = item.ulid;
        }
    }

    /** Põe um pedido na fila; um pedido igual ainda por começar não se repete. */
    function enqueue(
        key: string,
        job: () => Promise<'done' | 'retry' | 'drop' | 'hold'>,
    ): Promise<void> {
        if (queuedKeys.has(key)) {
            return queue.idle();
        }

        queuedKeys.add(key);

        const done = queue.push(async () => {
            queuedKeys.delete(key);
            const outcome = await job();

            // A tentar de novo, ou à espera na fila (condições por aceitar): fica outra vez marcado, para não se duplicar.
            if (outcome === 'retry' || outcome === 'hold') {
                queuedKeys.add(key);
            }

            if (outcome === 'done') {
                sync.problem = null;
            }

            // Depois de a fila tirar (ou não) este pedido.
            setTimeout(() => {
                sync.pending = queue.pending;
            }, 0);

            return outcome;
        });

        sync.pending = queue.pending;

        return done.then(() => {
            sync.pending = queue.pending;
        });
    }

    function provisionalId(prefix: string): string {
        sequence += 1;

        return `${prefix}${Date.now().toString(36)}${sequence}`;
    }

    /** O id provisório passa a ser o ulid em todo o lado onde aparece. */
    function renameId(from: string, to: string): void {
        if (from === to) {
            return;
        }

        aliases.set(from, to);

        // As favoritas, ocultas e frases fixas são preferências da conta: com o
        // ulid no lugar do provisório, voltam a gravar-se.
        const referenced =
            state.frases.fav.includes(from) ||
            state.frases.ocultas.includes(from) ||
            state.prefs.fraseFixa === from ||
            state.prefs.fraseFimFixa === from;

        const swap = (id: string) => (id === from ? to : id);

        state.frases = {
            ...state.frases,
            proprias: state.frases.proprias.map((phrase) =>
                phrase.id === from ? { ...phrase, id: to } : phrase,
            ),
            fav: state.frases.fav.map(swap),
            ocultas: state.frases.ocultas.map(swap),
            recentes: state.frases.recentes.map(swap),
        };
        state.minhas = state.minhas.map((activity) =>
            activity.id === from ? { ...activity, id: to } : activity,
        );

        if (
            state.prefs.fraseFixa === from ||
            state.prefs.fraseFimFixa === from
        ) {
            state.prefs = {
                ...state.prefs,
                fraseFixa:
                    state.prefs.fraseFixa === from ? to : state.prefs.fraseFixa,
                fraseFimFixa:
                    state.prefs.fraseFimFixa === from
                        ? to
                        : state.prefs.fraseFimFixa,
            };
        }

        if (state.run?.cfg.activityId === from) {
            state.run = {
                ...state.run,
                cfg: { ...state.run.cfg, activityId: to },
            };
            writeReference();
        }

        const entry = tracked.get(from);

        if (entry) {
            tracked.delete(from);
            tracked.set(to, entry);
        }

        const position = positions.get(from);

        if (position !== undefined) {
            positions.delete(from);
            positions.set(to, position);
        }

        if (readingId === from) {
            readingId = to;
        }

        if (closingId === from) {
            closingId = to;
        }

        if (referenced) {
            saveSettings();
        }
    }

    // ── Preferências da conta ──
    function saveSettings(): void {
        void enqueue('settings', async () => {
            const sending = accountPreferencesOf(state as ClassroomState);

            unackedSettings.add(canonical(sending));

            const result = await transport.saveSettings(
                sending,
                settingsRevision,
            );

            if (result.ok) {
                settingsRevision = result.data.revision;
                unackedSettings.clear();
                markSaved();

                return 'done';
            }

            // Uma resposta perdida: o servidor gravou o que esta página enviou, e a
            // repetição chega com a revisão antiga. Não é um conflito — é a própria
            // gravação. Aprende-se a revisão e grava-se o que houver de mais recente.
            if (
                result.status === 409 &&
                isRecord(result.data) &&
                isRecord(result.data.preferences) &&
                unackedSettings.has(canonical(result.data.preferences))
            ) {
                settingsRevision = Number(result.data.revision) || 0;
                unackedSettings.clear();

                if (
                    canonical(accountPreferencesOf(state as ClassroomState)) !==
                    canonical(result.data.preferences)
                ) {
                    saveSettings();
                }

                return 'done';
            }

            if (
                result.status === 409 &&
                isRecord(result.data) &&
                'revision' in result.data
            ) {
                // Outra janela ou outro computador gravou primeiro: fica o do servidor.
                const data = result.data as {
                    preferences?: unknown;
                    revision?: unknown;
                    message?: unknown;
                };
                const remote = isRecord(data.preferences)
                    ? data.preferences
                    : {};

                settingsRevision = Number(data.revision) || 0;
                unackedSettings.clear();
                state.prefs = parsePreferences({
                    ...state.prefs,
                    ...remote,
                    ...pick(state.prefs, DEVICE_FIELDS),
                    agradecimentoProprio: state.prefs.agradecimentoProprio,
                });
                state.frases = {
                    ...state.frases,
                    fav: stringList(remote.fav),
                    ocultas: stringList(remote.ocultas),
                };
                options.notify?.(
                    typeof data.message === 'string'
                        ? data.message
                        : 'As preferências da Sala de Aula foram alteradas noutro sítio. Ficaram as mais recentes.',
                );

                return 'done';
            }

            return queue.failure(result.status, result.data);
        });
    }

    // ── Itens (frases, atividades, leitura, fecho) ──
    /**
     * Um item que o servidor devolveu. Depois de gravar com êxito só se aprende o
     * ulid e a revisão (o professor pode ter continuado a escrever entretanto);
     * num conflito (409) fica o texto do servidor.
     */
    function adoptServerItem(
        clientId: string,
        item: ClassroomAccountItem,
        overwrite = false,
    ): void {
        tracked.set(clientId, { ulid: item.ulid, revision: item.revision });
        renameId(clientId, item.ulid);

        if (!overwrite) {
            if (item.kind === 'reading') {
                readingId = item.ulid;
            }

            if (item.kind === 'closing') {
                closingId = item.ulid;
            }

            return;
        }

        const id = item.ulid;

        if (item.kind === 'phrase') {
            state.frases = {
                ...state.frases,
                proprias: parsePhraseLibrary({
                    proprias: state.frases.proprias.map((phrase) =>
                        phrase.id === id
                            ? {
                                  id,
                                  category: item.title,
                                  text: item.body ?? '',
                              }
                            : phrase,
                    ),
                }).proprias,
            };
        } else if (item.kind === 'activity') {
            state.minhas = parseMyActivities(
                state.minhas.map((activity) =>
                    activity.id === id
                        ? {
                              id,
                              nome: item.title,
                              dur: item.duration_minutes,
                              instr: item.body ?? '',
                              amb: item.ambient ?? 'pref',
                          }
                        : activity,
                ),
            );
        } else if (item.kind === 'reading') {
            readingId = id;
            state.leitura = parseReading({
                nome: item.title,
                eyebrow: item.body ?? '',
                dur: item.duration_minutes,
                amb: item.ambient,
            });
        } else {
            closingId = id;
            state.prefs = parsePreferences({
                ...state.prefs,
                agradecimentoProprio: item.body ?? '',
            });
        }
    }

    /**
     * Uma criação já enviada cuja resposta se perdeu: volta a enviar-se o mesmo
     * conteúdo com a mesma chave, e o servidor devolve o item (sem duplicar).
     */
    async function learnUlid(
        id: string,
        entry: TrackedItem,
    ): Promise<'done' | 'retry' | 'drop' | 'hold' | 'known' | 'changed'> {
        if (entry.ulid || !entry.clientKey || !entry.lastPayload) {
            return 'known';
        }

        const result = await transport.createItem({
            ...entry.lastPayload,
            client_key: entry.clientKey,
        });

        if (result.ok) {
            adoptServerItem(id, result.data.item);

            return 'known';
        }

        // Criado aqui (a resposta perdeu-se) e alterado noutro dispositivo
        // entretanto: não se apaga em silêncio. Volta a versão mais recente.
        if (
            result.status === 409 &&
            isRecord(result.data) &&
            isRecord(result.data.item)
        ) {
            reinstate(id, result.data.item as ClassroomAccountItem);

            return 'changed';
        }

        return queue.failure(result.status, result.data);
    }

    function inConflict(id: string): boolean {
        const key = resolve(id);

        return conflicts.some(
            (conflict) => conflict.id === key || resolve(conflict.id) === key,
        );
    }

    function openConflict(
        id: string,
        mine: ClassroomItemPayload,
        theirs: ClassroomAccountItem,
    ): void {
        const existing = conflicts.findIndex((conflict) => conflict.id === id);
        const conflict: ClassroomConflict = {
            id,
            kind: theirs.kind as 'reading' | 'closing',
            mine,
            theirs,
        };

        if (existing >= 0) {
            conflicts.splice(existing, 1, conflict);
        } else {
            conflicts.push(conflict);
        }
    }

    /**
     * Um item que o professor apagou aqui, mas que outro dispositivo alterou
     * entretanto: volta à página na versão mais recente, com um aviso. Apagá-lo
     * outra vez é uma decisão do professor, já a conhecer essa versão.
     */
    function reinstate(id: string, item: ClassroomAccountItem): void {
        // Um «Eliminar» deste item que ainda esperava na fila já não vale: foi
        // pedido sem conhecer a versão mais recente.
        const generation = (deleteGenerations.get(resolve(id)) ?? 0) + 1;

        deleteGenerations.set(id, generation);
        deleteGenerations.set(item.ulid, generation);
        tracked.set(id, { ulid: item.ulid, revision: item.revision });
        renameId(id, item.ulid);
        positions.set(item.ulid, item.position);

        if (item.kind === 'activity') {
            if (!state.minhas.some((activity) => activity.id === item.ulid)) {
                state.minhas = parseMyActivities([
                    {
                        id: item.ulid,
                        nome: item.title,
                        dur: item.duration_minutes,
                        instr: item.body ?? '',
                        amb: item.ambient ?? 'pref',
                    },
                    ...state.minhas,
                ]);
            }
        } else if (item.kind === 'phrase') {
            if (
                !state.frases.proprias.some((phrase) => phrase.id === item.ulid)
            ) {
                state.frases = {
                    ...state.frases,
                    proprias: parsePhraseLibrary({
                        proprias: [
                            ...state.frases.proprias,
                            {
                                id: item.ulid,
                                category: item.title,
                                text: item.body ?? '',
                            },
                        ],
                    }).proprias,
                };
            }
        } else {
            adoptServerItem(item.ulid, item, true);
        }

        if (item.kind === 'closing') {
            closingId = item.ulid;
        }

        report(REINSTATED_MESSAGE);
    }

    function syncItem(
        clientId: string,
        payloadOf: () => ClassroomItemPayload | null,
    ): void {
        if (!tracked.has(resolve(clientId))) {
            tracked.set(resolve(clientId), { ulid: null, revision: 0 });
        }

        void enqueue(`item:${resolve(clientId)}`, async () => {
            // O id pode ter mudado (provisório → ulid) enquanto esperava na fila.
            const id = resolve(clientId);
            const entry = tracked.get(id);
            const payload = payloadOf();

            if (!entry) {
                return 'done';
            }

            // Em conflito: nada se envia até o professor escolher (o texto desta
            // página fica na página; a escolha decide o que vai para o servidor).
            if (inConflict(id)) {
                return 'done';
            }

            if (!payload) {
                // Fica registado: se o «Anular» o devolver, esta gravação refaz-se.
                entry.dropped = true;

                // Apagado entretanto: se a criação pode ter chegado ao servidor,
                // aprende-se o ulid para o «Eliminar» que vem a seguir o apagar lá.
                const learned = await learnUlid(id, entry);

                return learned === 'known' || learned === 'changed'
                    ? 'done'
                    : learned;
            }

            entry.lastPayload = payload;
            (entry.unacked ??= new Set()).add(comparable(payload));

            const result = entry.ulid
                ? await transport.updateItem(entry.ulid, {
                      ...payload,
                      revision: entry.revision,
                  })
                : await transport.createItem({
                      ...payload,
                      client_key: (entry.clientKey ??= newClientKey()),
                  });

            if (result.ok) {
                adoptServerItem(id, result.data.item);
                markSaved();

                return 'done';
            }

            const conflict = isRecord(result.data) ? result.data : null;

            if (result.status === 409 && conflict && isRecord(conflict.item)) {
                const item = conflict.item as ClassroomAccountItem;

                // A própria gravação, cuja resposta se perdeu: a repetição chegou
                // com a revisão antiga. Aprende-se a revisão e grava-se o mais recente.
                if (entry.ulid && entry.unacked?.has(comparable(item))) {
                    entry.revision = item.revision;
                    entry.unacked.clear();

                    const latest = payloadOf();

                    if (latest && comparable(latest) !== comparable(item)) {
                        syncItem(id, payloadOf);
                    }

                    return 'done';
                }

                // A leitura ou a mensagem final: já existia (outro dispositivo criou
                // primeiro) ou foi alterada noutro sítio. Se o texto for o mesmo,
                // fica; se não, o professor escolhe qual das duas versões fica.
                if (payload.kind === 'reading' || payload.kind === 'closing') {
                    if (sameContent(payload, item)) {
                        adoptServerItem(id, item);
                    } else {
                        // A revisão fica a antiga até o professor escolher: outra
                        // gravação entretanto volta a dar conflito, não sobrescreve.
                        tracked.set(id, { ...entry, ulid: item.ulid });
                        renameId(id, item.ulid);
                        openConflict(item.ulid, payload, item);
                    }

                    return 'done';
                }

                // Atualizado noutro sítio: fica o do servidor.
                adoptServerItem(id, item, true);

                if (typeof conflict.message === 'string') {
                    options.notify?.(conflict.message);
                }

                return 'done';
            }

            return queue.failure(result.status, result.data);
        });
    }

    function deleteItem(clientId: string): void {
        const generation = deleteGenerations.get(resolve(clientId)) ?? 0;

        void enqueue(`delete:${clientId}`, async () => {
            const key = resolve(clientId);
            const value = tracked.get(key);

            if ((deleteGenerations.get(key) ?? 0) !== generation) {
                return 'done';
            }

            if (!value) {
                return 'done';
            }

            // Em conflito: apagar também espera pela escolha do professor.
            if (inConflict(key)) {
                return 'done';
            }

            // Uma criação sem resposta pode ter chegado: primeiro o ulid, depois apagar.
            const learned = await learnUlid(key, value);

            if (learned === 'changed') {
                return 'done';
            }

            if (learned !== 'known') {
                return learned;
            }

            const current = tracked.get(resolve(key));

            if (!current?.ulid) {
                tracked.delete(resolve(key));

                return 'done';
            }

            // Sempre com a revisão vista: o servidor recusa apagar o que outro
            // aparelho alterou (também se a revisão conhecida for 0).
            const result = await transport.deleteItem(
                current.ulid,
                current.revision,
            );

            if (result.ok || result.status === 404) {
                tracked.delete(resolve(key));
                markSaved();

                return 'done';
            }

            // Alterado noutro dispositivo desde que esta página o viu.
            if (
                result.status === 409 &&
                isRecord(result.data) &&
                isRecord(result.data.item)
            ) {
                reinstate(
                    resolve(key),
                    result.data.item as ClassroomAccountItem,
                );

                return 'done';
            }

            return queue.failure(result.status, result.data);
        });
    }

    /**
     * A posição de cada frase ou atividade fica fixa: uma nova recebe a seguinte
     * à maior. Apagar ou acrescentar não renumera as outras (nada de dezenas de
     * pedidos por um clique). As frases mostram-se por ordem crescente; as
     * atividades, a mais recente primeiro.
     */
    function positionOf(id: string, kind: 'phrase' | 'activity'): number {
        const key = resolve(id);
        const known = positions.get(key);

        if (known !== undefined) {
            return known;
        }

        const next =
            kind === 'phrase' ? nextPhrasePosition++ : nextActivityPosition++;

        positions.set(key, next);

        return next;
    }

    const phrasePayload = (id: string) => (): ClassroomItemPayload | null => {
        const index = state.frases.proprias.findIndex(
            (phrase) => phrase.id === resolve(id),
        );
        const phrase = state.frases.proprias[index];

        return phrase
            ? {
                  kind: 'phrase',
                  title: phrase.category,
                  body: phrase.text,
                  duration_minutes: null,
                  ambient: null,
                  position: positionOf(phrase.id, 'phrase'),
              }
            : null;
    };

    const activityPayload = (id: string) => (): ClassroomItemPayload | null => {
        const index = state.minhas.findIndex(
            (activity) => activity.id === resolve(id),
        );
        const activity = state.minhas[index];

        return activity
            ? {
                  kind: 'activity',
                  title: activity.nome,
                  body: activity.instr,
                  duration_minutes: activity.dur,
                  ambient: activity.amb === 'pref' ? null : activity.amb,
                  position: positionOf(activity.id, 'activity'),
              }
            : null;
    };

    function syncReading(): void {
        readingId ??= provisionalId('R');
        syncItem(readingId, () => ({
            kind: 'reading',
            title: state.leitura.nome,
            body: state.leitura.eyebrow || null,
            duration_minutes: state.leitura.dur,
            ambient: state.leitura.amb,
            position: 0,
        }));
    }

    function syncClosing(): void {
        const text = state.prefs.agradecimentoProprio.trim();

        if (!text) {
            if (closingId) {
                deleteItem(closingId);
                closingId = null;
            }

            return;
        }

        closingId ??= provisionalId('C');
        syncItem(closingId, () => {
            const body = state.prefs.agradecimentoProprio.trim();

            return body
                ? {
                      kind: 'closing',
                      title: null,
                      body,
                      duration_minutes: null,
                      ambient: null,
                      position: 0,
                  }
                : null;
        });
    }

    // ── Apagar com «Anular» ──
    type PendingRemoval = {
        kind: 'activity' | 'phrase';
        fire: () => void;
        timer: ReturnType<typeof setTimeout>;
    };
    const pendingRemovals = new Map<string, PendingRemoval>();

    function schedulePendingRemoval(
        kind: 'activity' | 'phrase',
        id: string,
        delayMs: number,
        fire: () => void,
        restore: () => void,
    ): () => void {
        const removal: PendingRemoval = {
            kind,
            fire,
            timer: setTimeout(() => {
                pendingRemovals.delete(id);
                fire();
            }, delayMs),
        };

        pendingRemovals.set(id, removal);

        return () => {
            const waiting = pendingRemovals.get(id) === removal;

            clearTimeout(removal.timer);
            pendingRemovals.delete(id);
            restore();

            // Já tinha ido ao servidor (o limite obrigou): volta como item novo.
            if (!waiting) {
                tracked.delete(resolve(id));
            }
        };
    }

    /**
     * No limite (50 atividades, 200 frases), um apagar ainda à espera do «Anular»
     * conta no servidor: antes de acrescentar, vai já (senão o servidor recusa).
     */
    function flushPendingRemovals(kind: 'activity' | 'phrase'): void {
        for (const [id, removal] of [...pendingRemovals.entries()]) {
            if (removal.kind === kind) {
                clearTimeout(removal.timer);
                pendingRemovals.delete(id);
                removal.fire();
            }
        }
    }

    /**
     * Depois do «Anular»: o item volta à fila de gravação se tinha uma gravação
     * por fazer (sem ligação, a fila correu sem ele) ou se nunca chegou ao
     * servidor. Sem nada pendente, não se faz pedido nenhum.
     */
    function resyncIfNeeded(
        id: string,
        payloadOf: () => ClassroomItemPayload | null,
    ): void {
        const entry = tracked.get(resolve(id));

        if (!entry || !entry.ulid || entry.dropped) {
            if (entry) {
                entry.dropped = false;
            }

            syncItem(resolve(id), payloadOf);
        }
    }

    function pendingCount(kind: 'activity' | 'phrase'): number {
        return [...pendingRemovals.values()].filter(
            (removal) => removal.kind === kind,
        ).length;
    }

    // ── A atividade em curso (só a referência, sem texto, no separador) ──
    const sessionStorageTarget = () =>
        resolveStorage('session', options.session);

    function writeReference(): void {
        const target = sessionStorageTarget();

        if (!target || !scope) {
            return;
        }

        try {
            if (state.run) {
                target.setItem(
                    runStorageKey(scope),
                    JSON.stringify(toReference(state.run as StageSession)),
                );
            } else {
                target.removeItem(runStorageKey(scope));
            }
        } catch {
            // Cheio ou bloqueado (modo privado): continua a funcionar sem memória.
        }
    }

    function readReference(): unknown {
        const target = sessionStorageTarget();

        if (!target || !scope) {
            return null;
        }

        try {
            const raw = target.getItem(runStorageKey(scope));

            return raw ? JSON.parse(raw) : null;
        } catch {
            return null;
        }
    }

    return {
        state,
        /**
         * Depois de recarregar, se a atividade em curso era uma mensagem escrita
         * no momento ou uma atividade «só desta vez»: o texto não se guardou.
         */
        get restoredWithoutText(): boolean {
            return withoutText;
        },
        /**
         * Lê o navegador: apaga a chave antiga, aplica a configuração do
         * equipamento e reconstrói a atividade em curso a partir da referência
         * sem texto. Só se recupera se for desta aula e recente (`isRestorable`);
         * caso contrário descarta-se, com a cortina que tivesse.
         */
        load(lessonUlid: string | null = null, now: number = Date.now()): void {
            purgeLegacyClassroomStorage(options.local);
            state.prefs = parsePreferences({
                ...state.prefs,
                ...loadDevicePreferences(options.local),
            });

            const rebuilt = fromReference(
                readReference(),
                state as ClassroomState,
                context,
            );

            if (rebuilt && isRestorable(rebuilt.session, lessonUlid, now)) {
                state.run = rebuilt.session;
                withoutText = rebuilt.withoutText;
            } else {
                state.run = null;
                withoutText = false;
                writeReference();
            }
        },
        persist(): void {
            saveDevicePreferences(
                state.prefs as ClassroomPreferences,
                options.local,
            );
            writeReference();
        },
        setRun(run: StageSession | null): void {
            state.run = run ? { ...run, savedAt: Date.now() } : null;
            writeReference();
        },
        updatePrefs(patch: Partial<ClassroomPreferences>): void {
            const before = { ...state.prefs };

            state.prefs = parsePreferences({ ...state.prefs, ...patch });

            const changed = (
                Object.keys(patch) as (keyof ClassroomPreferences)[]
            ).filter((key) => before[key] !== state.prefs[key]);

            if (
                changed.some((key) =>
                    (DEVICE_FIELDS as readonly string[]).includes(key),
                )
            ) {
                saveDevicePreferences(
                    state.prefs as ClassroomPreferences,
                    options.local,
                );
            }

            if (
                changed.some((key) =>
                    (ACCOUNT_PREFERENCE_FIELDS as readonly string[]).includes(
                        key,
                    ),
                )
            ) {
                saveSettings();
            }

            if (changed.includes('agradecimentoProprio')) {
                syncClosing();
            }
        },
        /**
         * Devolve `false` (e não muda nada) se acrescentar frases próprias para
         * lá do máximo: o servidor recusá-las-ia e ficariam só na página.
         */
        updatePhrases(patch: Partial<PhraseLibraryState>): boolean {
            if (
                patch.proprias &&
                patch.proprias.length > MAX_OWN_PHRASES &&
                patch.proprias.length > state.frases.proprias.length
            ) {
                return false;
            }

            if (
                patch.proprias &&
                patch.proprias.length > state.frases.proprias.length &&
                patch.proprias.length + pendingCount('phrase') > MAX_OWN_PHRASES
            ) {
                flushPendingRemovals('phrase');
            }

            const before = state.frases;
            const next = { ...state.frases, ...patch };

            state.frases = next;

            if (
                !sameList(before.fav, next.fav) ||
                !sameList(before.ocultas, next.ocultas)
            ) {
                saveSettings();
            }

            if (patch.proprias) {
                const previous = new Map(
                    before.proprias.map((phrase) => [phrase.id, phrase]),
                );
                const current = new Set(
                    next.proprias.map((phrase) => phrase.id),
                );

                for (const phrase of before.proprias) {
                    if (!current.has(phrase.id)) {
                        deleteItem(phrase.id);
                    }
                }

                // Só as novas e as alteradas: apagar uma não regrava as outras.
                next.proprias.forEach((phrase) => {
                    const old = previous.get(phrase.id);

                    if (
                        !old ||
                        old.text !== phrase.text ||
                        old.category !== phrase.category
                    ) {
                        syncItem(phrase.id, phrasePayload(phrase.id));
                    }
                });
            }
            // `recentes` fica só em memória: não é preferência, e começar uma
            // atividade não faz pedidos.

            return true;
        },
        updateReading(patch: Partial<ReadingActivity>): void {
            state.leitura = parseReading({ ...state.leitura, ...patch });
            syncReading();
        },
        /**
         * Guarda uma atividade. Devolve `false` (e não muda nada) se for nova e
         * já houver o máximo: o servidor recusá-la-ia, e a lista local não perde
         * a mais antiga.
         */
        saveActivity(input: MyActivity): boolean {
            // O formulário pode ainda ter o id provisório (editado antes de o
            // servidor responder): é a mesma atividade.
            const activity = { ...input, id: resolve(input.id) };
            const index = state.minhas.findIndex(
                (item) => item.id === activity.id,
            );

            if (index < 0 && state.minhas.length >= MAX_MY_ACTIVITIES) {
                return false;
            }

            if (
                index < 0 &&
                state.minhas.length + pendingCount('activity') >=
                    MAX_MY_ACTIVITIES
            ) {
                flushPendingRemovals('activity');
            }

            const next = [...state.minhas];

            if (index >= 0) {
                next[index] = activity;
            } else {
                next.unshift(activity);
            }

            state.minhas = parseMyActivities(next);

            // Só a atividade guardada: a posição das outras não muda (a nova fica
            // com a posição seguinte e aparece primeiro, também depois de recarregar).
            syncItem(activity.id, activityPayload(activity.id));

            return true;
        },
        removeActivity(input: string): void {
            const id = resolve(input);

            state.minhas = state.minhas.filter((item) => item.id !== id);
            deleteItem(id);
        },
        /**
         * Apagar com «Anular»: sai já da lista, mas o pedido ao servidor só vai
         * ao fim de `delayMs`. Devolve a função que o anula: volta ao mesmo
         * lugar e entra outra vez na fila de gravação (o que tinha ficado por
         * guardar antes de apagar não se perde). Se a página fechar antes, nada
         * se apaga.
         */
        removeActivityWithUndo(input: string, delayMs = 8000): () => void {
            const id = resolve(input);
            const index = state.minhas.findIndex((item) => item.id === id);
            const removed = state.minhas[index];

            if (!removed) {
                return () => undefined;
            }

            state.minhas = state.minhas.filter((item) => item.id !== id);

            return schedulePendingRemoval(
                'activity',
                id,
                delayMs,
                () => deleteItem(id),
                () => {
                    if (!state.minhas.some((item) => item.id === resolve(id))) {
                        const next = [...state.minhas];

                        next.splice(Math.min(index, next.length), 0, removed);
                        state.minhas = next;
                    }

                    resyncIfNeeded(id, activityPayload(resolve(id)));
                },
            );
        },
        /** O mesmo para uma frase própria (e as favoritas que a tinham). */
        removePhraseWithUndo(input: string, delayMs = 8000): () => void {
            const id = resolve(input);
            const before = state.frases;
            const index = before.proprias.findIndex(
                (phrase) => phrase.id === id,
            );
            const removed = before.proprias[index];

            if (!removed) {
                return () => undefined;
            }

            const wasFavourite = before.fav.includes(id);
            const wasHidden = before.ocultas.includes(id);

            state.frases = {
                ...before,
                proprias: before.proprias.filter((phrase) => phrase.id !== id),
            };

            const fire = () => {
                const current = state.frases;

                state.frases = {
                    ...current,
                    fav: current.fav.filter((item) => item !== id),
                    ocultas: current.ocultas.filter((item) => item !== id),
                };

                if (wasFavourite || wasHidden) {
                    saveSettings();
                }

                deleteItem(id);
            };

            return schedulePendingRemoval('phrase', id, delayMs, fire, () => {
                if (
                    !state.frases.proprias.some(
                        (phrase) => phrase.id === resolve(id),
                    )
                ) {
                    const next = [...state.frases.proprias];

                    next.splice(Math.min(index, next.length), 0, removed);
                    state.frases = { ...state.frases, proprias: next };
                }

                resyncIfNeeded(id, phrasePayload(resolve(id)));
            });
        },
        /** Volta a tentar o que ficou por guardar (a ligação voltou). */
        retrySync(): Promise<void> {
            return queue.retry().then(() => {
                sync.pending = queue.pending;
            });
        },
        /** Resolve quando não há pedidos a correr (testes). */
        settled(): Promise<void> {
            return queue.idle();
        },
        /** Conflitos por decidir (leitura e mensagem final), reativos. */
        conflicts: readonly(conflicts),
        /**
         * «mine»: grava o texto desta página por cima da versão do outro
         * dispositivo, que o professor já viu. «theirs»: fica a do outro.
         */
        resolveConflict(id: string, choice: 'mine' | 'theirs'): void {
            const index = conflicts.findIndex((conflict) => conflict.id === id);

            if (index < 0) {
                return;
            }

            const [conflict] = conflicts.splice(index, 1);

            if (choice === 'theirs') {
                adoptServerItem(conflict.id, conflict.theirs, true);

                return;
            }

            const entry = tracked.get(resolve(conflict.id));

            if (entry) {
                entry.revision = conflict.theirs.revision;
                entry.unacked?.clear();
            }

            if (conflict.kind === 'reading') {
                syncReading();
            } else {
                // A mensagem final daqui pode ter ficado vazia: apagar, mas com a
                // revisão da versão do outro aparelho que o professor viu.
                closingId = conflict.id;
                syncClosing();
            }
        },
        /** `pending` (pedidos por fazer) e `problem` (a última falha), reativos. */
        sync: readonly(sync),
        get pendingSync(): number {
            return queue.pending;
        },
    };
}
