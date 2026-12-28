import { router, usePage } from '@inertiajs/vue3';
import { computed, nextTick, ref } from 'vue';
import { update as updatePresence } from '@/routes/settings/lapis-presence';

/**
 * O estado partilhado do acesso à ajuda com o «Lápis».
 *
 * `lapisCharacter` só vem do servidor com o interruptor `lapis.character.enabled` ligado. Sem
 * essa prop, nada disto desenha coisa nenhuma. A presença escolhida pertence à CONTA e vem do
 * servidor: nada dela fica no browser.
 */
export type LapisProps = {
    /** Os recursos gráficos existem no servidor. */
    available: boolean;
    /** A nova disposição (presença ligada e recursos presentes). Falso: tudo como sem o Lápis. */
    active: boolean;
    /** Falso nas páginas de ausência (e sem recursos): «Ajuda» e painel sem figura nenhuma. */
    figure: boolean;
    presence: LapisPresence;
    articles: { id: string; title: string; summary: string }[];
    /** Conta nova: vê uma vez o cartão de acolhimento. */
    newAccount: boolean;
    base: string;
};

/** «completo»: canto, painel e acolhimento · «discreto» (sem escolha, a omissão do servidor): só no painel · «desligado» (escolha expressa, ou sem a prop): nunca. */
export type LapisPresence = 'completo' | 'discreto' | 'desligado';

const open = ref(false);
/** Uma imagem falhou: não se desenha mais nenhuma figura. */
const broken = ref(false);
/** Sobe quando a barra de topo pede «Reportar problema». */
const reportRequests = ref(0);
/** As figuras dentro do conteúdo: com uma delas, o canto cede. */
const contentFigures = ref<symbol[]>([]);
let opener: HTMLElement | null = null;

export function useLapisHelp() {
    const page = usePage();
    const lapis = computed(() => (page.props.lapisCharacter as LapisProps | undefined) ?? null);
    const presence = computed<LapisPresence>(() => lapis.value?.presence ?? 'desligado');
    /** Só então há «Ajuda» e «Reportar» na barra, e sai o botão flutuante. */
    const active = computed(() => lapis.value?.active === true);
    const drawable = computed(() => lapis.value?.figure === true && !broken.value);
    const complete = computed(() => drawable.value && presence.value === 'completo');
    const panelFigure = computed(() => drawable.value && presence.value !== 'desligado');
    /** UMA figura de cada vez: o canto só existe sem figura no conteúdo. */
    const cornerVisible = computed(() => complete.value && contentFigures.value.length === 0);

    function setPresence(value: LapisPresence): void {
        router.put(updatePresence().url, { presence: value }, { preserveScroll: true, preserveState: true });
    }

    function markBroken(): void {
        broken.value = true;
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
        broken,
        active,
        drawable,
        presence,
        complete,
        panelFigure,
        cornerVisible,
        contentFigures,
        reportRequests,
        setPresence,
        markBroken,
        claimFigure,
        releaseFigure,
        requestReport,
        openPanel,
        closePanel,
        focusOpener,
    };
}
