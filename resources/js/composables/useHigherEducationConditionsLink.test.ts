import { describe, expect, it } from 'vitest';
import { conditionsLinkFor } from './useHigherEducationConditionsLink';

describe('conditionsLinkFor', () => {
    it('sem a autenticação em dois passos, leva a Configurações › Segurança', () => {
        expect(conditionsLinkFor({ twoFactorRequired: true })).toEqual({
            label: 'Ativar a autenticação em dois passos',
            href: '/settings/security',
        });
    });

    it('senão, e sem a faixa do superior, leva às condições', () => {
        expect(conditionsLinkFor({ twoFactorRequired: false }).href).toBe(
            '/superior/condicoes',
        );
        expect(conditionsLinkFor(null)).toEqual({
            label: 'Ver condições',
            href: '/superior/condicoes',
        });
    });
});
