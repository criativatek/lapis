/**
 * A PORTA DO «VOLTAR» DO BROWSER.
 *
 * O Inertia repõe a página do histórico no `popstate`, sem passar pelo evento `before`. Quem
 * precisa de travar esse passo (a guarda de alterações por guardar) tem de ouvir o `popstate`
 * ANTES dele — e no `window` os ouvintes correm pela ordem em que foram registados, com ou sem
 * captura. Por isso a porta instala-se no arranque da aplicação (`app.ts`), antes de o Inertia
 * existir, e quem quiser inscreve-se nela mais tarde: se algum inscrito disser que trata do
 * passo, o evento acaba ali e o Inertia nunca o vê.
 *
 * Sem inscritos, não faz nada.
 */
type Interceptor = (event: PopStateEvent) => boolean;

const interceptors = new Set<Interceptor>();
let installed = false;

export function installPopstateGate(): void {
    if (installed || typeof window === 'undefined') {
        return;
    }

    installed = true;
    window.addEventListener('popstate', (event) => {
        for (const interceptor of [...interceptors]) {
            if (interceptor(event)) {
                event.stopImmediatePropagation();

                return;
            }
        }
    });
}

/** Inscreve quem quer ver o `popstate` primeiro; devolve `true` para o travar. */
export function onPopstateFirst(interceptor: Interceptor): () => void {
    installPopstateGate();
    interceptors.add(interceptor);

    return () => {
        interceptors.delete(interceptor);
    };
}
