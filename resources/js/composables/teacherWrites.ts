import { router } from '@inertiajs/vue3';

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

type Job = { send: (track: Track) => void; settle: (saved: boolean) => void };

const waiting: Job[] = [];
let active: Job | null = null;
let dispatching = false;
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

export function isDispatching(): boolean {
    return dispatching;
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

    stalled = false;
}

function next(): void {
    if (active !== null) {
        return;
    }

    const job = waiting.shift();

    if (job === undefined) {
        const done = resolveDrained;
        drained = null;
        resolveDrained = null;
        done?.();

        return;
    }

    run(job);
}

function release(job: Job): void {
    if (active !== job) {
        return;
    }

    stopWaitingClock();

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
        resolveDrained?.();
        resolveDrained = null;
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
                    job.settle(accepted);
                    release(job);
                }
            },
        } as unknown as T;
    };

    const stop = router.on('before', (event) => {
        announced = event as unknown as Event;
    }) as unknown;
    dispatching = true;

    try {
        job.send(track);
    } finally {
        dispatching = false;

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
export function queueWrite(send: (track: Track) => void): Promise<boolean> {
    return new Promise((settle) => {
        if (drained === null) {
            drained = new Promise<void>((done) => (resolveDrained = done));
        }

        waiting.push({ send, settle });
        next();
    });
}

/** Só para os testes: a fila é do módulo e tem de recomeçar vazia. */
export function resetTeacherWritesForTests(): void {
    waiting.length = 0;
    stopWaitingClock();
    active = null;
    dispatching = false;
    resolveDrained?.();
    drained = null;
    resolveDrained = null;
}

type OrderedRouter = {
    visit: (href: never, options?: never) => unknown;
};

type OrderedOptions = {
    method?: string;
    async?: boolean;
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

        if (dispatching || !writes || drained === null) {
            return visit(href, options);
        }

        if (EXIT_WRITES.includes(pathOf(href))) {
            void drained.then(() => target.visit(href as never, options as never));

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
        ).then(() => {
            // Travada antes de partir: quem a pediu não fica à espera para sempre.
            if (!finished) {
                options?.onFinish?.();
            }
        });

        return undefined;
    }) as OrderedRouter['visit'];
}
