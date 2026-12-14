/**
 * «GRUPO · DESIGNAÇÃO · REFERÊNCIA» — a leitura única de uma medida, escolhida ou já
 * registada (contributo 3, 2026-12-13).
 *
 * Nada aqui é jurídico: os grupos, os rótulos, os artigos e as alíneas chegam do
 * servidor (`MeasureReferences`, `MeasureCatalogue`), na redação da data de cada
 * registo. Este módulo só os junta numa linha e procura neles — por descrição ou
 * pela referência que um professor lê num relatório técnico-pedagógico
 * («art. 10.º, n.º 4, al. b)», «10», «art. 28», «al. c»).
 */

/** Uma medida ou adaptação JÁ REGISTADA, tal como `MeasureReferences` a lê. */
export type MeasureReference = {
    kind: 'measure' | 'adaptation' | 'type' | string;
    group: string;
    group_label: string;
    label: string;
    level_label: string | null;
    reference: string | null;
    wording: string | null;
};

/** As partes de uma referência, sem enfeites: «10», «4», «b». */
export type ReferenceParts = {
    article: string;
    number: string | null;
    subparagraph: string | null;
    short_citation?: string;
};

/**
 * A linha de texto: «Medidas seletivas — artigo 9.º · Apoio tutorial · art. 9.º, n.º 2, al. e)».
 * Sem o grupo quando quem mostra já o tem por cabeçalho.
 */
export function formatMeasureReference(row: Pick<MeasureReference, 'group_label' | 'label' | 'reference'>, withGroup = true): string {
    return [withGroup ? row.group_label : null, row.label, row.reference].filter((part): part is string => !!part).join(' · ');
}

export function fold(value: string): string {
    return value
        .toLocaleLowerCase('pt-PT')
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '');
}

/** O que uma pesquisa pede: partes de uma referência e palavras soltas. */
export type ReferenceQuery = {
    article: string | null;
    number: string | null;
    subparagraph: string | null;
    words: string[];
};

/**
 * Lê uma pesquisa como um professor a escreve. «art. 28», «artigo 28.º», «28.º» ou só
 * «10» pedem um artigo; «n.º 4» um número; «al. c», «alínea c)» ou «c)» uma alínea.
 * O resto são palavras, procuradas no nome, na designação e na descrição.
 */
export function parseReferenceQuery(query: string): ReferenceQuery {
    let rest = ` ${fold(query)} `;
    let article: string | null = null;
    let number: string | null = null;
    let subparagraph: string | null = null;

    const take = (pattern: RegExp): string | null => {
        const match = rest.match(pattern);

        if (!match) {
            return null;
        }

        rest = rest.replace(match[0], ' ');

        return match[1];
    };

    article = take(/\bart(?:igo|\.)?\s*(\d+)\s*\.?\s*[ºo°]?/);
    number = take(/\bn\s*\.?\s*[ºo°]?\s*\.?\s*(\d+)/);
    subparagraph = take(/\bal(?:inea|\.)?\s*([a-z])\s*\)?(?=[\s,.;]|$)/) ?? take(/(?:^|\s)([a-z])\)/);
    article ??= take(/(?:^|\s)(\d+)\s*\.?\s*[ºo°](?=[\s,.;]|$)/);

    const words = rest
        .split(/[\s,;]+/)
        .map((word) => word.replace(/^[.)]+|[.)]+$/g, ''))
        .filter((word) => word !== '');

    // Um número solto, sem mais nada que o diga, é um artigo: «10».
    if (article === null) {
        const bare = words.findIndex((word) => /^\d+$/.test(word));

        if (bare !== -1) {
            article = words[bare];
            words.splice(bare, 1);
        }
    }

    return { article, number, subparagraph, words };
}

export function hasReferenceParts(query: ReferenceQuery): boolean {
    return query.article !== null || query.number !== null || query.subparagraph !== null;
}

/** Se uma das referências de uma opção satisfaz todas as partes pedidas. */
export function referencesMatch(references: ReferenceParts[], query: ReferenceQuery): boolean {
    if (!hasReferenceParts(query)) {
        return true;
    }

    return references.some(
        (reference) =>
            (query.article === null || reference.article === query.article) &&
            (query.number === null || reference.number === query.number) &&
            (query.subparagraph === null || (reference.subparagraph ?? '').toLowerCase() === query.subparagraph),
    );
}

/** As palavras pedidas estão todas no texto da opção (sem acentos nem maiúsculas). */
export function wordsMatch(haystack: string, query: ReferenceQuery): boolean {
    const folded = fold(haystack);

    return query.words.every((word) => folded.includes(word) || folded.includes(withoutNumber(word)));
}

/**
 * A parte da palavra que o singular e o plural têm em comum: a lei escreve «adaptações
 * curriculares» e o professor procura «adaptação curricular». Só em palavras compridas, para
 * uma abreviatura não passar a encontrar tudo.
 */
function withoutNumber(word: string): string {
    return word.length < 6 ? word : word.replace(/(?<=c)(?:ao|oes)$|(?:l|is)$|(?<=r)es$|s$/, '');
}

/** A ordem legal de duas referências: número, depois alínea. Sem referência, no fim. */
export function compareReferences(left: ReferenceParts | undefined, right: ReferenceParts | undefined): number {
    if (!left || !right) {
        return (left ? 0 : 1) - (right ? 0 : 1);
    }

    const article = Number(left.article) - Number(right.article);

    if (article !== 0) {
        return article;
    }

    const number = Number(left.number ?? 0) - Number(right.number ?? 0);

    if (number !== 0) {
        return number;
    }

    return (left.subparagraph ?? '').localeCompare(right.subparagraph ?? '');
}
