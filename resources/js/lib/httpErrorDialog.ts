import { router } from '@inertiajs/vue3';
import { deferWhileProjecting, reportProjectionNotice } from '@/lib/projection';

/**
 * Um erro HTTP durante uma navegação ou gravação do Inertia.
 *
 * Por omissão o Inertia mostra o HTML da resposta numa moldura com `sandbox`, onde as ligações
 * não funcionam. Aqui lê-se a página de erro do Lapispro (resources/views/errors/page.blade.php)
 * e diz-se o mesmo num diálogo da aplicação: fechar deixa a pessoa onde estava, com o que
 * escreveu. Qualquer outra resposta — uma página Inertia, o ecrã de exceção do ambiente de
 * desenvolvimento — fica para o Inertia, para não esconder nada.
 */
type HttpError = { status: number; title: string; message: string; links: { label: string; href: string }[] };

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
        'm-auto w-[calc(100vw-2rem)] max-w-md rounded-xl border border-border bg-card p-6 text-card-foreground shadow-lg backdrop:bg-black/50',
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

    if (error.status === 419) {
        // A saída é atualizar a própria página; a pessoa pode ter texto por guardar.
        text.append(element('p', '', 'Se tiver texto por guardar, copie-o antes de atualizar.'));

        const reload = element('button', PRIMARY, 'Atualizar a página');
        reload.type = 'button';
        reload.addEventListener('click', () => window.location.reload());
        actions.append(close, reload);
    } else {
        for (const link of [...error.links].reverse()) {
            const anchor = element('a', SECONDARY, link.label);
            anchor.href = link.href;
            actions.append(anchor);
        }

        actions.append(close);
    }

    dialog.append(title, text, actions);
    dialog.addEventListener('close', () => dialog.remove());
    document.body.append(dialog);
    dialog.showModal();
}

export function initializeHttpErrorDialog(): void {
    router.on('httpException', (event) => {
        const error = readErrorPage(event.detail.response.data);

        if (error === null) {
            return;
        }

        event.preventDefault();

        // Com o ecrã a ser projetado, a turma não vê o diálogo: fica uma linha neutra,
        // sem o texto do erro, e o diálogo completo mostra-se quando o professor sair.
        if (deferWhileProjecting(() => showHttpError(error), 'error')) {
            reportProjectionNotice('Não foi possível falar com a aplicação. Os detalhes aparecem ao sair da Sala de Aula.');

            return;
        }

        showHttpError(error);
    });
}
