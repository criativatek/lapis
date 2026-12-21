/**
 * AS PALAVRAS DA ÚLTIMA UNIDADE DO ANO, que o browser escreve em três ecrãs
 * (Resultados, Classificações e Pauta) e que têm de dizer o mesmo nos três.
 *
 * NÃO HÁ CÁLCULO AQUI. A proposta da última unidade nasce da avaliação contínua
 * do ano (`FormalProposalBasis`, no servidor); isto só diz, por palavras, o que
 * o professor está a ver. O servidor é quem sabe qual é a última unidade — a
 * página recebe `isFinalUnit` e não a deduz.
 *
 * A PROPOSTA NASCE DA AVALIAÇÃO CONTÍNUA EM QUALQUER UNIDADE COM PELO MENOS UMA
 * ANTERIOR (decisão de 2026-12-21), não só na última. O servidor di-lo em
 * `proposalFromContinuous`; `isFinalUnit` continua a querer dizer «fecha o ano»
 * e é o que governa a «classificação final».
 *
 * DUAS COISAS, DOIS NOMES. A proposta que o Lapispro calcula e a classificação
 * que o professor atribui no fim do ano deixaram de partilhar uma palavra:
 * «proposta calculada» é do Lapispro, «classificação final» é do professor.
 */

/** O que o professor atribui no fim do ano letivo (a última unidade). */
export const FINAL_CLASSIFICATION = 'Classificação final';

/** O que o Lapispro calcula — nunca preenche a classificação final sozinho. */
export const CALCULATED_PROPOSAL = 'Proposta calculada';

/** O artigo do Centro de Ajuda que explica o caminho até à classificação final. */
export const CONTINUITY_HELP_ARTICLE = 'assessment.continuity';

/** O cabeçalho da coluna da decisão: «Classificação final» na última unidade, o da escala nas outras. */
export function decisionHeading(isFinalUnit: boolean, scaleLabel: string): string {
    return isFinalUnit ? FINAL_CLASSIFICATION : scaleLabel;
}

/** O cabeçalho da coluna da proposta: «calculada» sempre que nasce da avaliação contínua. */
export function proposalHeading(fromContinuous: boolean): string {
    return fromContinuous ? CALCULATED_PROPOSAL : 'Proposta';
}

/** «até ao 2.º Período» — o fim da frase que diz até onde vai a avaliação contínua. */
export function continuousUpTo(periodLabel?: string | null): string {
    return periodLabel ? `até ao ${periodLabel}` : 'até este período';
}

/**
 * PORQUE É QUE UMA PROPOSTA GUARDADA ESTÁ DESATUALIZADA, dito por palavras.
 *
 * Numa unidade intermédia a proposta passou a nascer da avaliação contínua até
 * essa unidade: uma proposta guardada antes disso pode já não coincidir sem
 * nenhuma pontuação ter mudado. Na unidade final e na primeira, a razão é só
 * a de sempre.
 */
export function staleProposalReason(isFinalUnit: boolean, fromContinuous: boolean): string {
    return fromContinuous && !isFinalUnit
        ? 'A proposta passou a resultar da avaliação contínua até este período, ou as pontuações mudaram desde que foi gerada.'
        : 'As pontuações mudaram desde que a proposta foi gerada.';
}
