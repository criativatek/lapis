import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useGridDraft } from '@/composables/useGridDraft';
import type { DraftCell, GridDraftScope } from '@/composables/useGridDraft';
import { useUnsavedSource } from '@/composables/useUnsavedForms';
import { sameValue } from '@/lib/higherEducationGrid';
import type { CellValue } from '@/lib/higherEducationGrid';

/**
 * A GRAVAÇÃO AUTOMÁTICA DA GRELHA DO ENSINO SUPERIOR.
 *
 * Cada célula (`inscrição:questão`) e cada estado de estudante (`inscrição:s`) tem o que o servidor
 * tem (`stored`, com a versão) e o que se vê (`local`). O que difere está por guardar e vai em
 * lotes, um de cada vez. Um rascunho no browser (o mesmo da grelha escolar) guarda o que ainda não
 * foi aceite; ao voltar, só se repõe sozinho sobre o mesmo valor em que foi escrito — se o servidor
 * entretanto tiver outro, é um conflito para o docente decidir, nunca uma substituição.
 */
export type SyncStatus = 'saved' | 'saving' | 'unsaved' | 'conflict';

export type Stored = CellValue & { version: number };

type CellResult = {
    enrollment: string;
    item?: string;
    result: 'saved' | 'conflict' | 'error';
    state?: string;
    status?: string;
    points?: string | null;
    version?: number;
    message?: string;
};

const DEBOUNCE_MS = 600;
const RETRY_MS = [2000, 5000, 15000];
const BATCH = 1500;

export const studentKey = (enrollment: string): string => `${enrollment}:s`;

export const cellKey = (enrollment: string, item: string): string =>
    `${enrollment}:${item}`;

const TAB_KEY = 'lapis.he-grid.tab';
const LOCK_PREFIX = 'lapis:he-grid-tab:';

function newTab(): string {
    const id = Math.random().toString(36).slice(2, 10);

    try {
        sessionStorage.setItem(TAB_KEY, id);
    } catch {
        // Sem sessionStorage o rascunho fica com o identificador desta página.
    }

    return id;
}

function currentTab(): string {
    try {
        return sessionStorage.getItem(TAB_KEY) ?? newTab();
    } catch {
        return newTab();
    }
}

const EMPTY: Stored = { state: 'pending', points: null, version: 0 };

export function useHigherEducationGridSync(options: {
    url: string;
    scope: GridDraftScope;
    fingerprint: string;
    initial: Record<string, Stored>;
    /** As chaves que existem hoje: um rascunho de uma questão ou de um estudante que saiu ignora-se. */
    keys: () => Set<string>;
}) {
    const stored = reactive<Record<string, Stored>>({ ...options.initial });
    const local = reactive<Record<string, CellValue>>({});
    /**
     * O que estava gravado quando cada alteração local COMEÇOU. É o que o rascunho guarda como
     * base: depois de um conflito o `stored` já é o valor do outro lado, e usá-lo como base fazia
     * um recarregamento gravar o valor antigo por cima do mais recente. Só muda quando a gravação é
     * aceite ou o docente escolhe «Usar o meu». Sem entrada: o rascunho não tem base.
     */
    const bases = new Map<string, CellValue>();
    const conflicts = reactive<Record<string, true>>({});
    const errors = reactive<Record<string, string>>({});
    const saving = ref(false);
    const failure = ref<string | null>(null);
    /** A recusa veio do portão das condições: a página oferece a ligação para as ler. */
    const conditions = ref(false);
    /** Para onde leva esse aviso, dito pelo servidor: sem 2FA, Configurações › Segurança. */
    const conditionsAction = ref<{ label: string; href: string } | null>(null);
    const restored = ref(0);
    /** O que vai a caminho: enquanto lá está, o que se vê nunca se dá por guardado. */
    const inFlight = new Map<string, CellValue>();

    // Um rascunho por separador: o de um nunca apaga nem substitui o de outro aberto ao lado.
    let tab = currentTab();
    const draftFor = (id: string) =>
        useGridDraft(
            {
                ...options.scope,
                instrumentUlid: `${options.scope.instrumentUlid}~${id}`,
            },
            options.fingerprint,
        );
    let draft = draftFor(tab);
    const own = draft.readDraft();
    let release: (() => void) | null = null;

    let timer: ReturnType<typeof setTimeout> | null = null;
    let flight: Promise<void> | null = null;
    let attempt = 0;

    const storedOf = (key: string): Stored => stored[key] ?? EMPTY;
    const valueOf = (key: string): CellValue => local[key] ?? storedOf(key);
    const dirtyKeys = computed(() => Object.keys(local));
    const sendable = (): string[] =>
        Object.keys(local).filter((key) => !conflicts[key] && !errors[key]);

    const status = computed<SyncStatus>(() => {
        if (Object.keys(conflicts).length > 0) {
            return 'conflict';
        }

        if (saving.value) {
            return 'saving';
        }

        return dirtyKeys.value.length > 0 ? 'unsaved' : 'saved';
    });

    const toDraft = (value: CellValue) => ({
        state: value.state,
        points: value.points === null ? null : Number(value.points),
        reason: null,
    });
    const fromDraft = (cell: {
        state: string;
        points: number | null;
    }): CellValue => ({
        state: cell.state,
        points: cell.points === null ? null : cell.points.toFixed(2),
    });

    function keepDraft(): void {
        const keys = Object.keys(local);

        if (keys.length === 0) {
            draft.clearDraft();

            return;
        }

        const cells: Record<string, DraftCell> = {};

        for (const key of keys) {
            const base = bases.get(key);
            cells[key] = {
                ...toDraft(local[key]),
                ...(base ? { base: toDraft(base) } : {}),
            };
        }

        draft.writeDraft(cells);
    }

    function set(key: string, value: CellValue): void {
        delete errors[key];

        // Repor o valor de antes enquanto outro vai a caminho é uma alteração como as outras: segue
        // no lote seguinte. Só se esquece quando não há nada em voo para esta célula.
        if (sameValue(value, storedOf(key)) && !inFlight.has(key)) {
            forget(key);
        } else {
            if (local[key] === undefined) {
                const { state, points } = storedOf(key);
                bases.set(key, { state, points });
            }

            local[key] = { state: value.state, points: value.points };
        }

        draft.renewCell(key);
        keepDraft();
        schedule();
    }

    /** Deixa de haver alteração local nesta célula. */
    function forget(key: string): void {
        delete local[key];
        delete conflicts[key];
        bases.delete(key);
    }

    function schedule(delay: number = DEBOUNCE_MS): void {
        if (timer !== null) {
            clearTimeout(timer);
        }

        timer = setTimeout(() => {
            timer = null;
            void send();
        }, delay);
    }

    function send(): Promise<void> {
        if (flight !== null) {
            return flight;
        }

        const keys = sendable().slice(0, BATCH);

        if (keys.length === 0) {
            return Promise.resolve();
        }

        flight = deliver(keys).finally(() => {
            flight = null;
        });

        return flight;
    }

    async function deliver(keys: string[]): Promise<void> {
        const sent = new Map<string, CellValue>(
            keys.map((key) => [key, { ...local[key] }]),
        );
        sent.forEach((value, key) => inFlight.set(key, value));
        const cells = [];
        const students = [];

        for (const [key, value] of sent) {
            const [enrollment, item] = key.split(':');
            const version = storedOf(key).version;

            if (item === 's') {
                students.push({ enrollment, status: value.state, version });
            } else {
                cells.push({
                    enrollment,
                    item,
                    state: value.state,
                    points: value.points,
                    version,
                });
            }
        }

        saving.value = true;

        try {
            const response = await fetch(options.url, {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-XSRF-TOKEN': decodeURIComponent(
                        document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '',
                    ),
                },
                body: JSON.stringify({ cells, students }),
            });

            if (!response.ok) {
                const expired = [401, 419].includes(response.status);
                const refusal =
                    response.status === 403
                        ? ((await response.json().catch(() => null)) as {
                              reason?: string;
                              message?: string;
                              action?: { label?: unknown; href?: unknown };
                          } | null)
                        : null;

                // O portão do superior ou as condições de utilização por aceitar (às 00:00 da data, numa grelha
                // aberta): diz o motivo do servidor e leva onde se resolve, em separador novo; o rascunho fica.
                if (
                    refusal?.reason === 'higher_education_conditions' ||
                    refusal?.reason === 'legal_acceptance'
                ) {
                    failure.value = `${refusal.message} O que escreveu fica neste dispositivo.`;
                    conditions.value = true;
                    conditionsAction.value =
                        typeof refusal.action?.label === 'string' &&
                        typeof refusal.action?.href === 'string'
                            ? {
                                  label: refusal.action.label,
                                  href: refusal.action.href,
                              }
                            : null;

                    return;
                }

                failure.value = expired
                    ? 'A sessão terminou. O que escreveu fica neste dispositivo: recarregue a página e inicie sessão.'
                    : response.status === 403
                      ? 'Já não pode alterar esta grelha. O que escreveu fica neste dispositivo.'
                      : 'Não foi possível guardar. O que escreveu fica neste dispositivo e voltamos a tentar.';

                if (!expired && response.status !== 403) {
                    retry();
                }

                return;
            }

            const reply = (await response.json()) as {
                cells: CellResult[];
                students: CellResult[];
            };
            failure.value = null;
            conditions.value = false;
            attempt = 0;

            for (const result of reply.cells) {
                apply(
                    cellKey(result.enrollment, result.item ?? ''),
                    result,
                    sent,
                );
            }

            for (const result of reply.students) {
                apply(studentKey(result.enrollment), result, sent);
            }

            keepDraft();

            if (sendable().length > 0) {
                schedule();
            }
        } catch {
            failure.value =
                'Sem ligação. O que escreveu fica neste dispositivo e voltamos a tentar.';
            retry();
        } finally {
            inFlight.clear();
            saving.value = false;
        }
    }

    function apply(
        key: string,
        result: CellResult,
        sent: Map<string, CellValue>,
    ): void {
        const value = sent.get(key);
        const changedSince =
            local[key] !== undefined &&
            value !== undefined &&
            !sameValue(local[key], value);

        if (result.result === 'error') {
            // O erro é do valor enviado: se entretanto se escreveu outro, é esse que segue.
            if (!changedSince) {
                errors[key] = result.message ?? 'Não foi possível guardar.';
            }

            return;
        }

        const server: Stored = {
            state: result.state ?? result.status ?? 'pending',
            points: result.points ?? null,
            version: result.version ?? 0,
        };
        stored[key] = server;

        if (local[key] !== undefined && sameValue(local[key], server)) {
            forget(key);
        } else if (result.result === 'conflict') {
            conflicts[key] = true;
        } else if (local[key] !== undefined) {
            // Aceite, mas entretanto escreveu-se outro valor: parte agora deste.
            bases.set(key, { state: server.state, points: server.points });
        }
    }

    function retry(): void {
        schedule(RETRY_MS[Math.min(attempt++, RETRY_MS.length - 1)]);
    }

    /** Grava já o que falta. `true` quando não sobra nada por guardar. */
    async function flush(): Promise<boolean> {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }

        for (let round = 0; round < 10; round++) {
            await send();

            if (failure.value !== null || sendable().length === 0) {
                break;
            }
        }

        return Object.keys(local).length === 0;
    }

    function keepStored(key: string): void {
        forget(key);
        delete errors[key];
        keepDraft();
    }

    function useMine(key: string): void {
        const { state, points } = storedOf(key);
        bases.set(key, { state, points });
        delete conflicts[key];
        keepDraft();
        schedule(0);
    }

    function discard(): void {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }

        for (const record of [local, conflicts, errors]) {
            for (const key of Object.keys(record)) {
                delete record[key];
            }
        }

        bases.clear();
        draft.clearDraft();
    }

    function restore(cells: Record<string, DraftCell>): void {
        const keys = options.keys();

        for (const [key, cell] of Object.entries(cells)) {
            const value = fromDraft(cell);

            // O que já se escreveu nesta página é mais novo do que qualquer rascunho.
            if (
                local[key] !== undefined ||
                !keys.has(key) ||
                sameValue(value, storedOf(key))
            ) {
                continue;
            }

            local[key] = value;
            restored.value++;
            const base = cell.base ? fromDraft(cell.base) : null;

            // A base vem do rascunho tal como está: restaurar não a renova.
            if (base) {
                bases.set(key, base);
            } else {
                bases.delete(key);
            }

            if (!base || !sameValue(base, storedOf(key))) {
                conflicts[key] = true;
            }
        }

        keepDraft();

        if (sendable().length > 0) {
            schedule();
        }
    }

    /** Os rascunhos de separadores já fechados passam para este; os dos abertos não se tocam. */
    function adopt(alive: Set<string>): Record<string, DraftCell> {
        const base = `lapis:grid-draft:${options.scope.organizationUlid}:${options.scope.userId}:${options.scope.instrumentUlid}~`;
        const cells: Record<string, DraftCell> = {};
        const others: string[] = [];

        try {
            for (let index = 0; index < localStorage.length; index++) {
                const key = localStorage.key(index);

                if (key?.startsWith(base)) {
                    const id = key.slice(base.length);

                    if (id !== tab && !alive.has(id)) {
                        others.push(id);
                    }
                }
            }
        } catch {
            return cells;
        }

        for (const id of others) {
            const other = draftFor(id);
            const saved = other.readDraft();

            for (const [key, cell] of Object.entries(saved?.cells ?? {})) {
                if (
                    !cells[key] ||
                    (cell.savedAt ?? '') > (cells[key].savedAt ?? '')
                ) {
                    cells[key] = cell;
                }
            }

            other.clearDraft();
        }

        return cells;
    }

    /** Fica com o trinco do separador enquanto a página estiver aberta. `false` se já o tem outro. */
    function hold(locks: LockManager, id: string): Promise<boolean> {
        return new Promise((answer) => {
            void locks.request(
                `${LOCK_PREFIX}${id}`,
                { ifAvailable: true },
                (lock) => {
                    answer(lock !== null);

                    return lock === null
                        ? undefined
                        : new Promise<void>((done) => (release = done));
                },
            );
        });
    }

    async function restoreDraft(): Promise<void> {
        const locks = typeof navigator === 'undefined' ? null : navigator.locks;

        if (!locks) {
            restore({ ...adopt(new Set()), ...(own?.cells ?? {}) });

            return;
        }

        // Um separador duplicado nasce com o mesmo identificador: passa a ter o seu.
        const mine = await hold(locks, tab);

        if (!mine) {
            tab = newTab();
            draft = draftFor(tab);
            await hold(locks, tab);
        }

        const held = (await locks.query()).held ?? [];
        const alive = new Set(
            held
                .map((lock) => lock.name ?? '')
                .filter((name) => name.startsWith(LOCK_PREFIX))
                .map((name) => name.slice(LOCK_PREFIX.length)),
        );

        restore({ ...adopt(alive), ...(mine ? (own?.cells ?? {}) : {}) });
    }

    const persist = () => draft.flush();
    const reconnect = () => schedule(0);

    useUnsavedSource({
        label: 'na grelha de correção',
        isDirty: () => Object.keys(local).length > 0,
        isSubmitting: () => false,
        save: flush,
        discard,
    });

    onMounted(() => {
        void restoreDraft();
        window.addEventListener('pagehide', persist);
        window.addEventListener('online', reconnect);
    });

    onBeforeUnmount(() => {
        persist();

        if (timer !== null) {
            clearTimeout(timer);
            void send();
        }

        release?.();
        window.removeEventListener('pagehide', persist);
        window.removeEventListener('online', reconnect);
    });

    return {
        status,
        failure,
        conditions,
        conditionsAction,
        restored,
        conflicts,
        errors,
        valueOf,
        storedOf,
        /** Por chave: assim só a linha que mudou volta a desenhar-se. */
        isDirty: (key: string): boolean => local[key] !== undefined,
        set,
        flush,
        keepStored,
        useMine,
    };
}
