import { describe, expect, it } from 'vitest';
import { conditionsLinkFor } from './useHigherEducationConditionsLink';

describe('conditionsLinkFor', () => {
    it('sem a autenticação de dois fatores, leva a Configurações › Segurança', () => {
        expect(conditionsLinkFor({ twoFactorRequired: true })).toEqual({
            label: 'Ativar a autenticação de dois fatores',
            href: '/settings/security',
        });
    });

    it('numa sessão de suporte técnico não aponta para a Segurança, que é recusada', () => {
        expect(conditionsLinkFor({ twoFactorRequired: true }, true)).toBeNull();
        // As condições continuam a poder ler-se.
        expect(
            conditionsLinkFor({ twoFactorRequired: false }, true)?.href,
        ).toBe('/superior/condicoes');
    });

    it('senão, e sem a faixa do superior, leva às condições', () => {
        expect(conditionsLinkFor({ twoFactorRequired: false })?.href).toBe(
            '/superior/condicoes',
        );
        expect(conditionsLinkFor(null)).toEqual({
            label: 'Ver condições',
            href: '/superior/condicoes',
        });
    });
});
