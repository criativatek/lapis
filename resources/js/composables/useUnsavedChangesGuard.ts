import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { onPopstateFirst } from '@/lib/popstateGate';

/**
 * A GUARDA DE ALTERAÇÕES POR GUARDAR, escrita uma vez (0.158.0) — usada pela
 * página da aula e pelo editor no cartão de Aulas e Sumários.
 *
 * Duas camadas, porque o browser só permite isto:
 *  - FECHAR O SEPARADOR, RECARREGAR, SAIR DA APLICAÇÃO: `beforeunload`, com a
 *    proteção nativa do browser (o texto do aviso é dele; a página só pede
 *    para ser perguntado);
 *  - NAVEGAR DENTRO DA APLICAÇÃO: a visita do Inertia é suspensa no evento
 *    `before` (cancelável) e fica à espera da decisão no diálogo «Tens
 *    alterações por guardar». As ações da própria página (mudar de vista, de
 *    filtro, de semana) pedem a mesma decisão através de `request()`.
 *
 * «Guardar e continuar» só retoma o que estava suspenso DEPOIS de a gravação
 * ser aceite (`save()` devolve `true`); em qualquer falha fica-se onde se
 * estava, com o texto intacto.
 *
 * A gravação da própria página é sempre uma saída legítima e nunca é
 * interrogada (`isSubmitting`).
 *
 * O BOTÃO «VOLTAR» DO BROWSER (`history: true`, pedido por quem o quer — os
 * formulários de «Educação Especial e Inclusão»): o Inertia repõe a página do
 * histórico sem passar pelo evento `before`, por isso a guarda ouve o
 * `popstate` ANTES dele (lib/popstateGate, instalada no arranque), trava-o,
 * repõe o endereço onde se estava e faz a mesma pergunta; «Sair sem guardar» repete o passo no
 * histórico. As páginas que não o pedem ficam exatamente como estavam.
 *
 * Duas guardas na mesma página nunca perguntam ao mesmo tempo: a que chega
 * depois vê que a visita já foi suspensa e cala-se — pergunta na sua vez,
 * quando a primeira a deixar seguir.
 */
export function useUnsavedChangesGuard(options: {
    isDirty: () => boolean;
    isSubmitting: () => boolean;
    save: () => Promise<boolean>;
    discard: () => void;
    /** Também o «voltar»/«avançar» do browser. Por omissão não: só quem o pede. */
    history?: boolean;
}) {
    const pending = ref<(() => void) | null>(null);
    const saving = ref(false);
    let bypass = false;
    // O «voltar» do browser: quantos `popstate` provocados pela própria guarda (a
    // reposição do endereço) faltam engolir, e se o próximo é a saída já decidida.
    let ownPops = 0;
    let allowNextPop = false;
    let restoredHref: string | null = null;
    let previousIndex: number | null = null;

    function run(action: (() => void) | null): void {
        if (action === null) {
            return;
        }

        bypass = true;

        try {
            action();
        } finally {
            bypass = false;
        }
    }

    /** Corre a ação já, ou suspende-a até à decisão quando há alterações por guardar. */
    function request(action: () => void): void {
        if (!options.isDirty() || options.isSubmitting()) {
            run(action);

            return;
        }

        pending.value = action;
    }

    function stay(): void {
        if (!saving.value) {
            pending.value = null;
        }
    }

    function leaveWithoutSaving(): void {
        const action = pending.value;
        pending.value = null;
        options.discard();
        run(action);
    }

    async function saveAndContinue(): Promise<boolean> {
        if (saving.value) {
            return false;
        }

        saving.value = true;

        try {
            const saved = await options.save();
            const action = pending.value;
            pending.value = null;

            if (saved) {
                run(action);
            }

            return saved;
        } finally {
            saving.value = false;
        }
    }

    function warnOnUnload(event: BeforeUnloadEvent): void {
        if (options.isDirty()) {
            event.preventDefault();
            // Ainda exigido por alguns browsers para mostrarem a proteção nativa.
            event.returnValue = '';
        }
    }

    type NavigationLike = EventTarget & { currentEntry?: { index?: number } | null };

    function navigation(): NavigationLike | null {
        return (window as unknown as { navigation?: NavigationLike }).navigation ?? null;
    }

    /** Antes de cada mudança de entrada do histórico: onde se estava (Navigation API, quando existe). */
    function rememberIndex(event: Event): void {
        const from = (event as Event & { from?: { index?: number } }).from;

        previousIndex = typeof from?.index === 'number' ? from.index : null;
    }

    /** Quantas entradas o browser andou: negativo = «voltar». Sem a Navigation API, presume-se «voltar». */
    function travelled(): number {
        const index = navigation()?.currentEntry?.index;

        if (typeof index !== 'number' || previousIndex === null || index === previousIndex) {
            return -1;
        }

        return index - previousIndex;
    }

    /** Devolve `true` quando trava o passo: o Inertia nunca chega a vê-lo. */
    function guardHistory(): boolean {
        if (ownPops > 0) {
            // A reposição pedida por esta guarda: o Inertia nunca soube que se saiu.
            ownPops--;
            restoredHref = window.location.href;

            return true;
        }

        if (allowNextPop) {
            allowNextPop = false;

            return false;
        }

        if (bypass || !options.isDirty() || options.isSubmitting()) {
            return false;
        }

        const delta = travelled();

        ownPops++;
        restoredHref = null;
        window.history.go(-delta);
        pending.value = () => {
            // Depois de «Guardar e continuar» a gravação pode ter levado a outra página:
            // aí o passo no histórico já não é o que foi pedido, e fica-se onde se está.
            if (restoredHref !== null && window.location.href !== restoredHref) {
                return;
            }

            allowNextPop = true;
            window.history.go(delta);
        };

        return true;
    }

    let stopGuardingHistory: (() => void) | null = null;

    let stopListening: (() => void) | null = null;

    onMounted(() => {
        window.addEventListener('beforeunload', warnOnUnload);

        if (options.history === true) {
            stopGuardingHistory = onPopstateFirst(guardHistory);
            navigation()?.addEventListener('currententrychange', rememberIndex);
        }

        stopListening = router.on('before', (event) => {
            if (bypass || !options.isDirty() || options.isSubmitting()) {
                return;
            }

            // Outra guarda da mesma página já suspendeu esta visita e está a perguntar.
            if (event.defaultPrevented) {
                return;
            }

            const visit = event.detail.visit;

            // Um pré-carregamento (passar o rato por uma ligação) não sai de lado nenhum.
            if (visit.prefetch) {
                return;
            }

            // Visitas que não saem da página (uma recarga parcial pedida pela
            // própria página) não perdem nada e passam.
            if (
                visit.only.length > 0 &&
                visit.method === 'get' &&
                visit.url.pathname === window.location.pathname
            ) {
                return;
            }

            event.preventDefault();
            pending.value = () =>
                router.visit(visit.url.href, {
                    method: visit.method,
                    data: visit.data,
                    replace: visit.replace,
                    preserveScroll: visit.preserveScroll,
                    preserveState: visit.preserveState,
                    only: visit.only,
                    except: visit.except,
                    headers: visit.headers,
                });
        });
    });

    onBeforeUnmount(() => {
        window.removeEventListener('beforeunload', warnOnUnload);
        stopGuardingHistory?.();
        stopGuardingHistory = null;
        navigation()?.removeEventListener('currententrychange', rememberIndex);
        stopListening?.();
        stopListening = null;
    });

    return {
        pending,
        saving,
        request,
        stay,
        leaveWithoutSaving,
        saveAndContinue,
    };
}
