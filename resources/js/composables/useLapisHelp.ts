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
    /** Falso nas páginas de ausência: «Ajuda» e painel sem figura nenhuma. */
    figure: boolean;
    articles: { id: string; title: string; summary: string }[];
    /** Conta nova: presença «completa» por omissão e cartão de acolhimento. */
    newAccount: boolean;
    /** Só para o ensaio: figura em vazios, marco, Novidades e primeiro contacto. */
    extended: boolean;
    base: string;
    assets: string[];
};

/** «completo»: canto, painel e acolhimento · «discreto»: só dentro do painel · «desligado»: nunca. */
export type LapisPresence = 'completo' | 'discreto' | 'desligado';

export const PRESENCE_KEY = 'lapis.character.presence';
/** A chave do primeiro protótipo: quem tinha «Ocultar» continua sem figura. */
export const HIDDEN_KEY = 'lapis.character.hidden';

const open = ref(false);
/** A escolha guardada neste browser; `null` enquanto não houver nenhuma. */
const stored = ref<LapisPresence | null>(null);
/** Falso até a preferência ter sido lida: antes disso nenhuma figura se desenha (não pisca). */
const known = ref(false);
/** Sobe quando a barra de topo pede «Reportar problema». */
const reportRequests = ref(0);
/** As figuras dentro do conteúdo, por ordem: só a primeira se desenha, e o canto cede-lhe. */
const contentFigures = ref<symbol[]>([]);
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
    const presence = computed<LapisPresence>(() => stored.value ?? (lapis.value?.newAccount ? 'completo' : 'discreto'));
    const complete = computed(() => known.value && lapis.value?.figure === true && presence.value === 'completo');
    const panelFigure = computed(() => known.value && lapis.value?.figure === true && presence.value !== 'desligado');
    /** UMA figura de cada vez: o canto só existe sem figura no conteúdo. */
    const cornerVisible = computed(() => complete.value && contentFigures.value.length === 0);

    function syncPreference(): void {
        const value = read(PRESENCE_KEY);
        stored.value = value === 'completo' || value === 'discreto' || value === 'desligado' ? value : read(HIDDEN_KEY) === '1' ? 'desligado' : null;
        known.value = true;
    }

    // PROTÓTIPO: a preferência fica neste browser. Persistir no servidor é decisão pendente.
    function setPresence(value: LapisPresence): void {
        stored.value = value;

        try {
            window.localStorage.setItem(PRESENCE_KEY, value);
            window.localStorage.removeItem(HIDDEN_KEY);
        } catch {
            // Sem armazenamento (modo privado): vale enquanto a página viver.
        }
    }

    function claimFigure(owner: symbol): void {
        if (!contentFigures.value.includes(owner)) {
            contentFigures.value = [...contentFigures.value, owner];
        }
    }

    function releaseFigure(owner: symbol): void {
        if (contentFigures.value.includes(owner)) {
            contentFigures.value = contentFigures.value.filter((other) => other !== owner);
        }
    }

    function requestReport(event: Event): void {
        opener = event.currentTarget as HTMLElement;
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

        // Se quem abriu deixou de existir, o acesso «Ajuda», que está sempre lá.
        const target = opener?.isConnected ? opener : document.querySelector<HTMLElement>('[data-lapis-header-help]');
        target?.focus();
    }

    return {
        lapis,
        open,
        presence,
        complete,
        panelFigure,
        cornerVisible,
        contentFigures,
        reportRequests,
        syncPreference,
        setPresence,
        claimFigure,
        releaseFigure,
        requestReport,
        openPanel,
        closePanel,
        focusOpener,
    };
}
