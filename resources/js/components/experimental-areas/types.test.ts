import { describe, expect, it } from 'vitest';
import type { ExperimentalAreaState } from './types';
import {
    experimentalAreaAction,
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
        requestUrl: '/areas-experimentais/educacao-especial',
        conditionsUrl: '/condicoes-educacao-especial',
        conditionsAvailable: true,
        areaUrl: '/acompanhamento',
        status: 'unavailable',
        requestWindow: 'open',
        endedOn: null,
        canRequest: false,
        needsNewAcceptance: false,
        otherAccess: false,
        until: '30/06/2027',
        untilLabel: '30 de junho de 2027',
        endsSoon: false,
        accessUntil: null,
        request: null,
        ...overrides,
    };
}

function decided(status: 'declined' | 'cancelled') {
    return {
        status,
        statusLabel:
            status === 'declined' ? 'Recusado' : 'Encerrado sem decisão',
        createdAt: '15 de outubro de 2026',
        decidedAt: '16 de outubro de 2026',
    };
}

const closed = { requestWindow: 'closed' as const };
const ended = {
    requestWindow: 'ended' as const,
    endedOn: '30 de junho de 2027',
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
            'A experimentação terminou em 30 de junho de 2027.',
            'a experimentação terminou',
        ],
    ])('recusado, com a experimentação %s', (_, window, opening, closing) => {
        const area = state({ ...window, request: decided('declined') });

        expect(experimentalAreaStatusMessage(area)).toBe(
            `${opening} O pedido de 15 de outubro de 2026 não foi aprovado. Se precisar de esclarecimentos, fale connosco.`,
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
            'A experimentação terminou em 30 de junho de 2027.',
            'a experimentação terminou',
        ],
    ])(
        'encerrado sem decisão, com a experimentação %s',
        (_, window, opening, closing) => {
            const area = state({ ...window, request: decided('cancelled') });

            expect(experimentalAreaStatusMessage(area)).toBe(
                `${opening} O pedido de 15 de outubro de 2026 foi encerrado sem decisão.`,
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
                createdAt: '15 de outubro de 2026',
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
