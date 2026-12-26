/**
 * O RASCUNHO DA REVISÃO DE UMA IMPORTAÇÃO DE ALUNOS (N7).
 *
 * As correções que o professor faz na revisão (nomes, números, escolhas) ficam no
 * `sessionStorage` deste separador para sobreviverem a um F5. São dados de alunos: saem ao
 * confirmar, ao desistir e, num computador partilhado, ao terminar a sessão.
 */
const PREFIX = 'lapis:roster-import:';

export function rosterImportDraftKey(token: string): string {
    return `${PREFIX}${token}`;
}

/** Apaga todos os rascunhos de revisões de importação deste separador. */
export function forgetRosterImportDrafts(): void {
    try {
        const keys: string[] = [];

        for (let index = 0; index < window.sessionStorage.length; index++) {
            const key = window.sessionStorage.key(index);

            if (key !== null && key.startsWith(PREFIX)) {
                keys.push(key);
            }
        }

        for (const key of keys) {
            window.sessionStorage.removeItem(key);
        }
    } catch {
        // Sem armazenamento: nada a apagar.
    }
}
