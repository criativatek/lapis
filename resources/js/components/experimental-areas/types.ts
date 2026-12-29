/** O estado do acesso experimental a uma área, calculado no servidor (ExperimentalAreaRequestState). */
export type ExperimentalAreaState = {
    key: string;
    name: string;
    requestUrl: string;
    conditionsUrl: string;
    areaUrl: string;
    /** active | available | institution | unavailable | ended (ExperimentalAreaActivation). */
    status: 'active' | 'available' | 'institution' | 'unavailable' | 'ended';
    canRequest: boolean;
    /** Há um pedido pendente, mas as condições mudaram depois dele: falta aceitar a versão atual. */
    needsNewAcceptance: boolean;
    /** Último dia da experimentação, «dd/mm/aaaa»; `null` sem data configurada. */
    until: string | null;
    request: {
        status: 'pending' | 'approved' | 'declined' | 'cancelled';
        statusLabel: string;
        createdAt: string;
        decidedAt: string | null;
    } | null;
};

/**
 * A frase que explica ao professor em que ponto está o acesso. Uma só fonte para o ecrã do pedido e
 * para o ecrã de área indisponível, para não dizerem coisas diferentes.
 */
export function experimentalAreaStatusMessage(
    state: ExperimentalAreaState,
): string | null {
    const until = state.until ? ` até ${state.until}` : '';

    if (state.status === 'active') {
        return `A área está disponível${until}.`;
    }

    if (state.request?.status === 'pending' && state.needsNewAcceptance) {
        return 'As condições mudaram desde o seu pedido. Leia a versão atual e confirme para o pedido seguir.';
    }

    if (state.request?.status === 'pending') {
        return `Pedido enviado em ${state.request.createdAt}. Está a aguardar resposta; a resposta aparece aqui, sem precisar de fazer mais nada.`;
    }

    if (state.status === 'institution') {
        return 'Numa conta institucional, o acesso a esta área é decidido pela administração da instituição.';
    }

    if (state.status === 'ended') {
        return 'A experimentação terminou. O que registou não foi apagado: pode consultá-lo e exportá-lo.';
    }

    if (state.request?.status === 'declined') {
        return `O pedido de ${state.request.createdAt} não foi aprovado.${state.canRequest ? ' Pode voltar a pedir.' : ''}`;
    }

    if (state.request?.status === 'cancelled') {
        return `O pedido de ${state.request.createdAt} foi anulado.${state.canRequest ? ' Pode voltar a pedir.' : ''}`;
    }

    if (state.status === 'unavailable') {
        return 'Neste momento, a experimentação desta área não está disponível para esta conta.';
    }

    return null;
}
