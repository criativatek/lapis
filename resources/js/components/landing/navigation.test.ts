import { describe, expect, it } from 'vitest';
import { FEATURE_NAV, LANDING_NAV, RESOURCE_NAV } from './navigation';

describe('public navigation', () => {
    it('uses the five specified primary destinations', () => {
        expect(LANDING_NAV).toEqual([
            { label: 'Funcionalidades', href: '/funcionalidades' },
            {
                label: 'Inclusão',
                href: '/funcionalidades/educacao-especial-e-inclusao',
                ariaLabel: 'Educação Especial e Inclusão',
            },
            { label: 'Planos', href: '/planos' },
            { label: 'Recursos', href: '/recursos' },
            { label: 'Segurança', href: '/seguranca' },
        ]);
    });

    it('links the footer to the index and all eight feature pages', () => {
        expect(FEATURE_NAV).toHaveLength(9);
        expect(FEATURE_NAV[0]).toEqual({
            label: 'Todas as funcionalidades',
            href: '/funcionalidades',
        });
    });

    it('links the footer to the resources index, all three guides and the school presentation', () => {
        expect(RESOURCE_NAV).toHaveLength(5);
        expect(RESOURCE_NAV[0]).toEqual({
            label: 'Todos os guias',
            href: '/recursos',
        });
        expect(RESOURCE_NAV.at(-1)).toEqual({
            label: 'Apresentar à minha escola',
            href: '/recursos/apresentar-a-minha-escola',
        });
    });
});
