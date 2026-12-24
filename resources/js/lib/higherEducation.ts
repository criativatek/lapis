/**
 * Decimais do Ensino Superior. O servidor envia strings com ponto («9.50»);
 * a docente lê e escreve com vírgula («9,50»). Nunca se faz aritmética aqui: só apresentação.
 */

/** «9.50» → «9,50»; vazio/null → «—». */
export function formatDecimal(value: string | null | undefined): string {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return value.replace('.', ',');
}

/** Para pôr numa caixa de texto: «9.50» → «9,50»; vazio/null → ''. */
export function toInputText(value: string | null | undefined): string {
    return value === null || value === undefined ? '' : value.replace('.', ',');
}

const DECIMAL_PATTERN = /^(?:\d+(?:[.,]\d+)?|[.,]\d+)$/;

/** Texto aceite com vírgula ou ponto. */
export function isValidDecimal(text: string): boolean {
    return DECIMAL_PATTERN.test(text.trim());
}

/** O texto da caixa pronto a enviar (com ponto); vazio → null. Valores inválidos seguem tal e qual para o servidor recusar. */
export function toWire(text: string): string | null {
    const trimmed = text.trim();

    return trimmed === '' ? null : trimmed.replace(',', '.');
}

export const STATUS_LABELS: Record<string, string> = {
    recorded: 'Registada',
    absent: 'Falta',
    alternative: 'Realização alternativa autorizada',
};

export const SEASON_LABELS: Record<string, string> = {
    normal: 'Época normal',
    appeal: 'Recurso',
    special: 'Especial',
};

export const EXAM_STATUS_LABELS: Record<string, string> = {
    recorded: 'Realizado',
    absent: 'Faltou',
};

const AT_MOST_TWO_DECIMALS = /^(?:\d+(?:[.,]\d{1,2})?|[.,]\d{1,2})$/;

/** Mais de duas casas decimais nunca se gravam: o servidor recusa em vez de arredondar. */
export function hasAtMostTwoDecimals(text: string): boolean {
    return AT_MOST_TWO_DECIMALS.test(text.trim());
}

/** O mesmo valor escrito de outra forma («14,5», «14.50») é o mesmo valor. Vazio só é igual a vazio. */
export function sameDecimal(
    left: string | null | undefined,
    right: string | null | undefined,
): boolean {
    const normalize = (value: string | null | undefined): string | null => {
        if (value === null || value === undefined || value.trim() === '') {
            return null;
        }

        const [whole, fraction = ''] = value
            .trim()
            .replace(',', '.')
            .split('.');
        const integer = whole.replace(/^0+(?=\d)/, '') || '0';
        const decimals = fraction.replace(/0+$/, '');

        return decimals === '' ? integer : `${integer}.${decimals}`;
    };

    return normalize(left) === normalize(right);
}

const CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

/** Identifica um envio: se o mesmo envio chegar duas vezes, o servidor só o aplica uma. */
export function newOperationId(now: number = Date.now()): string {
    let time = '';
    let remaining = now;

    for (let index = 0; index < 10; index++) {
        time = CROCKFORD[remaining % 32] + time;
        remaining = Math.floor(remaining / 32);
    }

    const random = new Uint8Array(16);
    crypto.getRandomValues(random);

    return time + Array.from(random, (byte) => CROCKFORD[byte % 32]).join('');
}
