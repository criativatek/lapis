/**
 * «Prepare o ano letivo» pode ser dispensada, mas só quando já existe um ano
 * letivo no contexto (sem ele a lista é o único conteúdo do Painel). É uma
 * preferência de apresentação, por isso vive só no browser, como a disposição
 * do Painel (`dashboardLayout.ts`): sem `localStorage` vale apenas nesta visita.
 *
 * A chave é por pessoa, por organização E POR ANO LETIVO: um ano novo volta a
 * mostrar a lista, que é precisamente quando ela faz falta.
 */

const KEY_PREFIX = 'lapis.dashboard.readiness-dismissed.v1';

export function readinessDismissalKey(
    userId: number | string | null | undefined,
    organizationUlid: string | null | undefined,
    academicYearUlid: string | null | undefined,
): string {
    return `${KEY_PREFIX}:${userId ?? 'x'}:${organizationUlid ?? 'x'}:${academicYearUlid ?? 'x'}`;
}

/** Leitura segura: sem storage (janela privada, bloqueado) a lista mostra-se. */
export function readReadinessDismissed(key: string): boolean {
    try {
        return window.localStorage.getItem(key) === '1';
    } catch {
        return false;
    }
}

/** Escrita segura; devolve se ficou guardada (a UI continua a funcionar nesta visita mesmo que não). */
export function writeReadinessDismissed(key: string, dismissed: boolean): boolean {
    try {
        if (dismissed) {
            window.localStorage.setItem(key, '1');
        } else {
            window.localStorage.removeItem(key);
        }

        return true;
    } catch {
        return false;
    }
}
