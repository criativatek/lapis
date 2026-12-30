import { usePage } from '@inertiajs/vue3';
import type { ComputedRef } from 'vue';
import { computed } from 'vue';

export type ConditionsLink = { label: string; href: string };

/** Sem a autenticação de dois fatores, o que falta é ativá-la: o aviso leva a Configurações › Segurança. */
export const TWO_FACTOR_LINK: ConditionsLink = {
    label: 'Ativar a autenticação de dois fatores',
    href: '/settings/security',
};

export const CONDITIONS_LINK: ConditionsLink = {
    label: 'Ver condições',
    href: '/superior/condicoes',
};

/**
 * Para onde leva um aviso do portão do Ensino Superior: a mesma escolha do servidor
 * (`Conditions::refusalAction`), lida da faixa partilhada `higherExperiment`. Sem ela, as condições.
 * Numa sessão de suporte técnico a Segurança é recusada: sem ligação (`null`), nunca um 403.
 */
export function conditionsLinkFor(
    experiment: { twoFactorRequired?: boolean } | null | undefined,
    supportSession = false,
): ConditionsLink | null {
    if (experiment?.twoFactorRequired === true) {
        return supportSession ? null : TWO_FACTOR_LINK;
    }

    return CONDITIONS_LINK;
}

export function useHigherEducationConditionsLink(): ComputedRef<ConditionsLink | null> {
    const page = usePage();

    return computed(() =>
        conditionsLinkFor(
            page.props?.higherExperiment,
            Boolean(page.props?.impersonating),
        ),
    );
}
