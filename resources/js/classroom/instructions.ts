/**
 * Instruções projetadas: NUNCA se omite texto.
 *
 *  1. Uma linha longa parte-se antes de paginar, por fronteiras de frase (ou,
 *     na falta delas, de palavra), em segmentos de ≈ 180–220 caracteres. A
 *     continuação começa com «… » e, numa lista numerada, só o primeiro
 *     segmento leva o número.
 *  2. Se não couberem todos no ecrã, dividem-se em páginas («Instruções 1 de
 *     2 · continua») com o MESMO número de segmentos por página em todas — o
 *     maior que cabe em todas —, para que mudar de página nunca salte texto.
 *  3. Só se um segmento, sozinho numa página, ainda não couber, a letra reduz
 *     um pouco — no máximo até 80 % do tamanho base, nunca mais.
 */

export const MAX_LINES_PER_PAGE = 7;
export const SEGMENT_TARGET = 180;
export const SEGMENT_MAX = 220;
export const FONT_SCALES = [1, 0.95, 0.9, 0.85, 0.8] as const;
export const CONTINUATION = '… ';

export type InstructionListKind = 'numbered' | 'bullet' | 'single';

export type InstructionItem = {
    text: string;
    /** Número da linha original, só no primeiro segmento de uma lista numerada. */
    number: number | null;
    /** Segmento que continua a linha anterior (sem marcador). */
    continuation: boolean;
};

export type InstructionLayout = {
    kind: InstructionListKind;
    items: InstructionItem[];
};

const NUMBERED = /^\d+[.)]\s/;
const BULLET = /^[-•]\s?/;

export function instructionLines(text: string | null | undefined): string[] {
    return String(text ?? '')
        .split('\n')
        .map((line) => line.trim())
        .filter(Boolean);
}

/**
 * Parte um texto longo em segmentos de no máximo `max` caracteres, de
 * preferência no fim de uma frase depois de `target`, senão num espaço; só
 * uma «palavra» maior do que `max` é cortada a meio. Nenhum carácter que não
 * seja espaço se perde.
 */
export function splitLongText(
    text: string,
    target = SEGMENT_TARGET,
    max = SEGMENT_MAX,
): string[] {
    const segments: string[] = [];
    let rest = text.trim();

    while (rest.length > max) {
        const window = rest.slice(0, max + 1);
        let cut = -1;

        for (const match of window.matchAll(/[.!?;:…»)](?=\s)/g)) {
            const end = (match.index ?? 0) + 1;

            if (end >= target * 0.75 && end <= max) {
                cut = end;
            }
        }

        if (cut < 0) {
            const space = window.lastIndexOf(' ');

            cut = space >= target / 3 ? space : max;
        }

        segments.push(rest.slice(0, cut).trim());
        rest = rest.slice(cut).trim();
    }

    if (rest) {
        segments.push(rest);
    }

    return segments;
}

export function instructionLayout(
    text: string | null | undefined,
    target = SEGMENT_TARGET,
    max = SEGMENT_MAX,
): InstructionLayout {
    const lines = instructionLines(text);
    const kind: InstructionListKind =
        lines.length > 1 && lines.every((line) => NUMBERED.test(line))
            ? 'numbered'
            : lines.length > 1
              ? 'bullet'
              : 'single';
    const items: InstructionItem[] = [];

    lines.forEach((line, index) => {
        const content =
            kind === 'numbered'
                ? line.replace(NUMBERED, '')
                : kind === 'bullet'
                  ? line.replace(BULLET, '')
                  : line;

        splitLongText(content, target, max).forEach((segment, position) => {
            items.push({
                text: position === 0 ? segment : `${CONTINUATION}${segment}`,
                number:
                    kind === 'numbered' && position === 0 ? index + 1 : null,
                continuation: position > 0,
            });
        });
    });

    return { kind, items };
}

export function pageCount(itemCount: number, perPage: number): number {
    if (itemCount <= 0) {
        return 1;
    }

    return Math.ceil(itemCount / Math.max(1, perPage));
}

export function pageItems<T>(items: T[], perPage: number, page: number): T[] {
    const size = Math.max(1, perPage);
    const bounded = Math.max(
        0,
        Math.min(pageCount(items.length, size) - 1, page),
    );

    return items.slice(bounded * size, (bounded + 1) * size);
}

const escapeHtml = (text: string) =>
    text.replace(
        /[&<>"']/g,
        (character) =>
            ({
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#39;',
            })[character] as string,
    );

/** O HTML de uma página. O texto é sempre escapado. */
export function instructionsHtml(
    layout: InstructionLayout,
    perPage: number,
    page: number,
): string {
    if (!layout.items.length) {
        return '';
    }

    const size = Math.max(1, perPage);
    const pages = pageCount(layout.items.length, size);
    const bounded = Math.max(0, Math.min(pages - 1, page));
    const visible = pageItems(layout.items, size, bounded);
    const item = (entry: InstructionItem) => {
        if (entry.continuation) {
            return `<li class="st-instr-cont">${escapeHtml(entry.text)}</li>`;
        }

        return entry.number !== null
            ? `<li value="${entry.number}">${escapeHtml(entry.text)}</li>`
            : `<li>${escapeHtml(entry.text)}</li>`;
    };
    let html: string;

    if (layout.kind === 'numbered') {
        html = `<ol>${visible.map(item).join('')}</ol>`;
    } else if (layout.kind === 'bullet') {
        html = `<ul>${visible.map(item).join('')}</ul>`;
    } else {
        html = visible
            .map(
                (entry) =>
                    `<p class="st-instr-single">${escapeHtml(entry.text)}</p>`,
            )
            .join('');
    }

    if (pages > 1) {
        html += `<div class="st-instr-page">Instruções ${bounded + 1} de ${pages}${
            bounded < pages - 1 ? ' · continua' : ''
        }</div>`;
    }

    return html;
}

function allPagesFit(
    itemCount: number,
    perPage: number,
    fits: (perPage: number, page: number) => boolean,
): boolean {
    for (let page = 0; page * perPage < itemCount; page++) {
        if (!fits(perPage, page)) {
            return false;
        }
    }

    return true;
}

/**
 * O maior número de segmentos por página (até 7) que cabe em TODAS as
 * páginas. `fits(perPage, page)` desenha essa página e diz se coube.
 */
export function largestFittingPageSize(
    itemCount: number,
    fits: (perPage: number, page: number) => boolean,
): number {
    let perPage = Math.min(MAX_LINES_PER_PAGE, Math.max(1, itemCount));

    for (; perPage > 1; perPage--) {
        if (allPagesFit(itemCount, perPage, fits)) {
            break;
        }
    }

    return perPage;
}

/**
 * Tamanho de página e escala da letra. A letra só reduz quando nem um
 * segmento por página cabe — e nunca abaixo de 80 %.
 */
export function fitInstructions(
    itemCount: number,
    fits: (perPage: number, page: number, scale: number) => boolean,
): { perPage: number; scale: number } {
    for (const scale of FONT_SCALES) {
        const atScale = (perPage: number, page: number) =>
            fits(perPage, page, scale);
        const perPage = largestFittingPageSize(itemCount, atScale);

        if (perPage > 1 || allPagesFit(itemCount, 1, atScale)) {
            return { perPage, scale };
        }
    }

    return { perPage: 1, scale: FONT_SCALES[FONT_SCALES.length - 1] };
}
