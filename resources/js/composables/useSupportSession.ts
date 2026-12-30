import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';

/**
 * A sessão de suporte técnico («acesso técnico») em curso, tal como o servidor a
 * partilha (`impersonating`). Só apresentação: o servidor recusa na mesma.
 */
export const SUPPORT_SESSION_READ_ONLY =
    'Em acesso técnico só se pode consultar.';

export function useSupportSession() {
    const page = usePage();

    return {
        supportSession: computed(() => Boolean(page.props.impersonating)),
        readOnlySentence: SUPPORT_SESSION_READ_ONLY,
    };
}
