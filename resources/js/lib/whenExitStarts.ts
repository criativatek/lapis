import { router } from '@inertiajs/vue3';

/**
 * A limpeza de uma saída (rascunhos em claro neste separador) só corre quando o pedido parte
 * mesmo. No clique ainda pode haver uma guarda a perguntar («Continuar a editar»), e apagar aí
 * deitava fora o que quem ficou tinha escrito.
 */
export function whenExitStarts(pathname: string, cleanup: () => void): void {
    const stop = router.on('start', (event) => {
        if (event.detail.visit.url.pathname !== pathname) {
            return;
        }

        stop();
        cleanup();
    });
}
