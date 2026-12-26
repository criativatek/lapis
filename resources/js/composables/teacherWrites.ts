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

export function isDispatching(): boolean {
    return dispatching;
}

/** A promessa que resolve quando não sobrar nenhuma escrita; `null` com a fila parada. */
export function pendingWrites(): Promise<void> | null {
    return drained;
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

    active = null;
    next();
}

function run(job: Job): void {
    active = job;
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
    active = null;
    dispatching = false;
    resolveDrained?.();
    drained = null;
    resolveDrained = null;
}

type OrderedRouter = {
    visit: (href: never, options?: never) => unknown;
};

/**
 * NENHUMA ESCRITA FORA DA FILA CORTA UMA DA FILA.
 *
 * `router.post/put/patch/delete` passam todos por `router.visit`. Com uma escrita da fila a
 * caminho, a seguinte (um botão de outro componente) espera que ela acabe — e parte com as
 * suas opções, `onSuccess` e `onFinish` incluídos. Instala-se uma vez, no arranque (`app.ts`).
 */
export function installWriteOrdering(router: object): void {
    const target = router as OrderedRouter;
    const visit = target.visit.bind(target) as (href: unknown, options?: unknown) => unknown;

    target.visit = ((href: unknown, options?: { method?: string; async?: boolean }) => {
        const writes = (options?.method ?? 'get') !== 'get' && options?.async !== true;
        const flight = dispatching || !writes ? null : drained;

        if (flight === null) {
            return visit(href, options);
        }

        void flight.then(() => target.visit(href as never, options as never));

        return undefined;
    }) as OrderedRouter['visit'];
}
