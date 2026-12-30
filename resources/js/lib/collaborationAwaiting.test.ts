import { describe, expect, it } from 'vitest';
import { collaborationAwaiting } from './collaborationAwaiting';

describe('collaborationAwaiting', () => {
    it('sem nada à espera, nada diz e a entrada leva à página habitual', () => {
        expect(collaborationAwaiting(0, 0)).toEqual({
            count: 0,
            label: null,
            href: null,
        });
    });

    it('só pedidos: «pedido», e a página habitual', () => {
        expect(collaborationAwaiting(1, 0)).toEqual({
            count: 1,
            label: '1 pedido à espera de ação sua',
            href: null,
        });
        expect(collaborationAwaiting(3, 0).label).toBe(
            '3 pedidos à espera de ação sua',
        );
    });

    it('só partilhas: «partilha», e leva aos convites de Materiais', () => {
        expect(collaborationAwaiting(0, 1)).toEqual({
            count: 1,
            label: '1 partilha à espera de resposta',
            href: '/colaboracao/materiais?separador=convites',
        });
        expect(collaborationAwaiting(0, 2).label).toBe(
            '2 partilhas à espera de resposta',
        );
    });

    it('das duas: «itens», e a página habitual', () => {
        expect(collaborationAwaiting(1, 2)).toEqual({
            count: 3,
            label: '3 itens à espera',
            href: null,
        });
    });
});
