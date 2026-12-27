import { reactive } from 'vue';

/**
 * O QUE SE ESCREVE DURANTE A GRAVAÇÃO CONTINUA POR GUARDAR.
 *
 * Depois de uma gravação aceite, o `useForm` do Inertia dá os valores ATUAIS por gravados —
 * incluindo o que se escreveu depois de o pedido partir, que o servidor nunca viu. Aqui guarda-se
 * à parte o que foi ENVIADO (mais o que a própria página mudar no seu `onSuccess`) e, enquanto o
 * formulário diferir disso, há alterações por guardar (`hasLaterEdits`).
 *
 * NUNCA se mexe nos valores por omissão do formulário: é deles que o `reset()` se serve, e o
 * texto enviado de um registo reaparecia num formulário que entretanto já era de outro.
 */
type FormLike = {
    data?: () => Record<string, unknown>;
    defaults?: (...args: unknown[]) => unknown;
    reset?: (...args: unknown[]) => unknown;
    submit?: (...args: never[]) => unknown;
};

type Options = {
    onSuccess?: (...args: unknown[]) => unknown;
    onFinish?: (...args: unknown[]) => unknown;
};

const wrapped = new WeakSet<object>();
/** O que o servidor já tem, quando o formulário difere disso depois de uma gravação. */
const baselines = reactive(new WeakMap<object, Record<string, unknown>>());
/** O que vai a caminho. */
const sending = new WeakMap<object, Record<string, unknown>>();

/** Cópia de dados de formulário; o que não for lista nem objeto simples (um ficheiro) fica tal e qual. */
export function copy<T>(value: T): T {
    if (Array.isArray(value)) {
        return value.map((item) => copy(item)) as T;
    }

    if (value !== null && typeof value === 'object' && [Object.prototype, null].includes(Object.getPrototypeOf(value))) {
        return Object.fromEntries(Object.entries(value).map(([key, item]) => [key, copy(item)])) as T;
    }

    return value;
}

function same(a: unknown, b: unknown): boolean {
    return JSON.stringify(a) === JSON.stringify(b);
}

/** Escreveu-se depois de enviar e isso ainda não está gravado. */
export function hasLaterEdits(form: object): boolean {
    const baseline = baselines.get(form);

    return baseline !== undefined && !same((form as FormLike).data?.(), baseline);
}

/** Há um envio a caminho e o formulário já tem outra coisa. */
export function editedSinceSend(form: object): boolean {
    const sent = sending.get(form);

    return sent !== undefined && !same((form as FormLike).data?.(), sent);
}

export function keepLaterEdits(form: object): void {
    const target = form as FormLike;

    if (wrapped.has(form) || typeof target.submit !== 'function') {
        return;
    }

    wrapped.add(form);
    const original = target.submit.bind(target) as (...args: unknown[]) => unknown;

    // A página repôs o formulário: o que estava por comparar deixou de fazer sentido.
    for (const method of ['reset', 'defaults'] as const) {
        const inner = target[method]?.bind(target);

        if (inner !== undefined) {
            target[method] = (...args: unknown[]) => {
                baselines.delete(form);

                return inner(...args);
            };
        }
    }

    target.submit = ((...args: unknown[]) => {
        // `submit(method, url, options)` ou `submit({ method, url }, options)`.
        const position = typeof args[0] === 'string' ? 2 : 1;
        const options = (args[position] ?? {}) as Options;

        if (target.data === undefined) {
            return original(...args);
        }

        const sent = copy(target.data());
        const previous = sending.get(form);
        sending.set(form, sent);

        args[position] = {
            ...options,
            onSuccess: async (...received: unknown[]) => {
                const before = copy(target.data!());
                baselines.delete(form);
                const result = await options.onSuccess?.(...received);

                if (!same(before, sent)) {
                    const after = target.data!();
                    const baseline: Record<string, unknown> = copy(sent);

                    for (const key of Object.keys(after)) {
                        if (!same(after[key], before[key])) {
                            baseline[key] = copy(after[key]);
                        }
                    }

                    baselines.set(form, baseline);
                }

                return result;
            },
            onFinish: (...received: unknown[]) => {
                sending.delete(form);

                return options.onFinish?.(...received);
            },
        };

        const result = original(...args);

        // O envio foi recusado (já há um à espera): o que vai a caminho continua a ser o anterior.
        if (result === false && previous !== undefined) {
            sending.set(form, previous);
        }

        return result;
    }) as FormLike['submit'];
}
