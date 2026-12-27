import { router } from '@inertiajs/vue3';
import { toast } from 'vue-sonner';
import { onDroppedWrites, onStallCleared, onStalledWrite } from '@/composables/teacherWrites';
import { deferWhileProjecting, reportProjectionNotice } from '@/lib/projection';
import { hasUnsavedWork } from '@/lib/unsavedWork';

/**
 * Um erro HTTP durante uma navegação ou gravação do Inertia.
 *
 * Por omissão o Inertia mostra o HTML da resposta numa moldura com `sandbox`, onde as ligações
 * não funcionam. Aqui lê-se a página de erro do Lapispro (resources/views/errors/page.blade.php)
 * e diz-se o mesmo num diálogo da aplicação: fechar deixa a pessoa onde estava, com o que
 * escreveu. Qualquer outra resposta — uma página Inertia, o ecrã de exceção do ambiente de
 * desenvolvimento — fica para o Inertia, para não esconder nada.
 */
type HttpError = {
    status: number;
    title: string;
    message: string;
    links: { label: string; href: string; newTab?: boolean }[];
};

const DIALOG_ID = 'lapispro-http-error';

export function readErrorPage(data: unknown): HttpError | null {
    if (typeof data !== 'string' || !data.includes('data-lapispro-error')) {
        return null;
    }

    const main = new DOMParser().parseFromString(data, 'text/html').querySelector<HTMLElement>('main[data-lapispro-error]');

    if (main === null) {
        return null;
    }

    return {
        status: Number(main.dataset.lapisproError),
        title: main.querySelector('h1')?.textContent?.trim() ?? '',
        message: main.querySelector('[data-error-message]')?.textContent?.trim() ?? '',
        links: [...main.querySelectorAll('nav a')].map((link) => ({
            label: link.textContent?.trim() ?? '',
            href: link.getAttribute('href') ?? '',
        })),
    };
}

function element<K extends keyof HTMLElementTagNameMap>(tag: K, className: string, text = ''): HTMLElementTagNameMap[K] {
    const node = document.createElement(tag);
    node.className = className;
    node.textContent = text;

    return node;
}

const BUTTON = 'inline-flex min-h-11 items-center justify-center rounded-md border px-4 py-2 text-sm font-semibold transition-colors';
const PRIMARY = `${BUTTON} border-primary bg-primary text-primary-foreground hover:bg-primary/90`;
const SECONDARY = `${BUTTON} border-border bg-background text-foreground hover:bg-accent`;

export function showHttpError(error: HttpError): void {
    document.getElementById(DIALOG_ID)?.remove();

    const dialog = element(
        'dialog',
        'pointer-events-auto m-auto w-[calc(100vw-2rem)] max-w-md rounded-xl border border-border bg-card p-6 text-card-foreground shadow-lg backdrop:bg-black/50',
    );
    dialog.id = DIALOG_ID;
    dialog.setAttribute('aria-labelledby', `${DIALOG_ID}-title`);
    dialog.setAttribute('aria-describedby', `${DIALOG_ID}-message`);

    const title = element('h2', 'text-lg font-semibold', error.title);
    title.id = `${DIALOG_ID}-title`;

    const text = element('div', 'mt-2 space-y-2 text-sm text-muted-foreground');
    text.id = `${DIALOG_ID}-message`;
    text.append(element('p', 'break-words', error.message));

    const actions = element('div', 'mt-6 flex flex-wrap justify-end gap-2');

    const close = element('button', error.status === 419 ? SECONDARY : PRIMARY, 'Fechar');
    close.type = 'button';
    close.addEventListener('click', () => dialog.close());

    if (error.status === 419 || error.status === 409) {
        // A saída é atualizar a própria página; a pessoa pode ter texto por guardar.
        if (error.status === 419) {
            text.append(element('p', '', 'Se tiver texto por guardar, copie-o antes de atualizar.'));
        }

        const reload = element('button', PRIMARY, 'Atualizar a página');
        reload.type = 'button';
        reload.addEventListener('click', () => window.location.reload());
        actions.append(close, reload);
    } else {
        for (const link of [...error.links].reverse()) {
            const anchor = element('a', SECONDARY, link.label);
            anchor.href = link.href;

            if (link.newTab === true) {
                anchor.target = '_blank';
                anchor.rel = 'noopener';
            }

            actions.append(anchor);
        }

        actions.append(close);
    }

    dialog.append(title, text, actions);
    dialog.addEventListener('close', () => dialog.remove());

    // Um diálogo da aplicação aberto por baixo tomaria o clique aqui por um clique FORA dele e
    // fechava-se, levando o texto: estes eventos não saem deste diálogo.
    for (const type of ['pointerdown', 'mousedown', 'touchstart', 'focusin', 'click']) {
        dialog.addEventListener(type, (event) => event.stopPropagation());
    }

    document.body.append(dialog);
    dialog.showModal();
}

/**
 * A sessão terminou a meio de uma gravação: o servidor recusa com 401 (bootstrap/app.php) em
 * vez de mostrar o ecrã de entrada por cima do que se escreveu. Entra-se num separador novo, e
 * a página fica como estava, pronta a repetir.
 */
const SESSION_ENDED: HttpError = {
    status: 401,
    title: 'A sessão terminou',
    message: 'Nada foi guardado. O que escreveu continua nesta página: inicie sessão num separador novo, volte aqui e guarde outra vez.',
    links: [{ label: 'Iniciar sessão num separador novo', href: '/login', newTab: true }],
};

// Uma ligação que cai (ou um 504) pode acontecer DEPOIS de o servidor ter gravado: nunca se
// manda simplesmente repetir.
const MAYBE_SAVED = 'A gravação pode já ter ficado feita: antes de repetir, confirme o que está gravado (por exemplo, noutro separador).';

const NO_CONNECTION: HttpError = {
    status: 0,
    title: 'Sem ligação ao Lapispro',
    message: `O pedido não chegou ao fim. O que escreveu continua nesta página. Verifique a ligação. ${MAYBE_SAVED}`,
    links: [],
};

const UNAVAILABLE: HttpError = {
    status: 503,
    title: 'O Lapispro está indisponível',
    message: `O pedido não chegou ao fim. O que escreveu continua nesta página. Aguarde alguns minutos. ${MAYBE_SAVED}`,
    links: [],
};

/**
 * Uma gravação que não responde diz-se num aviso que NÃO bloqueia e que fica enquanto o problema
 * durar: a pergunta «Tens alterações por guardar» pode estar aberta por baixo, e duas janelas
 * modais prendiam-se uma à outra. Em cima, para não tapar «Reportar problema».
 */
const STALLED_TOAST = 'stalled-write';

function announceStalled(): void {
    const show = () =>
        toast.warning('A gravação está a demorar.', {
            id: STALLED_TOAST,
            description: 'Pode já ter ficado feita: confirme antes de repetir. Até lá, nada mais é guardado.',
            duration: Number.POSITIVE_INFINITY,
            dismissible: false,
            position: 'top-center',
            action: {
                label: 'Recarregar a página',
                // Se o browser perguntar e o professor ficar, o aviso continua à vista.
                onClick: (event: MouseEvent) => {
                    event.preventDefault();
                    window.location.reload();
                },
            },
        });

    if (!deferWhileProjecting(show, 'error')) {
        show();
    }
}

/** O que cada caminho gravava, em palavras do professor. */
function describeWrite(path: string): string {
    const names: Array<[RegExp, string]> = [
        [/attendance/, 'presenças'],
        [/summary/, 'sumário'],
        [/reminder/, 'lembrete'],
        [/mark-taught|outcome/, 'estado da aula'],
        [/records/, 'registos'],
        [/reports/, 'relatório'],
        [/characterisation/, 'caracterização'],
        [/scores|instruments/, 'elemento de avaliação'],
        [/interventions|intervencoes|acompanhamento/, 'medidas e acompanhamento'],
    ];

    return names.find(([pattern]) => pattern.test(path))?.[1] ?? 'outra alteração';
}

function announceDropped(paths: string[]): void {
    const what = [...new Set(paths.map(describeWrite))].join(', ');
    const show = () =>
        toast.warning(paths.length === 1 ? '1 alteração não foi guardada' : `${paths.length} alterações não foram guardadas`, {
            description: `Faltou guardar: ${what}. Confirme e repita.`,
            duration: Number.POSITIVE_INFINITY,
            position: 'top-center',
            action: { label: 'Percebi', onClick: () => undefined },
        });

    if (!deferWhileProjecting(show, 'error')) {
        show();
    }
}

const NEW_VERSION: HttpError = {
    status: 409,
    title: 'Há uma versão nova do Lapispro',
    message: 'A página não foi atualizada sozinha, porque há texto no ecrã. O que acabou de guardar pode já ter ficado gravado: não guarde outra vez. Copie o que escreveu, atualize a página e confirme o que está gravado.',
    links: [],
};

function present(error: HttpError): void {
    // Com o ecrã a ser projetado, a turma não vê o diálogo: fica uma linha neutra,
    // sem o texto do erro, e o diálogo completo mostra-se quando o professor sair.
    if (deferWhileProjecting(() => showHttpError(error), 'error')) {
        reportProjectionNotice('Não foi possível falar com a aplicação. Os detalhes aparecem ao sair da Sala de Aula.');

        return;
    }

    showHttpError(error);
}

export function initializeHttpErrorDialog(): void {
    router.on('httpException', (event) => {
        const { status, data } = event.detail.response;
        const page = readErrorPage(data);
        let error = page;

        if (page?.status === 401) {
            error = SESSION_ENDED;
        } else if (page === null && [502, 503, 504].includes(status)) {
            // A página de erro é do servidor à frente da aplicação, em inglês.
            error = UNAVAILABLE;
        }

        if (error === null) {
            return;
        }

        event.preventDefault();
        present(error);
    });

    onStalledWrite(announceStalled);
    onStallCleared(() => toast.dismiss(STALLED_TOAST));
    onDroppedWrites(announceDropped);

    router.on('networkError', (event) => {
        // O Inertia também passa aqui um erro de JavaScript ao tratar a resposta: esse não é
        // falta de rede e não se esconde dos diagnósticos.
        if (event.detail.error?.name !== 'HttpNetworkError') {
            return;
        }

        event.preventDefault();
        present(NO_CONNECTION);
    });

    // Uma versão nova recarrega a página inteira: com trabalho por guardar, espera-se.
    router.on('location', (event) => {
        if (!event.detail.versionChange || !hasUnsavedWork()) {
            return;
        }

        event.preventDefault();
        present(NEW_VERSION);
    });
}
