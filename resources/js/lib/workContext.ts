import { router } from '@inertiajs/vue3';
import type { SharedHigherEducation } from '@/types/navigation';

/**
 * O contexto de origem POR SEPARADOR (decisão de 23/12, M2).
 *
 * Dois separadores partilham a mesma sessão do servidor, por isso o servidor não sabe sozinho
 * de que nível vem quem abre uma página comum (Configurações, Ajuda, Suporte). O separador sabe:
 * guarda no `sessionStorage` (um por separador) o contexto da última página NÃO comum que
 * desenhou e envia-o no cabeçalho `X-Lapis-Context` em todas as visitas do Inertia. O servidor
 * só o lê numa página comum (`HigherEducationContext::originOf()`); nas outras o contexto é o
 * da página.
 *
 * Sem cabeçalho (recarregar, endereço escrito à mão) o servidor usa o último contexto desta
 * sessão — que pode ser o do OUTRO separador. Por isso, depois de montar uma página comum cujo
 * contexto desenhado difere do deste separador, faz-se UM `router.reload()`, que já leva o
 * cabeçalho. A guarda impede um ciclo se o servidor responder outra vez o mesmo.
 *
 * Nada disto corre no SSR: só no browser, e o `sessionStorage` pode faltar (modo privado).
 */
export type WorkContext = 'school' | 'higher';

export const WORK_CONTEXT_HEADER = 'X-Lapis-Context';

const STORAGE_KEY = 'lapis.workContext';

function storage(): Storage | null {
    if (typeof window === 'undefined') {
        return null;
    }

    try {
        return window.sessionStorage;
    } catch {
        return null;
    }
}

export function storedWorkContext(): WorkContext | null {
    try {
        const value = storage()?.getItem(STORAGE_KEY);

        return value === 'school' || value === 'higher' ? value : null;
    } catch {
        return null;
    }
}

function store(context: WorkContext): void {
    try {
        storage()?.setItem(STORAGE_KEY, context);
    } catch {
        // Sem armazenamento: o servidor cai no último contexto da sessão.
    }
}

let installed = false;

/** Acrescenta o cabeçalho a todas as visitas do Inertia (também aos POST, PATCH e DELETE). */
export function installWorkContextHeader(): void {
    if (installed || typeof window === 'undefined') {
        return;
    }

    installed = true;
    router.on('before', (event) => {
        const context = storedWorkContext();
        const visit = (event as CustomEvent).detail?.visit as { headers?: Record<string, string> } | undefined;

        if (context !== null && visit) {
            visit.headers = { ...(visit.headers ?? {}), [WORK_CONTEXT_HEADER]: context };
        }
    });
}

/** A URL da página comum já recarregada para corrigir o contexto (a guarda contra ciclos). */
let reloadedFor: string | null = null;

/**
 * Chamado sempre que uma página é desenhada. Numa página não comum, regista o contexto deste
 * separador; numa comum, recarrega uma vez se o contexto desenhado não for o deste separador.
 * Devolve se pediu a recarga.
 */
export function syncWorkContext(
    higherEducation: SharedHigherEducation | undefined,
    url: string,
    reload: () => void = () => router.reload(),
): boolean {
    // Sem a capacidade a chave não existe: só há a escola, nada a sincronizar.
    if (!higherEducation || storage() === null) {
        return false;
    }

    const rendered: WorkContext = higherEducation.active ? 'higher' : 'school';

    if (!higherEducation.common) {
        store(rendered);
        reloadedFor = null;

        return false;
    }

    const stored = storedWorkContext();

    if (stored === null || stored === rendered || reloadedFor === url) {
        return false;
    }

    reloadedFor = url;
    reload();

    return true;
}

/** Só para os testes. */
export function resetWorkContextForTests(): void {
    reloadedFor = null;
    installed = false;
    storage()?.removeItem(STORAGE_KEY);
}
