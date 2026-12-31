import { describe, expect, it } from 'vitest';
import type { ExperimentalAreaState } from './types';
import {
    experimentalAreaAction,
    experimentalAreaJoinLabel,
    experimentalAreaStatusLabel,
    experimentalAreaStatusMessage,
} from './types';

// Dados fictícios.
function state(
    overrides: Partial<ExperimentalAreaState> = {},
): ExperimentalAreaState {
    return {
        key: 'accompaniment',
        name: 'Educação Especial e Inclusão',
        activation: 'request',
        requestUrl: '/areas-experimentais/educacao-especial',
        conditionsUrl: '/condicoes-educacao-especial',
        conditionsAvailable: true,
        areaUrl: '/acompanhamento',
        status: 'unavailable',
        restricted: false,
        requestWindow: 'open',
        endedOn: null,
        canRequest: false,
        canWithdraw: false,
        needsNewAcceptance: false,
        otherAccess: false,
        until: '30/06/2027',
        untilLabel: '30/06/2027',
        endsSoon: false,
        accessUntil: null,
        request: null,
        ...overrides,
    };
}

function decided(status: 'declined' | 'cancelled' | 'withdrawn') {
    return {
        status,
        statusLabel: {
            declined: 'Recusado',
            cancelled: 'Encerrado sem decisão',
            withdrawn: 'Retirado pelo professor',
        }[status],
        createdAt: '15/10/2026',
        decidedAt: '16/10/2026',
    };
}

const closed = { requestWindow: 'closed' as const };
const ended = {
    requestWindow: 'ended' as const,
    endedOn: '30/06/2027',
    until: null,
    untilLabel: null,
};

describe('a resposta a um pedido vê-se com os pedidos fechados ou depois do fim', () => {
    it.each([
        [
            'fechados',
            closed,
            'Os pedidos de acesso estão fechados.',
            'pedidos fechados',
        ],
        [
            'terminada',
            ended,
            'A experimentação terminou em 30/06/2027.',
            'a experimentação terminou',
        ],
    ])('recusado, com a experimentação %s', (_, window, opening, closing) => {
        const area = state({ ...window, request: decided('declined') });

        expect(experimentalAreaStatusMessage(area)).toBe(
            `${opening} O pedido de 15/10/2026 não foi aprovado. Se precisar de esclarecimentos, fale connosco.`,
        );
        expect(experimentalAreaStatusLabel(area)).toBe(
            `Pedido recusado · ${closing}`,
        );
        expect(experimentalAreaStatusMessage(area)).not.toContain(
            'voltar a pedir',
        );
    });

    it.each([
        [
            'fechados',
            closed,
            'Os pedidos de acesso estão fechados.',
            'pedidos fechados',
        ],
        [
            'terminada',
            ended,
            'A experimentação terminou em 30/06/2027.',
            'a experimentação terminou',
        ],
    ])(
        'encerrado sem decisão, com a experimentação %s',
        (_, window, opening, closing) => {
            const area = state({ ...window, request: decided('cancelled') });

            expect(experimentalAreaStatusMessage(area)).toBe(
                `${opening} O pedido de 15/10/2026 foi encerrado sem decisão.`,
            );
            expect(experimentalAreaStatusLabel(area)).toBe(
                `Pedido encerrado sem decisão · ${closing}`,
            );
            expect(experimentalAreaStatusMessage(area)).not.toContain(
                'voltar a pedir',
            );
        },
    );

    it('com os pedidos abertos, recusado diz que pode voltar a pedir', () => {
        const area = state({
            canRequest: true,
            status: 'available',
            request: decided('declined'),
        });

        expect(experimentalAreaStatusMessage(area)).toContain(
            'Pode voltar a pedir',
        );
        expect(experimentalAreaStatusLabel(area)).toBe('Pedido recusado');
    });
});

describe('rótulo e botão coerentes com acesso por outra via', () => {
    it('um pendente que precisa de nova aceitação diz o mesmo no rótulo e no botão', () => {
        const area = state({
            status: 'available',
            otherAccess: true,
            canRequest: true,
            needsNewAcceptance: true,
            request: {
                status: 'pending',
                statusLabel: 'Pendente',
                createdAt: '15/10/2026',
                decidedAt: null,
            },
        });

        expect(experimentalAreaStatusLabel(area)).toBe(
            'Confirmação das condições necessária',
        );
        expect(experimentalAreaAction(area).label).toBe(
            'Confirmar as condições atuais',
        );
        expect(experimentalAreaStatusMessage(area)).toContain(
            'As condições mudaram desde o seu pedido',
        );
    });
});

describe('um pedido retirado pelo próprio professor', () => {
    it('com os pedidos abertos, diz que pode voltar a pedir', () => {
        const area = state({
            status: 'available',
            canRequest: true,
            request: decided('withdrawn'),
        });

        expect(experimentalAreaStatusMessage(area)).toBe(
            'Retirou o pedido de 15/10/2026. Pode voltar a pedir quando quiser.',
        );
        expect(experimentalAreaStatusLabel(area)).toBe('Pedido retirado');
        expect(experimentalAreaAction(area).label).toBe('Pedir novamente');
    });

    it('com os pedidos fechados, diz só que o retirou', () => {
        const area = state({ ...closed, request: decided('withdrawn') });

        expect(experimentalAreaStatusMessage(area)).toBe(
            'Os pedidos de acesso estão fechados. Retirou o pedido de 15/10/2026.',
        );
        expect(experimentalAreaStatusLabel(area)).toBe(
            'Pedido retirado · pedidos fechados',
        );
    });
});

describe('a resposta a um pedido nunca se perde (combinações raras)', () => {
    it('recusado com acesso por outra via: diz as duas coisas', () => {
        const area = state({
            status: 'available',
            otherAccess: true,
            canRequest: true,
            request: decided('declined'),
        });

        expect(experimentalAreaStatusMessage(area)).toBe(
            'O pedido de 15/10/2026 não foi aprovado. Pode voltar a pedir; se precisar de esclarecimentos, fale connosco. Continua a ter acesso a esta área por outra via.',
        );
        expect(experimentalAreaStatusLabel(area)).toBe(
            'Pedido recusado · já tem acesso',
        );
    });

    it('recusado com acesso por outra via e os pedidos fechados: diz as duas coisas', () => {
        const area = state({
            ...closed,
            otherAccess: true,
            request: decided('declined'),
        });

        expect(experimentalAreaStatusMessage(area)).toBe(
            'Os pedidos de acesso estão fechados. O pedido de 15/10/2026 não foi aprovado. Se precisar de esclarecimentos, fale connosco. Continua a ter acesso a esta área por outra via.',
        );
        expect(experimentalAreaStatusLabel(area)).toBe(
            'Pedido recusado · pedidos fechados',
        );
    });

    it.each([
        [
            'recusado',
            decided('declined'),
            'O pedido de 15/10/2026 não foi aprovado. Se precisar de esclarecimentos, fale connosco.',
            'Pedido recusado · a experimentação terminou',
        ],
        [
            'encerrado sem decisão',
            decided('cancelled'),
            'O pedido de 15/10/2026 foi encerrado sem decisão.',
            'Pedido encerrado sem decisão · a experimentação terminou',
        ],
        [
            'pendente',
            {
                ...decided('declined'),
                status: 'pending' as const,
                decidedAt: null,
            },
            'O pedido de 15/10/2026 já não pode ser aprovado; não precisa de fazer nada.',
            'A experimentação terminou',
        ],
    ])(
        'com a concessão terminada (`ended`) e um pedido %s, a resposta continua à vista',
        (_, request, response, label) => {
            const area = state({ ...ended, status: 'ended', request });

            expect(experimentalAreaStatusMessage(area)).toBe(
                `A experimentação terminou em 30/06/2027. O que registou não foi apagado: pode consultá-lo e exportá-lo. ${response}`,
            );
            expect(experimentalAreaStatusLabel(area)).toBe(label);
        },
    );

    it('com a concessão terminada e o último pedido aprovado, diz só que terminou', () => {
        const area = state({
            ...ended,
            status: 'ended',
            request: { ...decided('declined'), status: 'approved' as const },
        });

        expect(experimentalAreaStatusMessage(area)).toBe(
            'A experimentação terminou em 30/06/2027. O que registou não foi apagado: pode consultá-lo e exportá-lo.',
        );
    });

    describe('em ativação pelo próprio (`self_service`)', () => {
        const selfService = { activation: 'self_service' as const };

        it('convida a ativar, no rótulo e no botão', () => {
            const area = state({
                ...selfService,
                status: 'available',
                canRequest: true,
            });

            expect(experimentalAreaStatusLabel(area)).toBe(
                'Pode ativar o acesso experimental',
            );
            expect(experimentalAreaAction(area).label).toBe(
                'Ativar o acesso experimental',
            );
            expect(experimentalAreaJoinLabel(area)).toBe(
                'Ativar o acesso experimental',
            );
        });

        it('com um pedido ainda pendente, diz que já não precisa de esperar', () => {
            const area = state({
                ...selfService,
                status: 'available',
                canRequest: true,
                canWithdraw: true,
                request: {
                    ...decided('declined'),
                    status: 'pending',
                    decidedAt: null,
                },
            });

            expect(experimentalAreaStatusMessage(area)).toBe(
                'Já não precisa de esperar pela resposta ao pedido de 15/10/2026: pode ativar a área agora, aceitando as condições.',
            );
            expect(experimentalAreaStatusLabel(area)).toBe(
                'Pedido pendente · pode ativar já',
            );
            expect(experimentalAreaAction(area).label).toBe(
                'Ativar o acesso experimental',
            );
        });

        it('depois de uma recusa, diz a resposta e que agora pode ativar', () => {
            const area = state({
                ...selfService,
                status: 'available',
                canRequest: true,
                request: decided('declined'),
            });

            expect(experimentalAreaStatusMessage(area)).toBe(
                'O pedido de 15/10/2026 não foi aprovado. Agora pode ativar a área, aceitando as condições; se precisar de esclarecimentos, fale connosco.',
            );
        });
    });
});

describe('restrição da administração (restricted)', () => {
    it('com a ativação pelo próprio, diz que contacte o suporte, depois da resposta ao pedido', () => {
        const area = state({
            activation: 'self_service',
            restricted: true,
            request: decided('declined'),
        });

        expect(experimentalAreaStatusMessage(area)).toBe(
            'O pedido de 15/10/2026 não foi aprovado. A ativação desta área não está disponível para esta conta. Se pensa que é um engano, contacte o suporte.',
        );
        expect(experimentalAreaStatusLabel(area)).toBe('Pedido recusado');
        expect(experimentalAreaAction(area).label).toBe('Ver o pedido');
    });

    it('sem pedido (revogada, bloqueada, suspensa), não diz o motivo', () => {
        const area = state({ activation: 'self_service', restricted: true });

        expect(experimentalAreaStatusMessage(area)).toBe(
            'A ativação desta área não está disponível para esta conta. Se pensa que é um engano, contacte o suporte.',
        );
        expect(experimentalAreaStatusLabel(area)).toBe('Indisponível');
    });

    it('com os pedidos fechados, a frase do fecho vem primeiro', () => {
        const area = state({
            activation: 'self_service',
            restricted: true,
            requestWindow: 'closed',
        });

        expect(experimentalAreaStatusMessage(area)).toBe(
            'Os pedidos de acesso estão fechados.',
        );
    });
});
