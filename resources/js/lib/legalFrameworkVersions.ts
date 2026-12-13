/**
 * Versões do enquadramento legal, do lado do formulário.
 *
 * O servidor envia TODAS as versões que podem aplicar-se (cada uma com a sua
 * janela de datas e as suas listas) e o formulário escolhe a que cobre a data
 * de início escrita. Aqui não há lei nenhuma: compara-se uma data com uma
 * janela que o servidor escreveu, e diz-se o que deixou de existir quando a
 * data muda de uma versão para outra. O servidor volta a decidir tudo isto e
 * não confia no que o cliente mostrou.
 */

export type FrameworkMeasure = { value: string; label: string; short_citation?: string | null };

/** `group_label`: o grupo como o enquadramento o nomeia («Medidas seletivas — artigo 9.º»). */
export type FrameworkLevel = { value: string; label: string; group_label?: string; measures: FrameworkMeasure[] };

export type FrameworkVersion = {
    code: string;
    title: string;
    legal_reference: string;
    /** «DL 54/2018, na redação do DL 208/2026». */
    wording: string;
    status: string;
    /** `YYYY-MM-DD`, inclusive; null = sem limite desse lado. */
    valid_from: string | null;
    valid_until: string | null;
    supportMeasureLevels: FrameworkLevel[];
    evaluationAdaptations: { value: string; label: string; group?: string; group_label?: string; short_citation?: string | null; shortcut?: number | null }[];
};

/**
 * A versão que cobre uma data, ou null quando nenhuma cobre (antes de 2018, ou
 * uma jurisdição sem enquadramento). Ambos os limites são inclusivos, como no
 * servidor, e a comparação é por dia de calendário (`YYYY-MM-DD` ordena-se como
 * texto).
 */
export function frameworkForDate<T extends Pick<FrameworkVersion, 'valid_from' | 'valid_until'>>(versions: T[], date: string): T | null {
    const day = date.slice(0, 10);

    return (
        versions.find((version) => (version.valid_from === null || day >= version.valid_from) && (version.valid_until === null || day <= version.valid_until)) ??
        null
    );
}

/** Todos os códigos de medida que uma versão oferece. */
export function measureCodesOf(version: Pick<FrameworkVersion, 'supportMeasureLevels'> | null): Set<string> {
    return new Set((version?.supportMeasureLevels ?? []).flatMap((level) => level.measures.map((measure) => measure.value)));
}

export type BoundaryReconciliation = {
    /** Os pares que a nova versão ainda oferece. */
    kept: { level: string | null; code: string }[];
    /** Os códigos retirados, porque não existem na nova versão. */
    removedCodes: string[];
    /** O código do seletor, ou null se deixou de existir. */
    pendingCode: string | null;
    /** A adaptação ao processo de avaliação, ou null se deixou de existir. */
    adaptation: string | null;
};

/**
 * O que sobrevive a uma mudança de data de uma versão para outra. Nada que a
 * nova versão não ofereça fica escolhido: um formulário que mantivesse uma
 * medida que só existe na redação anterior enviaria ao servidor um pedido que
 * ele recusaria — e o professor veria o erro sem perceber de onde veio.
 */
export function reconcileAcrossVersions(
    next: FrameworkVersion | null,
    pairs: { level: string | null; code: string }[],
    pendingCode: string | null,
    adaptation: string | null,
): BoundaryReconciliation {
    if (next === null) {
        return { kept: pairs, removedCodes: [], pendingCode, adaptation };
    }

    const offered = measureCodesOf(next);
    const adaptations = new Set(next.evaluationAdaptations.map((candidate) => candidate.value));

    return {
        kept: pairs.filter((pair) => offered.has(pair.code)),
        removedCodes: pairs.filter((pair) => !offered.has(pair.code)).map((pair) => pair.code),
        pendingCode: pendingCode !== null && offered.has(pendingCode) ? pendingCode : null,
        adaptation: adaptation !== null && adaptations.has(adaptation) ? adaptation : null,
    };
}

/** O texto que diz, em português, o que a mudança de versão fez. */
export function boundaryNotice(next: FrameworkVersion, removedLabels: string[]): string {
    const base = `A data de início pertence ao regime «${next.wording}»: as medidas oferecidas são as dessa redação.`;

    if (removedLabels.length === 0) {
        return base;
    }

    const names = removedLabels.map((label) => `«${label}»`).join(', ');

    return `${base} ${removedLabels.length === 1 ? 'Foi retirada a medida' : 'Foram retiradas as medidas'} ${names}, que não existe${removedLabels.length === 1 ? '' : 'm'} nessa redação.`;
}
