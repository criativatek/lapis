/** O estado do acesso experimental a uma área, calculado no servidor (ExperimentalAreaRequestState). */
export type ExperimentalAreaState = {
    key: string;
    name: string;
    requestUrl: string;
    conditionsUrl: string;
    /** Se a página das condições abre para esta pessoa (área aberta, ou já as aceitou). */
    conditionsAvailable: boolean;
    areaUrl: string;
    /** active | available | institution | unavailable | ended (ExperimentalAreaActivation). */
    status: 'active' | 'available' | 'institution' | 'unavailable' | 'ended';
    canRequest: boolean;
    /** Há um pedido pendente, mas as condições mudaram depois dele: falta aceitar a versão atual. */
    needsNewAcceptance: boolean;
    /** Já tem a área por outra via (concessão manual, exceção ou plano). */
    otherAccess: boolean;
    /** Último dia da experimentação na configuração, «dd/mm/aaaa»; `null` sem data configurada. */
    until: string | null;
    /** Com a área ativa: até quando vai a concessão, «dd/mm/aaaa». */
    accessUntil: string | null;
    request: {
        status: 'pending' | 'approved' | 'declined' | 'cancelled';
        statusLabel: string;
        createdAt: string;
        decidedAt: string | null;
    } | null;
};

/**
 * A frase que explica ao professor em que ponto está o acesso. Uma só fonte para o ecrã do pedido,
 * o ecrã de área indisponível e Configurações › Plano, para não dizerem coisas diferentes.
 */
export function experimentalAreaStatusMessage(
    state: ExperimentalAreaState,
): string | null {
    if (state.status === 'active') {
        return state.accessUntil
            ? `A área está disponível até ${state.accessUntil}.`
            : 'A área está disponível.';
    }

    if (state.request?.status === 'pending' && state.needsNewAcceptance) {
        return 'As condições mudaram desde o seu pedido. Leia a versão atual e confirme para o pedido seguir.';
    }

    if (state.request?.status === 'pending') {
        return `Pedido enviado em ${state.request.createdAt}. Está a aguardar resposta; a resposta aparece aqui, sem precisar de fazer mais nada.`;
    }

    if (state.otherAccess) {
        return state.canRequest && state.until
            ? `Já tem acesso a esta área. Se pedir a experimentação, o acesso fica garantido até ${state.until}.`
            : 'Já tem acesso a esta área.';
    }

    if (state.status === 'institution') {
        return 'Numa conta institucional, o acesso a esta área é decidido pela administração da instituição.';
    }

    if (state.status === 'ended') {
        return 'A experimentação terminou. O que registou não foi apagado: pode consultá-lo e exportá-lo.';
    }

    if (state.request?.status === 'declined') {
        return state.canRequest
            ? `O pedido de ${state.request.createdAt} não foi aprovado. Pode voltar a pedir; se precisar de esclarecimentos, fale connosco.`
            : `O pedido de ${state.request.createdAt} não foi aprovado. Se precisar de esclarecimentos, fale connosco.`;
    }

    if (state.request?.status === 'cancelled') {
        return `O pedido de ${state.request.createdAt} foi anulado.${state.canRequest ? ' Pode voltar a pedir.' : ''}`;
    }

    if (state.status === 'unavailable') {
        return 'Neste momento, a experimentação desta área não está disponível para esta conta.';
    }

    return null;
}

/** O estado numa palavra ou duas, para a entrada fixa em Configurações › Plano. */
export function experimentalAreaStatusLabel(
    state: ExperimentalAreaState,
): string {
    if (state.status === 'active') {
        return state.accessUntil
            ? `Disponível até ${state.accessUntil}`
            : 'Disponível';
    }

    if (state.request?.status === 'pending') {
        return state.needsNewAcceptance
            ? 'Confirmação das condições necessária'
            : 'Pedido pendente';
    }

    if (state.otherAccess) {
        return 'Já tem acesso';
    }

    if (state.status === 'institution') {
        return 'Decide a administração da instituição';
    }

    if (state.status === 'ended') {
        return 'Experimentação terminada';
    }

    if (state.request?.status === 'declined') {
        return 'Pedido recusado';
    }

    if (state.request?.status === 'cancelled') {
        return 'Pedido anulado';
    }

    return state.canRequest ? 'Pode pedir acesso experimental' : 'Indisponível';
}
