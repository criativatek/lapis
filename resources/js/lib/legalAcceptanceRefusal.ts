import { toast } from 'vue-sonner';

/**
 * A recusa de uma gravação por haver condições de utilização por aceitar (resposta JSON 403 com
 * `reason: 'legal_acceptance'`). Quem grava por `fetch` mostra a mensagem do servidor e a ligação
 * para as aceitar, num separador novo, em vez de um «não foi possível» genérico.
 */
export type LegalAcceptanceRefusal = {
    message: string;
    action: { label: string; href: string } | null;
};

export async function readLegalAcceptanceRefusal(
    response: Response,
): Promise<LegalAcceptanceRefusal | null> {
    if (response.status !== 403) {
        return null;
    }

    const source =
        typeof response.clone === 'function' ? response.clone() : response;
    const body = (await source.json().catch(() => null)) as {
        reason?: unknown;
        message?: unknown;
        action?: { label?: unknown; href?: unknown } | null;
    } | null;

    if (
        body?.reason !== 'legal_acceptance' ||
        typeof body.message !== 'string'
    ) {
        return null;
    }

    return {
        message: body.message,
        action:
            typeof body.action?.label === 'string' &&
            typeof body.action?.href === 'string'
                ? { label: body.action.label, href: body.action.href }
                : null,
    };
}

/** O mesmo aviso das gravações do Inertia (mesmo `id`: substitui em vez de empilhar). */
export function announceLegalAcceptanceRefusal(
    refusal: LegalAcceptanceRefusal,
): void {
    const action = refusal.action;

    toast.error(refusal.message, {
        id: 'legal-acceptance-refusal',
        duration: Infinity,
        closeButton: true,
        ...(action
            ? {
                  action: {
                      label: action.label,
                      onClick: () =>
                          window.open(action.href, '_blank', 'noopener'),
                  },
              }
            : {}),
    });
}
