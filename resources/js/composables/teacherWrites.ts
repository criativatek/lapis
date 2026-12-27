import { router } from '@inertiajs/vue3';
import { reactive } from 'vue';

/**
 * A FILA DE ESCRITAS DA PÁGINA.
 *
 * Uma visita síncrona do Inertia cancela a que estiver a caminho: gravar uma secção enquanto
 * outra ação da página ainda não respondeu deitava fora a primeira, em silêncio. Aqui sai uma
 * de cada vez, pela ordem pedida; com a fila vazia, o pedido parte no mesmo instante.
 *
 * Uso: `queueWrite((track) => router.put(url, data, track({ preserveScroll: true })))`.
 * `track` é o que diz quando o pedido acabou e se o servidor o ACEITOU (`onSuccess`).
 *
 * Enquanto um pedido da fila é lançado, a guarda de alterações por guardar não o interroga
 * (`isDispatching`): é uma escrita da própria página, que não sai dela nem leva o rascunho.
 * Quem quer sair espera pela fila toda (`pendingWrites`).
 */
type VisitHooks = {
    onSuccess?: (...args: never[]) => unknown;
    onFinish?: (...args: never[]) => unknown;
};

export type Track = <T extends object>(options?: T) => T;

type Job = {
    send: (track: Track) => void;
    settle: (saved: boolean) => void;
    adopted: boolean;
    /** De quem é a escrita: «Sair sem guardar» retira as do formulário descartado. */
    owner?: object;
};

/** As escritas por acabar de cada botão: só esse se desativa enquanto espera. */
const pendingKeys = reactive(new Map<string, number>());
let clearedListener: (() => void) | null = null;
let droppedListener: ((paths: string[]) => void) | null = null;

export function isPending(key: string): boolean {
    return (pendingKeys.get(key) ?? 0) > 0;
}

/** A escrita pendurada acabou (ou foi abandonada). */
export function onStallCleared(listener: () => void): void {
    clearedListener = listener;
}

/** Escritas que ficaram por enviar sem o professor o ter pedido: os caminhos a que iam. */
export function onDroppedWrites(listener: (paths: string[]) => void): void {
    droppedListener = listener;
}

const waiting: Job[] = [];
let active: Job | null = null;
let dispatching = false;
let adopting = false;
let stallWaiters: Array<() => void> = [];
let drained: Promise<void> | null = null;
let resolveDrained: (() => void) | null = null;
let stalled = false;
let stallTimer: ReturnType<typeof setTimeout> | null = null;
let stallListener: (() => void) | null = null;

/** Ao fim deste tempo sem resposta, quem espera para sair é avisado e deixa de ficar retido. */
export const STALLED_AFTER_MS = 30_000;

/** Os `post` que levam mesmo a outro lado. */
const EXIT_WRITES = ['/logout', '/organizations/switch', '/academic-years/contexto/escola'];

/** Uma ação da própria página (não navega nem sai): não leva o que está escrito. */
export function staysOnPage(visit?: { method: string; url: URL }): boolean {
    return visit !== undefined && visit.method !== 'get' && !EXIT_WRITES.includes(visit.url.pathname);
}

export function onStalledWrite(listener: () => void): void {
    stallListener = listener;
}

/** Volta a mostrar o aviso: quem pediu para gravar não pode ficar sem resposta. */
export function remindStalled(): void {
    stallListener?.();
}

export function isDispatching(): boolean {
    return dispatching;
}

/** A sair neste instante: uma escrita de fora da fila que esperou pela vez — as guardas podem interrogá-la. */
export function isAdopting(): boolean {
    return adopting;
}

/** Há escritas por acabar, mesmo que a da frente esteja pendurada. */
export function isQueueBusy(): boolean {
    return active !== null || waiting.length > 0;
}

export function isStalled(): boolean {
    return stalled;
}

/** Resolve quando a escrita em curso for dada como pendurada. */
export function whenStalled(): Promise<void> {
    return new Promise((resolve) => stallWaiters.push(resolve));
}

/** Liberta quem espera pelo fim das escritas. A promessa resolvida nunca fica guardada. */
function releaseWaiters(): void {
    const done = resolveDrained;
    drained = null;
    resolveDrained = null;
    done?.();
}

/** A promessa que resolve quando não sobrar nenhuma escrita; `null` com a fila parada. */
export function pendingWrites(): Promise<void> | null {
    return stalled ? null : drained;
}

function stopWaitingClock(): void {
    if (stallTimer !== null) {
        clearTimeout(stallTimer);
        stallTimer = null;
    }

    if (stalled) {
        clearedListener?.();
    }

    stalled = false;
}

function next(): void {
    if (active !== null) {
        return;
    }

    const job = waiting.shift();

    if (job === undefined) {
        releaseWaiters();

        return;
    }

    run(job);
}

/**
 * Deita fora uma escrita que ainda não partiu: corre-a com a visita travada (nada é enviado) e
 * diz a quem a pediu que acabou sem gravar, para nenhum botão nem promessa ficar preso.
 */
function drop(job: Job): string | null {
    let hooks: VisitHooks = {};
    let path: string | null = null;
    const stop = router.on('before', (event) => {
        path = (event as unknown as { detail?: { visit?: { url?: URL } } }).detail?.visit?.url?.pathname ?? '';

        return false;
    }) as unknown;
    const previous = dispatching;
    dispatching = true;

    try {
        job.send(<T extends object>(options?: T): T => {
            hooks = (options ?? {}) as VisitHooks;

            return (options ?? {}) as T;
        });
    } finally {
        dispatching = previous;

        if (typeof stop === 'function') {
            stop();
        }
    }

    job.settle(false);
    (hooks.onFinish as ((visit: object) => unknown) | undefined)?.({ cancelled: true, interrupted: false, completed: false });

    return path;
}

/**
 * Retira da fila o que ainda não partiu: tudo, ou só o de um dono. Com dono, foi o professor que
 * mandou descartar; sem dono, ninguém pediu — e diz-se o que ficou por guardar.
 */
export function dropWrites(owner?: object): void {
    const doomed = waiting.filter((job) => owner === undefined || job.owner === owner);

    for (const job of doomed) {
        waiting.splice(waiting.indexOf(job), 1);
    }

    const paths = doomed.map(drop);

    if (owner === undefined && doomed.length > 0) {
        droppedListener?.(paths.map((path) => path ?? ''));
    }
}

function release(job: Job, interrupted = false): void {
    if (active !== job) {
        return;
    }

    stopWaitingClock();

    // Interrompida é navegação ou saída a passar: o que esperava não segue atrás dela.
    if (interrupted) {
        dropWrites();
    }

    active = null;
    next();
}

function run(job: Job): void {
    active = job;

    // Depois de um pedido que ficou pendurado, quem sair volta a esperar pelos seguintes.
    if (resolveDrained === null) {
        drained = new Promise<void>((done) => (resolveDrained = done));
    }

    stallTimer = setTimeout(() => {
        // O pedido não se cancela (pode estar a gravar); só deixa de reter quem quer sair.
        stalled = true;
        releaseWaiters();
        stallWaiters.splice(0).forEach((resolve) => resolve());
        stallListener?.();
    }, STALLED_AFTER_MS);
    let accepted = false;
    let announced: Event | null = null;

    const track: Track = <T extends object>(options?: T): T => {
        const hooks = (options ?? {}) as VisitHooks;

        return {
            ...(options ?? {}),
            onSuccess: (...args: never[]) => {
                accepted = true;

                return hooks.onSuccess?.(...args);
            },
            onFinish: (...args: never[]) => {
                try {
                    return hooks.onFinish?.(...args);
                } finally {
                    const visit = args[0] as { interrupted?: boolean; cancelled?: boolean } | undefined;
                    job.settle(accepted);
                    release(job, visit?.interrupted === true || visit?.cancelled === true);
                }
            },
        } as unknown as T;
    };

    const stop = router.on('before', (event) => {
        announced = event as unknown as Event;
    }) as unknown;
    dispatching = !job.adopted;
    adopting = job.adopted;

    try {
        job.send(track);
    } finally {
        dispatching = false;
        adopting = false;

        if (typeof stop === 'function') {
            stop();
        }

        const event = announced as Event | null;

        // Travada antes de partir, ou nenhum pedido chegou a ser feito: não está gravado, e a
        // fila não fica presa.
        if (event === null || event.defaultPrevented) {
            job.settle(false);
            release(job);
        }
    }
}

/** Põe uma escrita na fila; resolve `true` só quando o servidor a aceitou. */
export function queueWrite(
    send: (track: Track) => void,
    { adopted = false, owner, key }: { adopted?: boolean; owner?: object; key?: string } = {},
): Promise<boolean> {
    return new Promise((resolve) => {
        if (key !== undefined) {
            pendingKeys.set(key, (pendingKeys.get(key) ?? 0) + 1);
        }

        let settled = false;
        const settle = (saved: boolean): void => {
            if (!settled && key !== undefined) {
                pendingKeys.set(key, (pendingKeys.get(key) ?? 1) - 1);
            }

            settled = true;
            resolve(saved);
        };

        if (drained === null) {
            drained = new Promise<void>((done) => (resolveDrained = done));
        }

        waiting.push({ send, settle, adopted, owner });
        next();
    });
}

/** Só para os testes: a fila é do módulo e tem de recomeçar vazia. */
export function resetTeacherWritesForTests(): void {
    waiting.length = 0;
    stopWaitingClock();
    active = null;
    dispatching = false;
    adopting = false;
    stallWaiters = [];
    pendingKeys.clear();
    releaseWaiters();
}

type OrderedRouter = {
    visit: (href: never, options?: never) => unknown;
};

type OrderedOptions = {
    method?: string;
    async?: boolean;
    only?: string[];
    except?: string[];
    onStart?: (visit: unknown) => unknown;
    onFinish?: (...args: unknown[]) => unknown;
};

function pathOf(href: unknown): string {
    const url = typeof href === 'object' && href !== null && 'url' in href ? (href as { url: unknown }).url : href;

    return new URL(String(url), window.location.origin).pathname;
}

/**
 * NENHUMA ESCRITA FORA DA FILA CORTA UMA DA FILA.
 *
 * `router.post/put/patch/delete` passam todos por `router.visit`. Com uma escrita a caminho, a
 * seguinte (um botão de outro componente) entra na MESMA fila — uma de cada vez, com as suas
 * opções — e `onStart` avisa já quem a pediu, para o botão não aceitar um segundo toque.
 * Uma saída (terminar sessão, mudar de organização) só espera, e volta a ser interrogada pela
 * guarda. Instala-se uma vez, no arranque (`app.ts`).
 */
export function installWriteOrdering(router: object): void {
    const target = router as OrderedRouter;
    const visit = target.visit.bind(target) as (href: unknown, options?: unknown) => unknown;

    target.visit = ((href: unknown, options?: OrderedOptions) => {
        const writes = (options?.method ?? 'get') !== 'get' && options?.async !== true;
        const partial = (options?.only?.length ?? 0) > 0 || (options?.except?.length ?? 0) > 0;

        // Recarregar um bocado desta página não sai dela: passa à frente, sem cortar o que grava.
        if (!writes && partial && isQueueBusy() && pathOf(href) === window.location.pathname) {
            return visit(href, { ...options, async: true });
        }

        if (dispatching || !writes || !isQueueBusy()) {
            return visit(href, options);
        }

        if (EXIT_WRITES.includes(pathOf(href))) {
            // Com a fila pendurada não há por que esperar: sai já, e a guarda pergunta.
            const flight = pendingWrites();

            if (flight === null) {
                return visit(href, options);
            }

            void flight.then(() => target.visit(href as never, options as never));

            return undefined;
        }

        let finished = false;
        options?.onStart?.(options);

        void queueWrite((track) =>
            visit(
                href,
                track({
                    ...options,
                    onFinish: (...args: unknown[]) => {
                        finished = true;

                        return options?.onFinish?.(...args);
                    },
                }),
            ),
            { adopted: true },
        ).then(() => {
            // Travada antes de partir: quem a pediu não fica à espera para sempre.
            if (!finished) {
                options?.onFinish?.();
            }
        });

        return undefined;
    }) as OrderedRouter['visit'];
}
