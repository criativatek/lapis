import { usePage } from '@inertiajs/vue3';
import type { ComputedRef } from 'vue';
import { computed } from 'vue';

export type ConditionsLink = { label: string; href: string };

/** Sem a autenticação em dois passos, o que falta é ativá-la: o aviso leva a Configurações › Segurança. */
export const TWO_FACTOR_LINK: ConditionsLink = {
    label: 'Ativar a autenticação em dois passos',
    href: '/settings/security',
};

export const CONDITIONS_LINK: ConditionsLink = {
    label: 'Ver condições',
    href: '/superior/condicoes',
};

/**
 * Para onde leva um aviso do portão do Ensino Superior: a mesma escolha do servidor
 * (`Conditions::refusalAction`), lida da faixa partilhada `higherExperiment`. Sem ela, as condições.
 */
export function conditionsLinkFor(
    experiment: { twoFactorRequired?: boolean } | null | undefined,
): ConditionsLink {
    return experiment?.twoFactorRequired === true
        ? TWO_FACTOR_LINK
        : CONDITIONS_LINK;
}

export function useHigherEducationConditionsLink(): ComputedRef<ConditionsLink> {
    const page = usePage();

    return computed(() => conditionsLinkFor(page.props?.higherExperiment));
}
