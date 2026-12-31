/**
 * A BIBLIOTECA PESSOAL DE DESCRITORES (P8.2, D2): consolidadas, dificuldades e orientações que o
 * professor escreve uma vez e escolhe, com um toque, onde escreve a observação de um aluno. Escolher
 * COPIA o texto tal como está na biblioteca: alterar ou arquivar o descritor depois não muda o que
 * já ficou escrito. Nada aqui inventa texto.
 */
export type DescriptorDimensionValue = 'descriptor_consolidated' | 'descriptor_difficulty' | 'descriptor_guidance';

export type DescriptorDimensionOption = { value: DescriptorDimensionValue; label: string };

export type PickerDescriptor = {
    ulid: string;
    dimension: DescriptorDimensionValue;
    text: string;
    /** Do próprio (os outros foram partilhados por colegas da escola). */
    mine: boolean;
};

export type DescriptorPickerPayload = {
    descriptors: PickerDescriptor[];
    /** Há mais do que `per_dimension` num tipo: os restantes encontram-se pela pesquisa (`?q=`). */
    truncated?: boolean;
    per_dimension?: number;
    dimensions: DescriptorDimensionOption[];
    manage_url: string;
};

/** Duas linhas são o mesmo descritor sem distinguir maiúsculas nem a forma Unicode (como o servidor). */
function sameLine(line: string, descriptor: string): boolean {
    return line.trim().normalize('NFC').toLowerCase() === descriptor.trim().normalize('NFC').toLowerCase();
}

/**
 * O texto que fica depois de escolher um descritor: o que já estava, mais o descritor numa linha
 * própria, exatamente como está na biblioteca. Sem prefixos nem frases à volta. Um descritor que já
 * está, tal e qual, numa linha do texto não se repete.
 */
export function withDescriptor(current: string, descriptor: string): string {
    const text = descriptor.trim();

    if (text === '') {
        return current;
    }

    if (current.split('\n').some((line) => sameLine(line, text))) {
        return current;
    }

    const base = current.replace(/\s+$/u, '');

    return base === '' ? text : `${base}\n${text}`;
}

/** Já está escrito, numa linha própria, no texto? (o botão mostra-o como escolhido) */
export function containsDescriptor(current: string, descriptor: string): boolean {
    const text = descriptor.trim();

    return text !== '' && current.split('\n').some((line) => sameLine(line, text));
}

/** Tirar o descritor que se escolheu por engano: só a linha que é exatamente ele. */
export function withoutDescriptor(current: string, descriptor: string): string {
    const text = descriptor.trim();

    return current
        .split('\n')
        .filter((line) => !sameLine(line, text))
        .join('\n')
        .replace(/^\n+|\n+$/gu, '');
}

function xsrfToken(): string {
    return decodeURIComponent(document.cookie.match(/XSRF-TOKEN=([^;]+)/)?.[1] ?? '');
}

/**
 * `confirm`: uma palavra em minúsculas coincide com o nome de um aluno (provavelmente uma palavra
 * comum, como «clara»): o servidor pede confirmação expressa antes de guardar.
 */
export type CreateDescriptorResult = { descriptor: PickerDescriptor } | { error: string } | { confirm: string };

const LAST_DIMENSION_KEY = 'lapis:descriptors:last-dimension';
const DIMENSIONS: DescriptorDimensionValue[] = ['descriptor_consolidated', 'descriptor_difficulty', 'descriptor_guidance'];

/** O último tipo usado neste aparelho (pré-seleção; nunca dados de alunos). */
export function lastDimension(): DescriptorDimensionValue | '' {
    try {
        const value = window.localStorage.getItem(LAST_DIMENSION_KEY);

        return DIMENSIONS.includes(value as DescriptorDimensionValue) ? (value as DescriptorDimensionValue) : '';
    } catch {
        return '';
    }
}

export function rememberDimension(dimension: DescriptorDimensionValue): void {
    try {
        window.localStorage.setItem(LAST_DIMENSION_KEY, dimension);
    } catch {
        // Sem armazenamento local: fica só sem pré-seleção.
    }
}

/** Acrescenta um descritor à biblioteca a partir do seletor (POST JSON). */
export async function createDescriptor(dimension: DescriptorDimensionValue, text: string, confirm = false): Promise<CreateDescriptorResult> {
    try {
        const response = await fetch('/descritores', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: JSON.stringify(confirm ? { dimension, text, confirm: true } : { dimension, text }),
        });

        if (response.status === 201) {
            return (await response.json()) as { descriptor: PickerDescriptor };
        }

        if (response.status === 422) {
            const body = (await response.json()) as { errors?: Record<string, string[]> };

            if (body.errors?.confirm?.[0] && !body.errors.text) {
                return { confirm: body.errors.confirm[0] };
            }

            const first = Object.values(body.errors ?? {})[0]?.[0];

            return { error: first ?? 'Não foi possível guardar o descritor.' };
        }

        if (response.status === 403) {
            return { error: 'Não é possível guardar descritores neste momento.' };
        }

        return { error: 'Não foi possível guardar o descritor. Tente de novo.' };
    } catch {
        return { error: 'Não foi possível guardar o descritor. Verifique a ligação e tente de novo.' };
    }
}
