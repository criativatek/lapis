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
    /** Falso onde só o estado vazio pode ter a figura: sem acesso flutuante nem painel. */
    corner: boolean;
    base: string;
    assets: string[];
};

/** «completo»: figura nos contextos e no canto · «discreto»: só no acesso e no painel · «desligado»: nunca. */
export type LapisPresence = 'completo' | 'discreto' | 'desligado';

export const PRESENCE_KEY = 'lapis.character.presence';
/** A chave do primeiro protótipo: quem tinha «Ocultar» continua sem figura. */
export const HIDDEN_KEY = 'lapis.character.hidden';
/** SÓ PARA COMPARAR no protótipo: tamanho e posição do acesso. Não é uma preferência. */
export const CORNER_KEY = 'lapis.prototype.corner';

export type CornerSetup = { height: 48 | 72 | 96; position: 'canto' | 'meio' | 'topo' };

const DEFAULT_CORNER: CornerSetup = { height: 72, position: 'canto' };

const open = ref(false);
/** Só muda depois de ler o browser: o SSR não sabe a preferência. */
const presence = ref<LapisPresence>('completo');
const corner = ref<CornerSetup>(DEFAULT_CORNER);
/** Falso até a preferência ter sido lida: antes disso nenhuma figura se desenha (não pisca). */
const known = ref(false);
/** Sobe quando alguém, fora do painel, pede «Reportar problema». */
const reportRequests = ref(0);
let opener: HTMLElement | null = null;

function read(key: string): string | null {
    try {
        return window.localStorage.getItem(key);
    } catch {
        return null;
    }
}

export function useLapisHelp() {
    const page = usePage();
    const lapis = computed(() => (page.props.lapisCharacter as LapisProps | undefined) ?? null);
    const hidden = computed(() => presence.value === 'desligado');
    /** Figura dentro do conteúdo da página (vazios, acolhimento, novidades). */
    const inContent = computed(() => lapis.value !== null && known.value && presence.value === 'completo');

    function syncPreference(): void {
        const stored = read(PRESENCE_KEY);
        presence.value =
            stored === 'completo' || stored === 'discreto' || stored === 'desligado' ? stored : read(HIDDEN_KEY) === '1' ? 'desligado' : 'completo';

        try {
            corner.value = { ...DEFAULT_CORNER, ...JSON.parse(read(CORNER_KEY) ?? '{}') };
        } catch {
            corner.value = DEFAULT_CORNER;
        }

        known.value = true;
    }

    // PROTÓTIPO: a preferência fica neste browser. Persistir no servidor é decisão pendente.
    function setPresence(value: LapisPresence): void {
        presence.value = value;

        try {
            window.localStorage.setItem(PRESENCE_KEY, value);
            window.localStorage.removeItem(HIDDEN_KEY);
        } catch {
            // Sem armazenamento (modo privado): vale enquanto a página viver.
        }
    }

    function requestReport(): void {
        reportRequests.value++;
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

    return { lapis, open, presence, hidden, inContent, corner, reportRequests, syncPreference, setPresence, requestReport, openPanel, closePanel, focusOpener };
}
