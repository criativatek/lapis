/**
 * O que a entrada «Colaboração» (barra lateral e «Menu» no telemóvel) diz sobre o que espera quem lê:
 * os PEDIDOS de colaboração (da escola e entre contas pessoais) e as PARTILHAS de materiais à espera
 * de resposta. Só contagens; nunca conteúdo.
 *
 * Quando só há partilhas, a entrada leva diretamente aos convites de «Materiais», e o nome acessível
 * diz «partilha», não «pedido». Com as duas coisas, diz «itens».
 */
export type CollaborationAwaiting = {
    count: number;
    /** O nome acessível da contagem, ou null sem nada à espera. */
    label: string | null;
    /** Para onde a entrada leva, quando não é a página habitual (null: a habitual). */
    href: string | null;
};

export const MATERIAL_INVITATIONS_HREF =
    '/colaboracao/materiais?separador=convites';

export function collaborationAwaiting(
    requests: number,
    materials: number,
): CollaborationAwaiting {
    const pending = Math.max(0, requests);
    const shares = Math.max(0, materials);
    const count = pending + shares;

    if (count === 0) {
        return { count, label: null, href: null };
    }

    if (pending === 0) {
        return {
            count,
            label:
                shares === 1
                    ? '1 partilha à espera de resposta'
                    : `${shares} partilhas à espera de resposta`,
            href: MATERIAL_INVITATIONS_HREF,
        };
    }

    if (shares === 0) {
        return {
            count,
            label:
                pending === 1
                    ? '1 pedido à espera de ação sua'
                    : `${pending} pedidos à espera de ação sua`,
            href: null,
        };
    }

    return { count, label: `${count} itens à espera`, href: null };
}
