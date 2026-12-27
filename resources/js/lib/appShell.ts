/**
 * A identidade «F» (0.335.0) veste só a aplicação autenticada: `<html data-app>`.
 * As páginas públicas, de entrada, de impressão e a página pública da autoavaliação
 * ficam como estavam. O servidor decide no primeiro pedido (app.blade.php, mesma regra) e
 * aqui mantém-se o atributo nas visitas do Inertia, que não recarregam o documento.
 */
export function isAppScreen(component: string, signedIn: boolean): boolean {
    return (
        signedIn &&
        component !== 'Welcome' &&
        component !== 'self-assessments/PublicAccess' &&
        !component.endsWith('/Print') &&
        !['auth/', 'marketing/', 'legal/'].some((prefix) =>
            component.startsWith(prefix),
        )
    );
}

export function applyAppShell(
    component: string,
    props: Record<string, unknown>,
): void {
    const auth = props.auth as { user?: unknown } | undefined;

    document.documentElement.toggleAttribute(
        'data-app',
        isAppScreen(component, Boolean(auth?.user)),
    );
}
