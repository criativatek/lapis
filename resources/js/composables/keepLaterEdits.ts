/**
 * O QUE SE ESCREVE DURANTE A GRAVAÇÃO CONTINUA POR GUARDAR.
 *
 * Depois de uma gravação aceite, o `useForm` do Inertia dá os valores ATUAIS por gravados —
 * incluindo o que se escreveu depois de o pedido partir, que o servidor nunca viu. Aqui o ponto
 * de partida passa a ser o que foi ENVIADO; o que a própria página mudar no seu `onSuccess`
 * (a versão nova, um campo que ela limpa) conta como gravado.
 */
type FormLike = {
    data?: () => Record<string, unknown>;
    defaults?: (values: Record<string, unknown>) => unknown;
    submit?: (...args: never[]) => unknown;
};

type Options = { onSuccess?: (...args: unknown[]) => unknown };

const wrapped = new WeakSet<object>();

/** Cópia de dados de formulário; o que não for lista nem objeto simples (um ficheiro) fica tal e qual. */
export function copy<T>(value: T): T {
    if (Array.isArray(value)) {
        return value.map((item) => copy(item)) as T;
    }

    if (
        value !== null &&
        typeof value === 'object' &&
        [Object.prototype, null].includes(Object.getPrototypeOf(value))
    ) {
        return Object.fromEntries(
            Object.entries(value).map(([key, item]) => [key, copy(item)]),
        ) as T;
    }

    return value;
}

function same(a: unknown, b: unknown): boolean {
    return JSON.stringify(a) === JSON.stringify(b);
}

export function keepLaterEdits(form: object): void {
    const target = form as FormLike;

    if (wrapped.has(form) || typeof target.submit !== 'function') {
        return;
    }

    wrapped.add(form);
    const original = target.submit.bind(target) as (
        ...args: unknown[]
    ) => unknown;

    target.submit = ((...args: unknown[]) => {
        // `submit(method, url, options)` ou `submit({ method, url }, options)`.
        const position = typeof args[0] === 'string' ? 2 : 1;
        const options = (args[position] ?? {}) as Options;

        if (target.data === undefined || target.defaults === undefined) {
            return original(...args);
        }

        const sent = copy(target.data());

        args[position] = {
            ...options,
            onSuccess: async (...received: unknown[]) => {
                const before = copy(target.data!());
                const edited = !same(before, sent);
                const result = await options.onSuccess?.(...received);

                if (edited) {
                    const after = target.data!();
                    const baseline: Record<string, unknown> = copy(sent);

                    for (const key of Object.keys(after)) {
                        if (!same(after[key], before[key])) {
                            baseline[key] = copy(after[key]);
                        }
                    }

                    target.defaults!(baseline);
                }

                return result;
            },
        };

        return original(...args);
    }) as FormLike['submit'];
}
