import { onBeforeUnmount, onMounted } from 'vue';

/**
 * QUEM TEM TRABALHO POR GUARDAR NESTA PÁGINA — para quem só precisa de SABER.
 *
 * Cada superfície regista uma pergunta sem efeitos. Sondar com um `beforeunload` a fingir
 * acordava o que as páginas fazem ao fechar (a grelha grava) e podia criar conflitos.
 */
const checks = new Set<() => boolean>();

export function useUnsavedCheck(check: () => boolean): void {
    onMounted(() => checks.add(check));
    onBeforeUnmount(() => checks.delete(check));
}

export function hasUnsavedWork(): boolean {
    return [...checks].some((check) => check());
}
