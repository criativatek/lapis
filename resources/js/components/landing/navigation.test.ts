import { describe, expect, it } from 'vitest';
import { FEATURE_NAV, LANDING_NAV } from './navigation';

describe('public navigation', () => {
    it('uses the four specified primary destinations', () => {
        expect(LANDING_NAV).toEqual([
            { label: 'Funcionalidades', href: '/funcionalidades' },
            {
                label: 'Inclusão',
                href: '/funcionalidades/educacao-especial-e-inclusao',
                ariaLabel: 'Educação Especial e Inclusão',
            },
            { label: 'Planos', href: '/planos' },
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
});
