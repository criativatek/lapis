import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    shallowReactive,
    watch,
} from 'vue';
import { toast } from 'vue-sonner';
import { copy, editedSinceSend, hasLaterEdits, keepLaterEdits } from '@/composables/keepLaterEdits';
import {
    dropWrites,
    isDispatching,
    isQueueBusy,
    isStalled,
    staysOnPage,
    pendingWrites,
    queueWrite,
    resetTeacherWritesForTests,
} from '@/composables/teacherWrites';
import { useUnsavedChangesGuard } from '@/composables/useUnsavedChangesGuard';

/**
 * OS FORMULÁRIOS QUE TÊM ALGO POR GUARDAR, DITOS À GUARDA DE SEMPRE.
 *
 * A guarda de alterações por guardar (`useUnsavedChangesGuard`) e o seu diálogo
 * («Tens alterações por guardar») nasceram nas Aulas e Sumários, onde a página
 * conhece o seu único editor. Na área «Educação Especial e Inclusão» os
 * formulários são muitos, vários por página e alguns dentro de diálogos — e uma
 * professora perdeu o que escrevia ao carregar em «Novidades». Em vez de uma
 * segunda guarda, cada formulário DIZ-SE aqui (`useUnsavedForm`,
 * `useUnsavedSource`) e UMA guarda, montada no esqueleto da aplicação
 * (`UnsavedFormsGuard`, com `useUnsavedFormsHost`), responde por todos com o
 * mesmo composable e o mesmo diálogo.
 *
 * Este módulo não toca no router: quem regista um formulário só guarda uma
 * referência. Só o anfitrião (a guarda) ouve a navegação.
 *
 * O registo vive no browser e só existe entre `onMounted` e `onBeforeUnmount`:
 * no servidor (SSR) nunca é escrito.
 */
export type UnsavedSource = {
    /** Há trabalho que se perde ao sair? Um formulário que não foi tocado responde «não». */
    isDirty: () => boolean;
    /** A gravação do próprio formulário está a sair agora (nunca é interrogada). */
    isSubmitting: () => boolean;
    /** «Guardar e continuar»: grava e diz se foi aceite. Sem ela, o diálogo só deixa ficar ou sair. */
    save?: () => Promise<boolean>;
    /** «Sair sem guardar»: deixa o formulário como estava. */
    discard: () => void;
    /** O nome do formulário, para o diálogo («Em Novo objetivo.»). Recebe o destino da saída. */
    label?: string | ((exitPath: string | null) => string);
    /** A gravação em curso, até ao fim do pedido: quem quer sair espera por ela. */
    inFlight?: () => Promise<unknown> | null;
    /**
     * As outras ações da página (gravar outra coisa, eliminar uma linha) não saem dela nem
     * levam este trabalho: só as navegações e as saídas (terminar sessão, mudar de
     * organização) perguntam.
     */
    pageWritesPass?: boolean;
};


const sources = shallowReactive(new Set<UnsavedSource>());

type Host = {
    request: (source: UnsavedSource, action: () => void) => void;
    requestAll: (action: () => void) => void;
};

let host: Host | null = null;

function labelOf(
    source: UnsavedSource,
    exitPath: string | null,
): string | null {
    const label =
        typeof source.label === 'function'
            ? source.label(exitPath)
            : source.label;

    return label === undefined || label === '' ? null : label;
}

/**
 * Corre uma ação que tira a página do sítio (finalizar, derivar): havendo QUALQUER coisa por
 * guardar nos formulários registados, pergunta primeiro.
 */
export function requestLeaving(action: () => void): void {
    if (host === null) {
        action();

        return;
    }

    host.requestAll(action);
}

/**
 * Regista o que um formulário qualquer tem por guardar. Devolve `request`: corre
 * a ação já, ou — havendo texto por guardar NESTE formulário — pergunta primeiro
 * (fechar um diálogo, cancelar uma edição).
 */
export function useUnsavedSource(source: UnsavedSource): {
    request: (action: () => void) => void;
} {
    onMounted(() => sources.add(source));
    onBeforeUnmount(() => sources.delete(source));

    return {
        request(action: () => void): void {
            if (host === null || !source.isDirty() || source.isSubmitting()) {
                action();

                return;
            }

            host.request(source, action);
        },
    };
}

/** O que a guarda precisa de um `useForm` do Inertia — e só isso, para servir também os formulários dos testes. */
type InertiaFormLike = {
    data?: () => Record<string, unknown>;
    isDirty?: boolean;
    processing?: boolean;
    wasSuccessful?: boolean;
    hasErrors?: boolean;
    submit?: (...args: never[]) => unknown;
    reset?: () => unknown;
    clearErrors?: () => unknown;
};

function snapshot(data: Record<string, unknown> | undefined): Record<string, unknown> | null {
    return data === undefined ? null : copy(data);
}

/**
 * Regista um `useForm` do Inertia.
 *
 *  - «por guardar» é o `isDirty` do próprio formulário (ou `isDirty`, quando só
 *    parte dele é trabalho — p. ex. só o texto);
 *  - a gravação do próprio formulário reconhece-se por passar no seu `submit`
 *    (é por lá que passam `post`, `put`, `patch`…), e nunca é interrogada;
 *  - quem quer sair durante o envio espera pelo fim do pedido;
 *  - os envios passam pela fila da página (`teacherWrites`): um segundo formulário não
 *    cancela o que ainda está a caminho;
 *  - o que se escreve durante o envio continua por guardar (`keepLaterEdits`);
 *  - depois de uma gravação aceite, o Inertia reancora os valores por omissão e
 *    o formulário deixa de estar «por guardar» sozinho;
 *  - `submit` (o gesto de guardar da página) dá ao diálogo «Guardar e continuar».
 */
export function useUnsavedForm(
    form: object,
    options: {
        label?: string | (() => string);
        submit?: () => void;
        isDirty?: () => boolean;
        discard?: () => void;
        pageWritesPass?: boolean;
    } = {},
): { request: (action: () => void) => void } {
    const target = form as InertiaFormLike;
    let submitting = false;
    let submissions = 0;

    if (typeof target.submit === 'function') {
        const original = target.submit.bind(target) as (
            ...args: unknown[]
        ) => unknown;

        // À espera de vez na fila: um segundo toque em «Guardar» não duplica o envio.
        let queued = false;

        target.submit = ((...args: unknown[]) => {
            // `submit(method, url, options)` ou `submit({ method, url }, options)`.
            const byName = typeof args[0] === 'string';
            const position = byName ? 2 : 1;
            const method = byName
                ? args[0]
                : (args[0] as { method?: string }).method;

            const dispatch = (sendOptions: unknown): void => {
                args[position] = sendOptions;
                submitting = true;

                try {
                    original(...args);
                } finally {
                    submitting = false;
                }
            };

            submissions++;

            // Um `get` (filtros, pesquisa) não grava nada.
            if (method === 'get') {
                dispatch(args[position]);

                return;
            }

            if (queued) {
                toast.info('A gravação anterior ainda está à espera: aguarde um momento.');

                // Nada foi enviado: quem compara com o enviado mantém o que tinha.
                return false;
            }

            queued = true;
            // Se tiver de esperar pela vez, leva o que estava escrito no clique — nunca o que o
            // formulário tiver depois (outro registo aberto, «Cancelar»).
            const clicked = isQueueBusy() ? snapshot(target.data?.()) : null;

            if (clicked !== null) {
                target.processing = true;
            }

            void queueWrite((track) => {
                queued = false;
                const sendOptions = track((args[position] ?? {}) as object);

                if (clicked === null) {
                    dispatch(sendOptions);

                    return;
                }

                const current = snapshot(target.data?.());
                target.processing = false;
                Object.assign(target, clicked);

                try {
                    dispatch(sendOptions);
                } finally {
                    Object.assign(target, current);
                }
            }, { owner: form });
        }) as InertiaFormLike['submit'];
    }

    // Por fora da fila: o que conta como «enviado» é o que estava no clique.
    keepLaterEdits(form);

    const submit = options.submit;

    /** Resolve quando o pedido em curso acabar. */
    function flight(): Promise<unknown> | null {
        // Uma gravação pendurada já não retém ninguém: pergunta-se.
        if (target.processing !== true || isStalled()) {
            return null;
        }

        const finished = new Promise<void>((resolve) => {
            const stop = watch(
                () => target.processing === true,
                (processing) => {
                    if (!processing) {
                        stop();
                        resolve();
                    }
                },
                { flush: 'sync' },
            );
        });
        const queue = pendingWrites();

        return queue === null ? finished : Promise.race([finished, queue]);
    }

    const source = useUnsavedSource({
        label: options.label,
        pageWritesPass: options.pageWritesPass,
        inFlight: flight,
        isDirty: options.isDirty ?? (() => target.isDirty === true || hasLaterEdits(form)),
        isSubmitting: () => submitting,
        discard: () => {
            // «Sair sem guardar» também retira o que este formulário tinha à espera de vez.
            dropWrites(form);

            if (options.discard !== undefined) {
                options.discard();

                return;
            }

            target.reset?.();
            target.clearErrors?.();
        },
        save:
            submit === undefined
                ? undefined
                : () =>
                      new Promise<boolean>((resolve) => {
                          const before = submissions;

                          submit();

                          // O gesto não chegou a pedir nada ao servidor (faltava um campo, p. ex.).
                          if (submissions === before) {
                              resolve(false);

                              return;
                          }

                          // O pedido começa no mesmo instante em que é feito (`processing`); a
                          // resposta diz-se quando ele acaba: aceite, ou devolvido com erros.
                          let started = target.processing === true;
                          const stop = watch(
                              () => target.processing === true,
                              (processing) => {
                                  if (processing) {
                                      started = true;

                                      return;
                                  }

                                  if (started) {
                                      stop();
                                      resolve(
                                          target.wasSuccessful === true &&
                                              target.hasErrors !== true,
                                      );
                                  }
                              },
                              { flush: 'sync' },
                          );

                          // Um pedido que afinal não partiu (travado antes de sair) nunca
                          // deixa o diálogo preso em «A guardar…».
                          if (!started) {
                              setTimeout(() => {
                                  if (!started) {
                                      stop();
                                      resolve(false);
                                  }
                              }, 300);
                          }
                      }),
    });

    return {
        request(action: () => void): void {
            // Fechar um diálogo com a própria gravação a caminho não pergunta — a não ser que se
            // tenha escrito mais depois de enviar.
            if (target.processing === true && !isStalled() && !editedSinceSend(form)) {
                action();

                return;
            }

            source.request(action);
        },
    };
}

/**
 * A GUARDA ÚNICA: o mesmo `useUnsavedChangesGuard` das Aulas, a responder por
 * todos os formulários registados. Montada uma vez, no esqueleto da aplicação.
 *
 * Numa navegação pergunta por todos os que têm algo por guardar; ao fechar um
 * diálogo (`request` de um formulário), só por esse.
 */
export function useUnsavedFormsHost() {
    /** `null`: todos os registados (navegação). Um formulário: só ele (fechar o seu diálogo). */
    const scope = ref<UnsavedSource | null>(null);

    function dirty(): UnsavedSource[] {
        return [...sources].filter((source) => source.isDirty());
    }

    function concerned(): UnsavedSource[] {
        return scope.value !== null ? [scope.value] : dirty();
    }

    const guard = useUnsavedChangesGuard({
        history: true,
        isDirty: (visit) => {
            const stays = staysOnPage(visit);

            return dirty().some((source) => !stays || source.pageWritesPass !== true);
        },
        isSubmitting: () =>
            isDispatching() ||
            [...sources].some((source) => source.isSubmitting()),
        inFlight: () => {
            const flights = [
                pendingWrites(),
                ...[...sources].map((source) => source.inFlight?.() ?? null),
            ].filter((flight) => flight !== null);

            return flights.length === 0 ? null : Promise.all(flights);
        },
        async save(): Promise<boolean> {
            for (const source of concerned()) {
                if (source.save === undefined || !(await source.save())) {
                    return false;
                }
            }

            return true;
        },
        discard(): void {
            for (const source of concerned()) {
                source.discard();
            }
        },
    });

    // A decisão tomada (ou abandonada), a pergunta seguinte volta a ser por todos.
    watch(guard.pending, (pending) => {
        if (pending === null) {
            scope.value = null;
        }
    });

    const self: Host = {
        requestAll(action) {
            scope.value = null;
            guard.request(action);
        },
        request(source, action) {
            scope.value = source;
            guard.request(action);
        },
    };

    onMounted(() => {
        host = self;
    });

    onBeforeUnmount(() => {
        if (host === self) {
            host = null;
        }
    });

    const open = computed(() => guard.pending.value !== null);
    const context = computed<string | null>(() => {
        if (!open.value) {
            return null;
        }

        const list = concerned();

        if (list.length === 1) {
            return labelOf(list[0], guard.exitPath.value);
        }

        // Num computador partilhado, a sessão nunca pode ficar aberta sem o professor saber.
        const stayed =
            guard.exitPath.value === '/logout'
                ? ' (a sessão não terminou)'
                : '';

        return list.length > 1
            ? `${list.length} formulários desta página${stayed}`
            : null;
    });
    const canSave = computed(
        () =>
            open.value &&
            concerned().every((source) => source.save !== undefined),
    );

    return { guard, open, context, canSave };
}

/** Só para os testes: o registo é do módulo e tem de recomeçar vazio. */
export function resetUnsavedFormsForTests(): void {
    sources.clear();
    host = null;
    resetTeacherWritesForTests();
}
