import { usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';

/**
 * O estado partilhado do acesso à ajuda com o «Lápis» (EXPERIMENTAL).
 *
 * `lapisCharacter` só vem do servidor com a chave `lapis.character.enabled` ligada e numa
 * página onde a personagem pode existir (ver `LapisCharacterContext`). Sem essa prop, nada
 * disto desenha coisa nenhuma.
 */
export type LapisProps = {
    articles: { id: string; title: string; summary: string }[];
    assistant: boolean;
    assets: string[];
};

export const HIDDEN_KEY = 'lapis.character.hidden';

const open = ref(false);
/** Só fica a falso/verdadeiro depois de ler o browser: o SSR não sabe a preferência. */
const hidden = ref(false);
let opener: HTMLElement | null = null;

function readHidden(): boolean {
    try {
        return window.localStorage.getItem(HIDDEN_KEY) === '1';
    } catch {
        return false;
    }
}

export function useLapisHelp() {
    const page = usePage();
    const lapis = computed(() => (page.props.lapisCharacter as LapisProps | undefined) ?? null);

    function syncPreference(): void {
        hidden.value = readHidden();
    }

    // PROTÓTIPO: a preferência fica neste browser. Persistir no servidor é decisão pendente.
    function setHidden(value: boolean): void {
        hidden.value = value;

        try {
            if (value) {
                window.localStorage.setItem(HIDDEN_KEY, '1');
            } else {
                window.localStorage.removeItem(HIDDEN_KEY);
            }
        } catch {
            // Sem armazenamento (modo privado): vale enquanto a página viver.
        }
    }

    function openPanel(event: Event): void {
        opener = event.currentTarget as HTMLElement;
        open.value = true;
    }

    /** Fecha e devolve o foco a quem abriu; se esse deixou de existir, ao acesso «Ajuda». */
    async function closePanel(restoreFocus = true): Promise<void> {
        open.value = false;

        if (restoreFocus) {
            await focusOpener();
        }
    }

    async function focusOpener(): Promise<void> {
        await nextTick();

        const target = opener?.isConnected ? opener : document.querySelector<HTMLElement>('[data-lapis-header-help]');
        target?.focus();
    }

    return { lapis, open, hidden, syncPreference, setHidden, openPanel, closePanel, focusOpener };
}
