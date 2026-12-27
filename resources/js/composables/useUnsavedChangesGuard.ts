import { router } from '@inertiajs/vue3';
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { isAdopting, isQueueBusy, isStalled, remindStalled, whenStalled } from '@/composables/teacherWrites';
import { onPopstateFirst } from '@/lib/popstateGate';
import { useUnsavedCheck } from '@/lib/unsavedWork';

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
    /** Sem argumento: há trabalho por guardar? Com a visita: perde-se ao fazê-la? */
    isDirty: (visit?: { method: string; url: URL }) => boolean;
    isSubmitting: () => boolean;
    save: () => Promise<boolean>;
    discard: () => void;
    /** Também o «voltar»/«avançar» do browser. Por omissão não: só quem o pede. */
    history?: boolean;
    /**
     * Uma gravação da página já a caminho: a promessa resolve quando o pedido acaba. Enquanto
     * dura, a saída espera — sem dizer «perde o que escreveu» e sem interromper o pedido — e
     * só depois se pergunta, se ainda houver o que perguntar.
     */
    inFlight?: () => Promise<unknown> | null;
}) {
    const pending = ref<(() => void) | null>(null);
    const saving = ref(false);
    /** Para onde vai a saída suspensa (`null` num «voltar»/«avançar»). */
    const exitPath = ref<string | null>(null);
    /** A saída à espera do fim de uma gravação: só conta a última pedida. */
    let held: (() => void) | null = null;
    let bypass = false;
    // O «voltar» do browser: quantos `popstate` provocados pela própria guarda (a
    // reposição do endereço) faltam engolir, e se o próximo é a saída já decidida.
    let ownPops = 0;
    let allowNextPop = false;
    let restoredHref: string | null = null;
    let previousIndex: number | null = null;

    useUnsavedCheck(() => options.isDirty());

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
        if (options.isSubmitting()) {
            run(action);

            return;
        }

        // Uma gravação a caminho: espera-se por ela e só depois se pergunta, se ainda for caso.
        const flight = options.inFlight?.() ?? null;

        if (flight !== null) {
            holdUntil(flight, action);

            return;
        }

        if (!options.isDirty()) {
            run(action);

            return;
        }

        pending.value = action;
    }

    function holdUntil(flight: Promise<unknown>, action: () => void): void {
        const alreadyWaiting = held !== null;
        held = action;

        if (alreadyWaiting) {
            return;
        }

        void flight.finally(() => {
            const resume = held;
            held = null;

            if (resume !== null) {
                request(resume);
            }
        });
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
            // Uma gravação que fica pendurada não deixa o diálogo preso em «A guardar…».
            const result = isStalled() ? Promise.resolve(false) : options.save();
            const saved = await (isQueueBusy() ? Promise.race([result, whenStalled().then(() => false)]) : result);
            const action = pending.value;
            pending.value = null;

            if (saved) {
                run(action);
            } else if (isStalled()) {
                // Nada foi gravado e o diálogo fecha-se: diz-se porquê.
                remindStalled();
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

        if (bypass || options.isSubmitting()) {
            return false;
        }

        const flight = options.inFlight?.() ?? null;

        if (flight === null && !options.isDirty()) {
            return false;
        }

        const delta = travelled();

        ownPops++;
        restoredHref = null;
        window.history.go(-delta);

        const replay = (): void => {
            // Depois de «Guardar e continuar» a gravação pode ter levado a outra página:
            // aí o passo no histórico já não é o que foi pedido, e fica-se onde se está.
            if (restoredHref !== null && window.location.href !== restoredHref) {
                return;
            }

            allowNextPop = true;
            window.history.go(delta);
        };

        // «Guardar e continuar» a decorrer: a saída já pedida é a que segue.
        if (saving.value) {
            return true;
        }

        exitPath.value = null;

        if (flight !== null) {
            holdUntil(flight, replay);
        } else {
            pending.value = replay;
        }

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
            if (bypass || options.isSubmitting()) {
                return;
            }

            // Um envio à parte (pedido de suporte, atualização de fundo) não sai da página.
            if (event.detail.visit?.async) {
                return;
            }

            // Uma escrita que esperou pela vez é ela própria a gravação em curso: não se espera
            // por si mesma, mas pergunta-se por ela como por qualquer outra.
            const flight = isAdopting() ? null : (options.inFlight?.() ?? null);

            if (flight === null && !options.isDirty(event.detail.visit)) {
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

            if (saving.value) {
                return;
            }

            const resume = () =>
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

            exitPath.value = visit.url.pathname;

            if (flight !== null) {
                holdUntil(flight, resume);
            } else {
                pending.value = resume;
            }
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
        exitPath,
        request,
        stay,
        leaveWithoutSaving,
        saveAndContinue,
    };
}
