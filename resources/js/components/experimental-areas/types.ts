/** O estado do acesso experimental a uma área, calculado no servidor (ExperimentalAreaRequestState). */
export type ExperimentalAreaState = {
    key: string;
    name: string;
    /**
     * Como se adere: `request` (o professor pede e a plataforma decide) ou `self_service` (o próprio
     * professor ativa, aceitando as condições); `off` com a área desligada.
     */
    activation: 'off' | 'request' | 'self_service';
    requestUrl: string;
    conditionsUrl: string;
    /** Se a página das condições abre para esta pessoa (área aberta, ou já as aceitou). */
    conditionsAvailable: boolean;
    areaUrl: string;
    /** active | available | institution | unavailable | ended (ExperimentalAreaActivation). */
    status: 'active' | 'available' | 'institution' | 'unavailable' | 'ended';
    /**
     * Uma restrição da administração impede a adesão até ser levantada (conta suspensa ou a encerrar,
     * área bloqueada, concessão revogada ou um pedido recusado): diz-se que contacte o suporte, sem
     * dizer o motivo. Nunca se ultrapassa ativando.
     */
    restricted: boolean;
    /**
     * Se a área aceita adesões agora (`open`: pedir em `request`, ativar em `self_service`), se estão
     * fechadas (`closed`: desligada, sem data ou sem a versão legal que a descreve em vigor) ou se a
     * experimentação terminou pela data (`ended`). Só abre com o modo, a data de fim E a data legal.
     */
    requestWindow: 'open' | 'closed' | 'ended';
    /** Com `ended`: o último dia da experimentação, em DD/MM/AAAA («31/08/2027»). */
    endedOn: string | null;
    /** Pode aderir agora: pedir (`request`) ou ativar (`self_service`). */
    canRequest: boolean;
    /** Há um pedido pendente feito por esta pessoa: pode retirá-lo (confirmação simples). */
    canWithdraw: boolean;
    /**
     * Há um pedido pendente, as condições mudaram depois dele e os pedidos estão abertos: falta
     * aceitar a versão atual. Com os pedidos fechados é sempre `false`.
     */
    needsNewAcceptance: boolean;
    /** Já tem a área por outra via (concessão manual, exceção ou plano). */
    otherAccess: boolean;
    /**
     * Último dia da experimentação, «dd/mm/aaaa», só para o formulário devolver a data que teve à
     * vista; `null` sem data em vigor. Para mostrar usa-se `untilLabel`.
     */
    until: string | null;
    /** O mesmo dia, para mostrar, em DD/MM/AAAA («31/08/2027»). */
    untilLabel: string | null;
    /**
     * Os pedidos estão abertos e o fim está a menos de ENDS_SOON_DAYS dias: um pedido feito agora
     * pode não ser decidido antes do fim. Não promete nenhum prazo de resposta.
     */
    endsSoon: boolean;
    /** Com a área ativa: até quando vai a concessão, em DD/MM/AAAA. */
    accessUntil: string | null;
    request: {
        status: 'pending' | 'approved' | 'declined' | 'cancelled' | 'withdrawn';
        statusLabel: string;
        /** Em DD/MM/AAAA («05/01/2027»). */
        createdAt: string;
        decidedAt: string | null;
    } | null;
};

/**
 * A resposta a um pedido já fechado (recusado, encerrado sem decisão ou retirado pelo próprio), numa
 * frase. É a resposta que o ecrã prometeu: diz-se SEMPRE que exista, seja qual for o resto do estado
 * (acesso por outra via, experimentação terminada, pedidos fechados). «Pode voltar a pedir» só quando
 * se pode mesmo (`canRequest`).
 */
function requestResponse(state: ExperimentalAreaState): string | null {
    const request = state.request;
    // Em ativação pelo próprio já não se pede: diz-se que pode ativar.
    const selfService = state.canRequest && state.activation === 'self_service';

    if (request?.status === 'declined') {
        if (selfService) {
            return `O pedido de ${request.createdAt} não foi aprovado. Agora pode ativar a área, aceitando as condições; se precisar de esclarecimentos, fale connosco.`;
        }

        return state.canRequest
            ? `O pedido de ${request.createdAt} não foi aprovado. Pode voltar a pedir; se precisar de esclarecimentos, fale connosco.`
            : `O pedido de ${request.createdAt} não foi aprovado. Se precisar de esclarecimentos, fale connosco.`;
    }

    if (request?.status === 'cancelled') {
        return `O pedido de ${request.createdAt} foi encerrado sem decisão.${selfService ? ' Agora pode ativar a área, aceitando as condições.' : state.canRequest ? ' Pode voltar a pedir.' : ''}`;
    }

    if (request?.status === 'withdrawn') {
        return `Retirou o pedido de ${request.createdAt}.${selfService ? ' Agora pode ativar a área, aceitando as condições.' : state.canRequest ? ' Pode voltar a pedir quando quiser.' : ''}`;
    }

    return null;
}

/** A resposta a um pedido já fechado, numa palavra ou duas (Configurações › Plano). */
function requestResponseLabel(state: ExperimentalAreaState): string | null {
    switch (state.request?.status) {
        case 'declined':
            return 'Pedido recusado';
        case 'cancelled':
            return 'Pedido encerrado sem decisão';
        case 'withdrawn':
            return 'Pedido retirado';
        default:
            return null;
    }
}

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

    // Um só estado «fechado»: diz-se que fechou e nunca se pede uma ação que já não é possível.
    if (state.requestWindow !== 'open') {
        return closedMessage(state);
    }

    // Uma restrição da administração: nada a ativar nem a pedir, só a quem recorrer.
    if (state.restricted) {
        return restrictedMessage(state);
    }

    // Ativação pelo próprio com um pedido ainda pendente: não precisa de esperar.
    if (
        state.request?.status === 'pending' &&
        state.activation === 'self_service'
    ) {
        return state.canRequest
            ? `Já não precisa de esperar pela resposta ao pedido de ${state.request.createdAt}: pode ativar a área agora, aceitando as condições.`
            : `Pedido enviado em ${state.request.createdAt}.`;
    }

    if (state.request?.status === 'pending' && state.needsNewAcceptance) {
        return 'As condições mudaram desde o seu pedido. Leia a versão atual e confirme para o pedido seguir.';
    }

    if (state.request?.status === 'pending') {
        return `Pedido enviado em ${state.request.createdAt}. Está a aguardar resposta, sem precisar de fazer mais nada. Não é enviado e-mail: a resposta aparece no ecrã do pedido e em Configurações › Plano.`;
    }

    // A resposta vem antes do acesso por outra via: com as duas, dizem-se as duas.
    const response = requestResponse(state);

    if (response) {
        return state.otherAccess
            ? `${response} Continua a ter acesso a esta área por outra via.`
            : response;
    }

    if (state.otherAccess) {
        if (state.canRequest && state.untilLabel) {
            return state.activation === 'self_service'
                ? `Já tem acesso a esta área. Se ativar a experimentação, o acesso fica garantido até ${state.untilLabel}.`
                : `Já tem acesso a esta área. Se pedir a experimentação, o acesso fica garantido até ${state.untilLabel}.`;
        }

        return 'Já tem acesso a esta área.';
    }

    if (state.status === 'institution') {
        return 'Numa conta institucional, o acesso a esta área é decidido pela administração da instituição.';
    }

    if (state.status === 'unavailable') {
        return 'Neste momento, a experimentação desta área não está disponível para esta conta.';
    }

    return null;
}

/**
 * A frase de uma restrição da administração (`restricted`), a mesma no ecrã do pedido, no ecrã de
 * área indisponível e em Configurações › Plano. Com um pedido recusado, diz-se primeiro a resposta.
 */
export function restrictedMessage(state: ExperimentalAreaState): string {
    const restricted =
        state.activation === 'self_service'
            ? 'A ativação desta área não está disponível para esta conta. Se pensa que é um engano, contacte o suporte.'
            : 'O acesso a esta área não está disponível para esta conta. Se pensa que é um engano, contacte o suporte.';
    const parts =
        state.request?.status === 'declined'
            ? [
                  `O pedido de ${state.request.createdAt} não foi aprovado.`,
                  restricted,
              ]
            : [restricted];

    if (state.otherAccess) {
        parts.push('Continua a ter acesso a esta área por outra via.');
    }

    return parts.join(' ');
}

/** Os pedidos fecharam ou a experimentação terminou: o que isso quer dizer para esta conta. */
function closedMessage(state: ExperimentalAreaState): string {
    const opening =
        state.requestWindow === 'ended'
            ? state.endedOn
                ? `A experimentação terminou em ${state.endedOn}.`
                : 'A experimentação terminou.'
            : 'Os pedidos de acesso estão fechados.';

    const parts = [opening];

    if (state.status === 'ended') {
        parts.push(
            'O que registou não foi apagado: pode consultá-lo e exportá-lo.',
        );
    }

    if (state.request?.status === 'pending') {
        parts.push(
            state.requestWindow === 'ended'
                ? `O pedido de ${state.request.createdAt} já não pode ser aprovado; não precisa de fazer nada.`
                : `O pedido de ${state.request.createdAt} continua registado; se for decidido, a resposta aparece no ecrã do pedido e em Configurações › Plano.`,
        );

        return parts.join(' ');
    }

    // A resposta a um pedido diz-se sempre, também com os pedidos fechados, depois do fim ou com o
    // acesso por outra via — é a resposta que o ecrã prometeu. «Pode voltar a pedir» só com os
    // pedidos abertos, por isso aqui não se diz.
    const response = requestResponse(state);

    if (response) {
        parts.push(response);
    }

    if (state.status !== 'ended' && state.otherAccess) {
        parts.push('Continua a ter acesso a esta área por outra via.');
    } else if (!response && state.status === 'institution') {
        parts.push(
            'Numa conta institucional, o acesso a esta área é decidido pela administração da instituição.',
        );
    }

    return parts.join(' ');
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

    // A mesma ordem da frase (experimentalAreaStatusMessage): o pedido pendente vem antes do
    // acesso por outra via, para o rótulo e o botão («Confirmar as condições atuais») dizerem o mesmo.
    if (state.request?.status === 'pending') {
        if (state.requestWindow === 'ended') {
            return 'A experimentação terminou';
        }

        if (state.requestWindow === 'closed') {
            return 'Pedido pendente · pedidos fechados';
        }

        if (state.activation === 'self_service' && state.canRequest) {
            return 'Pedido pendente · pode ativar já';
        }

        return state.needsNewAcceptance
            ? 'Confirmação das condições necessária'
            : 'Pedido pendente';
    }

    const response = requestResponseLabel(state);

    if (state.requestWindow !== 'open') {
        const closing =
            state.requestWindow === 'ended'
                ? 'a experimentação terminou'
                : 'pedidos fechados';

        // A resposta a um pedido mantém-se à vista, com o fecho ao lado.
        if (response) {
            return `${response} · ${closing}`;
        }

        if (state.otherAccess && state.status !== 'ended') {
            return 'Já tem acesso';
        }

        return state.requestWindow === 'ended'
            ? 'A experimentação terminou'
            : 'Pedidos de acesso fechados';
    }

    // A resposta vem antes do acesso por outra via, como na frase.
    if (response) {
        return state.otherAccess ? `${response} · já tem acesso` : response;
    }

    if (state.otherAccess) {
        return 'Já tem acesso';
    }

    if (state.status === 'institution') {
        return 'Decide a administração da instituição';
    }

    if (state.canRequest) {
        return state.activation === 'self_service'
            ? 'Pode ativar o acesso experimental'
            : 'Pode pedir acesso experimental';
    }

    return 'Indisponível';
}

/**
 * O botão de adesão, o mesmo em todos os ecrãs: «Ativar o acesso experimental» em ativação pelo
 * próprio; no pedido, «Confirmar as condições atuais» (condições mudadas desde o pedido), «Pedir
 * novamente» (depois de uma resposta) ou «Pedir acesso experimental».
 */
export function experimentalAreaJoinLabel(
    state: ExperimentalAreaState,
): string {
    if (state.activation === 'self_service') {
        return 'Ativar o acesso experimental';
    }

    if (state.needsNewAcceptance) {
        return 'Confirmar as condições atuais';
    }

    return state.request?.status === 'declined' ||
        state.request?.status === 'cancelled' ||
        state.request?.status === 'withdrawn'
        ? 'Pedir novamente'
        : 'Pedir acesso experimental';
}

/**
 * A ação da entrada fixa em Configurações › Plano: o que se pode fazer a seguir, num botão.
 * Leva sempre ao ecrã do pedido, exceto com a área disponível, que se abre diretamente.
 */
export function experimentalAreaAction(state: ExperimentalAreaState): {
    label: string;
    href: string;
} {
    if (state.status === 'active') {
        return { label: 'Abrir a área', href: state.areaUrl };
    }

    if (state.canRequest) {
        return {
            label: experimentalAreaJoinLabel(state),
            href: state.requestUrl,
        };
    }

    return {
        label: state.request ? 'Ver o pedido' : 'Ver os detalhes',
        href: state.requestUrl,
    };
}
