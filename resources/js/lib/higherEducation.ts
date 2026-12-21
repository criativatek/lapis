/**
 * Decimais do ensino superior (experimental). O servidor envia strings com ponto («9.50»);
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
