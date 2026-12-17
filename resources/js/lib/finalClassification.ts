/**
 * AS PALAVRAS DA ÚLTIMA UNIDADE DO ANO, que o browser escreve em três ecrãs
 * (Resultados, Classificações e Pauta) e que têm de dizer o mesmo nos três.
 *
 * NÃO HÁ CÁLCULO AQUI. A proposta da última unidade nasce da avaliação contínua
 * do ano (`FormalProposalBasis`, no servidor); isto só diz, por palavras, o que
 * o professor está a ver. O servidor é quem sabe qual é a última unidade — a
 * página recebe `isFinalUnit` e não a deduz.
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

/** O cabeçalho da coluna da proposta. */
export function proposalHeading(isFinalUnit: boolean): string {
    return isFinalUnit ? CALCULATED_PROPOSAL : 'Proposta';
}
