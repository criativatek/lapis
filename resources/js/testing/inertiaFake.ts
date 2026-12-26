import { reactive, ref } from 'vue';

/**
 * UM INERTIA A FINGIR, PARA OS TESTES DA GUARDA DE ALTERAÇÕES POR GUARDAR.
 *
 * Fiel ao que a guarda usa do `@inertiajs/vue3` 3.x:
 *  - `useForm`: `isDirty` é a comparação com os valores por omissão; `post`/`put`/`patch`
 *    passam TODOS por `submit`; o pedido dispara o evento `before` no mesmo instante, com o
 *    formulário ainda sem `processing`; depois de uma gravação aceite, os valores por omissão
 *    passam a ser os atuais e `isDirty` volta a `false` — DEPOIS do `onSuccess` da página;
 *  - `router.on('before')`: os ouvintes recebem um evento cancelável com a visita;
 *  - `router.visit/get/post/put/patch/delete`: disparam o `before` e, se ninguém o cancelar,
 *    ficam registados em `visits`.
 *
 * O servidor é o teste: `forms.at(-1)?.succeed()` ou `.fail({...})` respondem ao último pedido.
 */
export type FakeVisit = {
    method: string;
    url: string;
    data: unknown;
    options: Record<string, unknown>;
};

type Callback = (...args: never[]) => unknown;

/** Cópia simples de dados de formulário (os objetos reativos do Vue não passam no `structuredClone`). */
function clone<T>(value: T): T {
    return JSON.parse(JSON.stringify(value)) as T;
}

type SubmitOptions = Record<string, Callback | boolean | string[] | undefined>;

export type FakeForm = {
    [key: string]: unknown;
    isDirty: boolean;
    processing: boolean;
    wasSuccessful: boolean;
    hasErrors: boolean;
    errors: Record<string, string>;
    data: () => Record<string, unknown>;
    transform: (
        callback: (data: Record<string, unknown>) => Record<string, unknown>,
    ) => FakeForm;
    reset: (...fields: string[]) => FakeForm;
    clearErrors: () => FakeForm;
    setError: (errors: Record<string, string>) => FakeForm;
    submit: (method: string, url: string, options?: SubmitOptions) => void;
    post: (url: string, options?: SubmitOptions) => void;
    put: (url: string, options?: SubmitOptions) => void;
    patch: (url: string, options?: SubmitOptions) => void;
    delete: (url: string, options?: SubmitOptions) => void;
    /** Os pedidos que este formulário fez. */
    requests: FakeVisit[];
    /** O servidor aceita o último pedido. */
    succeed: () => Promise<void>;
    /** O servidor devolve o último pedido com erros. */
    fail: (errors: Record<string, string>) => void;
};

export function createInertiaFake() {
    const beforeHandlers: Array<(event: CustomEvent) => boolean | void> = [];
    const visits: FakeVisit[] = [];
    const forms: FakeForm[] = [];

    /** Dispara o `before` de uma visita; devolve `true` se ninguém a cancelou. */
    function fireBefore(
        method: string,
        url: string,
        options: Record<string, unknown> = {},
    ): boolean {
        const event = new CustomEvent('inertia:before', {
            cancelable: true,
            detail: {
                visit: {
                    url: new URL(url, window.location.origin),
                    method,
                    data: options.data ?? {},
                    only: (options.only as string[] | undefined) ?? [],
                    except: [],
                    headers: {},
                    replace: options.replace ?? false,
                    preserveScroll: options.preserveScroll ?? false,
                    preserveState: options.preserveState ?? false,
                    prefetch: options.prefetch ?? false,
                },
            },
        });

        for (const handler of [...beforeHandlers]) {
            if (handler(event) === false && !event.defaultPrevented) {
                event.preventDefault();
            }
        }

        return !event.defaultPrevented;
    }

    function visit(
        method: string,
        url: string,
        data: unknown,
        options: Record<string, unknown> = {},
    ): boolean {
        if (!fireBefore(method, url, { ...options, data })) {
            return false;
        }

        visits.push({ method, url, data, options });

        return true;
    }

    const router = {
        on(
            event: string,
            handler: (event: CustomEvent) => boolean | void,
        ): () => void {
            if (event === 'before') {
                beforeHandlers.push(handler);
            }

            return () => {
                const index = beforeHandlers.indexOf(handler);

                if (index !== -1) {
                    beforeHandlers.splice(index, 1);
                }
            };
        },
        visit: (url: string, options: Record<string, unknown> = {}) => {
            const { method = 'get', data = {}, ...rest } = options;

            return visit(String(method), url, data, rest);
        },
        get: (url: string, data: unknown = {}, options: Record<string, unknown> = {}) => visit('get', url, data, options),
        // Como no Inertia: as escritas passam todas por `router.visit`, que se pode envolver.
        post: (url: string, data: unknown = {}, options: Record<string, unknown> = {}) => router.visit(url, { ...options, method: 'post', data }),
        put: (url: string, data: unknown = {}, options: Record<string, unknown> = {}) => router.visit(url, { ...options, method: 'put', data }),
        patch: (url: string, data: unknown = {}, options: Record<string, unknown> = {}) => router.visit(url, { ...options, method: 'patch', data }),
        delete: (url: string, options: Record<string, unknown> = {}) => router.visit(url, { ...options, method: 'delete' }),
        reload: () => true,
    };

    function useForm<T extends Record<string, unknown>>(
        initial: T,
    ): T & FakeForm {
        let defaults = clone(initial);
        let transformer = (
            data: Record<string, unknown>,
        ): Record<string, unknown> => data;
        let pending: SubmitOptions | null = null;
        const keys = Object.keys(initial);
        let defaultsCalled = false;
        // Os valores por omissão não são reativos: isto avisa os `computed` de que mudaram.
        const rebased = ref(0);

        const form: FakeForm = reactive({
            ...clone(initial),
            errors: {} as Record<string, string>,
            processing: false,
            wasSuccessful: false,
            recentlySuccessful: false,
            requests: [] as FakeVisit[],
            get hasErrors(): boolean {
                return Object.keys(form.errors).length > 0;
            },
            get isDirty(): boolean {
                return rebased.value >= 0 && JSON.stringify(form.data()) !== JSON.stringify(defaults);
            },
            defaults(values: Record<string, unknown>) {
                defaultsCalled = true;
                defaults = clone({
                    ...(defaults as Record<string, unknown>),
                    ...values,
                }) as T;

                return form;
            },
            data(): Record<string, unknown> {
                return Object.fromEntries(
                    keys.map((key) => [
                        key,
                        (form as Record<string, unknown>)[key],
                    ]),
                );
            },
            transform(callback: typeof transformer) {
                transformer = callback;

                return form;
            },
            reset(...fields: string[]) {
                const fresh = clone(defaults) as Record<string, unknown>;

                for (const key of fields.length > 0 ? fields : keys) {
                    (form as Record<string, unknown>)[key] = fresh[key];
                }

                return form;
            },
            clearErrors() {
                form.errors = {};

                return form;
            },
            setError(errors: Record<string, string>) {
                form.errors = { ...form.errors, ...errors };

                return form;
            },
            submit(method: string, url: string, options: SubmitOptions = {}) {
                const data = transformer(clone(form.data()));

                form.wasSuccessful = false;

                if (!fireBefore(method, url, { ...options, data })) {
                    return;
                }

                form.processing = true;
                pending = options;
                form.requests.push({ method, url, data, options });
            },
            post: (url: string, options: SubmitOptions = {}) =>
                form.submit('post', url, options),
            put: (url: string, options: SubmitOptions = {}) =>
                form.submit('put', url, options),
            patch: (url: string, options: SubmitOptions = {}) =>
                form.submit('patch', url, options),
            delete: (url: string, options: SubmitOptions = {}) =>
                form.submit('delete', url, options),
            async succeed(): Promise<void> {
                const options = pending ?? {};

                pending = null;
                form.clearErrors();
                form.wasSuccessful = true;
                defaultsCalled = false;
                await (options.onSuccess as (() => unknown) | undefined)?.();

                if (!defaultsCalled) {
                    defaults = clone(form.data()) as T;
                    rebased.value++;
                }

                form.processing = false;
                (options.onFinish as (() => unknown) | undefined)?.();
            },
            fail(errors: Record<string, string>): void {
                const options = pending ?? {};

                pending = null;
                form.clearErrors().setError(errors);
                (
                    options.onError as
                        | ((errors: Record<string, string>) => unknown)
                        | undefined
                )?.(errors);
                form.processing = false;
                (options.onFinish as (() => unknown) | undefined)?.();
            },
        }) as unknown as FakeForm;

        forms.push(form);

        return form as T & FakeForm;
    }

    function reset(): void {
        beforeHandlers.length = 0;
        visits.length = 0;
        forms.length = 0;
    }

    return {
        router,
        useForm,
        fireBefore,
        visits,
        forms,
        beforeHandlers,
        reset,
    };
}

export type InertiaFake = ReturnType<typeof createInertiaFake>;
