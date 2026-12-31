import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Grid from './Grid.vue';

const inertia = vi.hoisted(() => ({ put: vi.fn(), post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { on: () => () => {}, post: inertia.post, put: inertia.put },
    useForm: () => ({ reason: '', errors: {}, processing: false, reset: vi.fn(), clearErrors: vi.fn(), post: vi.fn() }),
    usePage: () => ({ props: { auth: { user: { id: 17 }, organization: { ulid: 'organization-a' } } } }),
}));

// reka-ui mede o gatilho do tooltip com um ResizeObserver, que o jsdom não tem.
vi.stubGlobal(
    'ResizeObserver',
    class {
        observe = vi.fn();
        unobserve = vi.fn();
        disconnect = vi.fn();
    },
);

const COMMENT_URL = '/instruments/i/students/enr-1/comment';
const fetchMock = vi.fn();

/** O servidor responde com o texto gravado do aluno 1; o aluno 2 não tem comentário. */
function replyWithComment(body: string | null = 'Apanhado a copiar na Q2', lockVersion = 2) {
    fetchMock.mockResolvedValue({ ok: true, json: () => Promise.resolve({ body, lock_version: lockVersion }) });
}

const items = [{ id: 100, group_index: 0, code: 'Q1', label: null, criterion_note: null, points_possible: 5, is_bonus: false, domains: [] }];

const student = (id: number, comment: { exists: true; lock_version: number } | null) => ({
    enrollment_id: id, enrollment_ulid: `enr-${id}`, comment, name: `Aluno ${id}`, photo_url: null, class_number: id,
    enrolled_on: '2026-01-01', is_late_entry: false, joined_after_instrument: false,
});

function build(instrument: Record<string, unknown> = {}, overrides: Record<string, unknown> = {}) {
    return mount(Grid, {
        attachTo: document.body,
        props: {
            instrument: {
                ulid: 'i', title: 'Ficha', applied_on: '2026-10-20', status_label: 'Em correção', is_completed: false, can_complete: false,
                pending_count: 0, applicable_count: 1, completed_count: 0, completed_at: null, pending_students: [], status: 'applied',
                cancellation_reason: null, total_points: 10, class_label: '7.º A', class_ulid: 'c', period: '1.º Semestre',
                ...instrument,
            },
            can_edit: true,
            items,
            students: [student(1, { exists: true, lock_version: 2 }), student(2, null)],
            scores: [],
            states: [
                { value: 'pending', label: 'Por avaliar', carries_value: false, resolves: false },
                { value: 'assessed', label: 'Classificado', carries_value: true, resolves: true },
            ],
            scaleBands: [],
            official: { status: 'provisional', label: 'Desempenho por domínio', threshold: null, domains: [], students: {} },
            ...overrides,
        },
    });
}

const triggers = (wrapper: ReturnType<typeof build>) => wrapper.findAll('[data-testid="student-comment-trigger"]');

describe('instruments/Grid — comentário por aluno', () => {
    beforeEach(() => {
        inertia.put.mockReset();
        fetchMock.mockReset();
        replyWithComment();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('com comentário o ícone está sempre visível e destacado; sem comentário só aparece com a linha em foco', () => {
        const wrapper = build();
        const [withComment, without] = triggers(wrapper);

        expect(triggers(wrapper)).toHaveLength(2);
        expect(withComment.attributes('aria-label')).toBe('Aluno 1 — com observação');
        expect(withComment.classes()).toContain('text-primary');
        expect(withComment.classes()).not.toContain('opacity-0');

        expect(without.attributes('aria-label')).toBe('Aluno 2 — adicionar observação');
        expect(without.classes()).toContain('opacity-0');
        expect(without.classes()).toContain('pointer-events-none');
        expect(without.classes()).toContain('group-hover/row:pointer-events-auto');
        expect(withComment.classes()).not.toContain('pointer-events-none');
        expect(without.classes()).toContain('group-hover/row:opacity-100');
        expect(without.classes()).toContain('group-focus-within/row:opacity-100');
        expect(wrapper.findAll('tbody tr').every((row) => row.classes().includes('group/row'))).toBe(true);
    });

    it('sem edição só o aluno com comentário tem ícone; o outro não tem nada', () => {
        const wrapper = build({}, { can_edit: false });

        expect(triggers(wrapper)).toHaveLength(1);
        expect(triggers(wrapper)[0].attributes('aria-label')).toBe('Aluno 1 — com observação');
    });

    it('a grelha não traz o texto: só o pede quando o tooltip vai abrir', async () => {
        const wrapper = build({}, { can_edit: false });

        expect(fetchMock).not.toHaveBeenCalled();
        expect(document.body.textContent).not.toContain('Apanhado a copiar na Q2');

        await triggers(wrapper)[0].trigger('focus');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(fetchMock.mock.calls[0][0]).toBe(COMMENT_URL);
        expect(fetchMock.mock.calls[0][1]).toMatchObject({
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        });
        expect(document.body.textContent).toContain('Apanhado a copiar na Q2');
    });

    it('enquanto o tooltip lê, mostra «A carregar…»', async () => {
        let resolveReply: (value: unknown) => void = () => undefined;
        fetchMock.mockReturnValue(new Promise((resolve) => (resolveReply = resolve)));
        const wrapper = build({}, { can_edit: false });

        await triggers(wrapper)[0].trigger('focus');
        await flushPromises();
        expect(document.body.textContent).toContain('A carregar…');

        resolveReply({ ok: true, json: () => Promise.resolve({ body: 'Texto lido', lock_version: 2 }) });
        await flushPromises();
        expect(document.body.textContent).toContain('Texto lido');
    });

    it('uma leitura que falha mostra a mensagem no tooltip', async () => {
        fetchMock.mockResolvedValue({ ok: false, status: 500, json: () => Promise.resolve({}) });
        const wrapper = build({}, { can_edit: false });

        await triggers(wrapper)[0].trigger('focus');
        await flushPromises();

        expect(document.body.textContent).toContain('Não foi possível ler a observação. Tente de novo.');
    });

    it('o editor abre com o texto lido e grava com a versão lida', async () => {
        const wrapper = build();

        await triggers(wrapper)[0].trigger('click');
        await flushPromises();

        const input = document.body.querySelector<HTMLTextAreaElement>('[data-testid="student-comment-input"]')!;
        expect(input.value).toBe('Apanhado a copiar na Q2');
        expect(input.disabled).toBe(false);

        document.body.querySelector<HTMLButtonElement>('[data-testid="student-comment-save"]')!.click();
        await flushPromises();
        expect(inertia.put.mock.calls[0][1]).toEqual({ body: 'Apanhado a copiar na Q2', lock_version: 2 });
    });

    it('o editor fica desativado e ocupado enquanto lê, e não grava', async () => {
        let resolveReply: (value: unknown) => void = () => undefined;
        fetchMock.mockReturnValue(new Promise((resolve) => (resolveReply = resolve)));
        const wrapper = build();

        await triggers(wrapper)[0].trigger('click');
        await flushPromises();

        const input = () => document.body.querySelector<HTMLTextAreaElement>('[data-testid="student-comment-input"]')!;
        expect(input().disabled).toBe(true);
        expect(input().getAttribute('aria-busy')).toBe('true');
        expect(document.body.querySelector('[data-testid="student-comment-loading"]')).not.toBeNull();

        document.body.querySelector<HTMLButtonElement>('[data-testid="student-comment-save"]')!.click();
        await flushPromises();
        expect(inertia.put).not.toHaveBeenCalled();

        resolveReply({ ok: true, json: () => Promise.resolve({ body: 'Chegou', lock_version: 2 }) });
        await flushPromises();
        expect(input().disabled).toBe(false);
        expect(input().value).toBe('Chegou');
    });

    it('um erro de leitura mostra a mensagem e não deixa gravar por cima', async () => {
        fetchMock.mockRejectedValue(new Error('rede'));
        const wrapper = build();

        await triggers(wrapper)[0].trigger('click');
        await flushPromises();

        expect(document.body.querySelector('[data-testid="student-comment-load-error"]')!.textContent).toContain(
            'Não foi possível ler a observação. Tente de novo.',
        );
        expect(document.body.querySelector<HTMLTextAreaElement>('[data-testid="student-comment-input"]')!.disabled).toBe(true);

        document.body.querySelector<HTMLButtonElement>('[data-testid="student-comment-save"]')!.click();
        await flushPromises();
        expect(inertia.put).not.toHaveBeenCalled();
    });

    it('sem comentário não há pedido: o editor abre logo vazio', async () => {
        const wrapper = build();

        await triggers(wrapper)[1].trigger('click');
        await flushPromises();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(document.body.querySelector<HTMLTextAreaElement>('[data-testid="student-comment-input"]')!.disabled).toBe(false);
    });

    it('um rascunho de outro texto só é recuperado depois de o texto gravado chegar', async () => {
        window.sessionStorage.setItem(
            'lapis:comment-draft:/instruments/i/students/enr-1/comment',
            JSON.stringify({ owner: '17:organization-a', text: 'Rascunho meu', savedAt: new Date().toISOString(), baseLockVersion: 2 }),
        );
        let resolveReply: (value: unknown) => void = () => undefined;
        fetchMock.mockReturnValue(new Promise((resolve) => (resolveReply = resolve)));
        const wrapper = build();
        await flushPromises();

        // Com o rascunho local, o texto gravado é lido já ao montar, para o comparar.
        expect(fetchMock).toHaveBeenCalledTimes(1);
        expect(triggers(wrapper)[0].attributes('aria-label')).toBe('Aluno 1 — com observação');

        resolveReply({ ok: true, json: () => Promise.resolve({ body: 'Apanhado a copiar na Q2', lock_version: 2 }) });
        await flushPromises();
        expect(triggers(wrapper)[0].attributes('aria-label')).toBe('Aluno 1 — com observação e rascunho por guardar');

        await triggers(wrapper)[0].trigger('click');
        await flushPromises();
        expect(document.body.querySelector<HTMLTextAreaElement>('[data-testid="student-comment-input"]')!.value).toBe('Rascunho meu');
        expect(document.body.textContent).toContain('Rascunho por guardar recuperado.');
        window.sessionStorage.clear();
    });

    it('um rascunho igual ao texto gravado não conta como por guardar', async () => {
        window.sessionStorage.setItem(
            'lapis:comment-draft:/instruments/i/students/enr-1/comment',
            JSON.stringify({ owner: '17:organization-a', text: 'Apanhado a copiar na Q2', savedAt: new Date().toISOString() }),
        );
        const wrapper = build();
        await flushPromises();

        expect(triggers(wrapper)[0].attributes('aria-label')).toBe('Aluno 1 — com observação');
        window.sessionStorage.clear();
    });

    it('um elemento anulado não deixa editar nem oferece o ícone a quem ainda não tem comentário', async () => {
        const wrapper = build({ status: 'cancelled' });

        expect(triggers(wrapper)).toHaveLength(1);
        await triggers(wrapper)[0].trigger('click');
        await flushPromises();
        expect(document.body.querySelector('[data-testid="student-comment-input"]')).toBeNull();
    });

    it('o editor grava com o PUT certo e a versão lida', async () => {
        const wrapper = build();

        await triggers(wrapper)[1].trigger('click');
        await flushPromises();

        const input = document.body.querySelector<HTMLTextAreaElement>('[data-testid="student-comment-input"]')!;
        input.value = '  Não teve tempo para a Q6  ';
        input.dispatchEvent(new Event('input'));
        await flushPromises();
        document.body.querySelector<HTMLButtonElement>('[data-testid="student-comment-save"]')!.click();
        await flushPromises();

        expect(inertia.put).toHaveBeenCalledTimes(1);
        expect(inertia.put.mock.calls[0][0]).toBe('/instruments/i/students/enr-2/comment');
        expect(inertia.put.mock.calls[0][1]).toEqual({ body: 'Não teve tempo para a Q6', lock_version: 0 });
        expect(inertia.put.mock.calls[0][2]).toMatchObject({ preserveScroll: true, preserveState: true, only: [] });
    });

    it('«Apagar observação» envia o texto vazio com a versão do comentário e o ícone volta ao estado sem comentário', async () => {
        const wrapper = build();
        inertia.put.mockImplementation((_url: string, _data: unknown, options: { onSuccess?: () => void; onFinish?: () => void }) => {
            options.onSuccess?.();
            options.onFinish?.();
        });

        await triggers(wrapper)[0].trigger('click');
        await flushPromises();
        document.body.querySelector<HTMLButtonElement>('[data-testid="student-comment-delete"]')!.click();
        await flushPromises();

        expect(inertia.put.mock.calls[0][1]).toEqual({ body: '', lock_version: 2 });
        expect(triggers(wrapper)[0].attributes('aria-label')).toBe('Aluno 1 — adicionar observação');
    });

    it('um erro do servidor aparece no editor e o comentário não muda', async () => {
        const wrapper = build();
        inertia.put.mockImplementation((_url: string, _data: unknown, options: { onError?: (errors: Record<string, string>) => void; onFinish?: () => void }) => {
            options.onError?.({ body: 'O comentário foi alterado noutra janela.' });
            options.onFinish?.();
        });

        await triggers(wrapper)[0].trigger('click');
        await flushPromises();
        document.body.querySelector<HTMLButtonElement>('[data-testid="student-comment-save"]')!.click();
        await flushPromises();

        expect(document.body.textContent).toContain('O comentário foi alterado noutra janela.');
        expect(triggers(wrapper)[0].attributes('aria-label')).toBe('Aluno 1 — com observação');
    });
});

describe('instruments/Grid — comentário: descoberta, teclado e rascunho', () => {
    const inputOf = () => document.body.querySelector<HTMLTextAreaElement>('[data-testid="student-comment-input"]')!;
    const typeInto = async (value: string) => {
        inputOf().value = value;
        inputOf().dispatchEvent(new Event('input'));
        await flushPromises();
    };
    const draftKey = 'lapis:comment-draft:/instruments/i/students/enr-2/comment';

    beforeEach(() => {
        inertia.put.mockReset();
        fetchMock.mockReset();
        replyWithComment();
        vi.stubGlobal('fetch', fetchMock);
        window.sessionStorage.clear();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('o atalho Alt+A é anunciado nas células editáveis e não no ícone, que tem alvo de toque alargado', () => {
        const wrapper = build();
        const [, without] = triggers(wrapper);

        expect(without.attributes('aria-keyshortcuts')).toBeUndefined();
        expect(without.attributes('title')).toBeUndefined();
        expect(without.classes()).toContain('pointer-coarse:after:-inset-y-[15px]');
        expect(document.body.querySelector('[data-cell="1-0"]')!.getAttribute('aria-keyshortcuts')).toBe('Alt+A');
        wrapper.unmount();
    });

    it('sem edição as células não anunciam o atalho', () => {
        const wrapper = build({}, { can_edit: false });

        expect(document.body.querySelector('[data-cell="1-0"]')!.getAttribute('aria-keyshortcuts')).toBeNull();
        wrapper.unmount();
    });

    it('Ctrl+Alt+A (AltGr) e Alt+Shift+A não abrem o editor', async () => {
        const wrapper = build();
        const cell = document.body.querySelector<HTMLInputElement>('[data-cell="1-0"]')!;

        cell.focus();

        for (const modifiers of [{ ctrlKey: true, altKey: true }, { altKey: true, shiftKey: true }]) {
            const event = new KeyboardEvent('keydown', { key: 'a', code: 'KeyA', bubbles: true, cancelable: true, ...modifiers });

            cell.dispatchEvent(event);
            await flushPromises();
            expect(document.body.querySelector('[role="dialog"]')).toBeNull();
        }

        wrapper.unmount();
    });

    it('com a grelha não editável, Alt+A não abre nem previne o evento', async () => {
        const wrapper = build({}, { can_edit: false });
        const cell = document.body.querySelector<HTMLInputElement>('[data-cell="0-0"]')!;
        const event = new KeyboardEvent('keydown', { key: 'å', code: 'KeyA', altKey: true, bubbles: true, cancelable: true });

        cell.focus();
        cell.dispatchEvent(event);
        await flushPromises();

        expect(event.defaultPrevented).toBe(false);
        expect(document.body.querySelector('[role="dialog"]')).toBeNull();
        wrapper.unmount();
    });

    it('Alt+A abre o editor e previne o evento', async () => {
        const wrapper = build();
        const cell = document.body.querySelector<HTMLInputElement>('[data-cell="1-0"]')!;
        const event = new KeyboardEvent('keydown', { key: 'å', code: 'KeyA', altKey: true, bubbles: true, cancelable: true });

        cell.focus();
        cell.dispatchEvent(event);
        await flushPromises();

        expect(event.defaultPrevented).toBe(true);
        wrapper.unmount();
    });

    it('Alt+A numa célula abre o editor e, ao fechar com Esc, o foco volta à célula', async () => {
        const wrapper = build();
        const cell = document.body.querySelector<HTMLInputElement>('[data-cell="1-0"]')!;

        cell.focus();
        cell.dispatchEvent(new KeyboardEvent('keydown', { key: 'å', code: 'KeyA', altKey: true, bubbles: true, cancelable: true }));
        await flushPromises();

        expect(inputOf()).not.toBeNull();
        expect(document.body.textContent).toContain('Observações sobre Aluno 2');

        document.body.querySelector('[role="dialog"]')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        await flushPromises();
        await new Promise((resolve) => setTimeout(resolve, 50));

        expect(inputOf()).toBeNull();
        expect(document.activeElement).toBe(cell);
        // Escrever substitui: o conteúdo da célula fica selecionado, como ao entrar nela.
        expect(cell.selectionStart).toBe(0);
        expect(cell.selectionEnd).toBe(cell.value.length);
        wrapper.unmount();
    });

    it('Alt+A não abre o editor sobre uma célula com texto inválido: o foco fica na célula', async () => {
        const wrapper = build();
        const cell = document.body.querySelector<HTMLInputElement>('[data-cell="1-0"]')!;

        cell.focus();
        cell.value = 'abc';
        cell.dispatchEvent(new Event('input', { bubbles: true }));
        await flushPromises();
        cell.dispatchEvent(new KeyboardEvent('keydown', { key: 'å', code: 'KeyA', altKey: true, bubbles: true, cancelable: true }));
        await flushPromises();

        expect(inputOf()).toBeNull();
        expect(document.activeElement).toBe(cell);
        wrapper.unmount();
    });

    it('Alt+A não interfere com as outras teclas: Enter continua a descer de linha', async () => {
        build();
        const first = document.body.querySelector<HTMLInputElement>('[data-cell="0-0"]')!;
        const second = document.body.querySelector<HTMLInputElement>('[data-cell="1-0"]')!;

        first.focus();
        first.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', code: 'Enter', bubbles: true, cancelable: true }));
        await flushPromises();

        expect(document.activeElement).toBe(second);
        expect(document.body.querySelector('[role="dialog"]')).toBeNull();
    });

    it('Esc mantém o rascunho; ao reabrir é recuperado e o ícone fica cinzento-lápis', async () => {
        const wrapper = build();
        const [, without] = triggers(wrapper);

        await without.trigger('click');
        await flushPromises();
        await typeInto('Chegou atrasado');

        expect(JSON.parse(window.sessionStorage.getItem(draftKey)!).text).toBe('Chegou atrasado');
        expect(document.body.querySelector('[data-testid="student-comment-counter"]')!.textContent?.trim()).toMatch(/^15 \/ 10\s000$/);

        document.body.querySelector('[role="dialog"]')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        await flushPromises();

        expect(window.sessionStorage.getItem(draftKey)).not.toBeNull();
        expect(triggers(wrapper)[1].classes()).toContain('text-[#646C7E]');
        expect(triggers(wrapper)[1].attributes('aria-label')).toBe('Aluno 2 — rascunho de observação por guardar');
        // Outro ícone, não só outra cor.
        expect(triggers(wrapper)[1].find('svg').classes().join(' ')).toContain('message-square-dashed');

        await triggers(wrapper)[1].trigger('click');
        await flushPromises();

        expect(inputOf().value).toBe('Chegou atrasado');
        expect(document.body.textContent).toContain('Rascunho por guardar recuperado.');

        document.body.querySelector<HTMLButtonElement>('[data-testid="student-comment-discard-draft"]')!.click();
        await flushPromises();

        expect(inputOf().value).toBe('');
        expect(window.sessionStorage.getItem(draftKey)).toBeNull();
        wrapper.unmount();
    });

    it('aceita 10 000 caracteres: maxlength 10000, contador «n / 10 000» e rascunho recuperado igual', async () => {
        const wrapper = build();
        const long = ('Prosa «longa» – ação\u00a0à vista\t😀\n').repeat(500).slice(0, 10000);

        await triggers(wrapper)[1].trigger('click');
        await flushPromises();
        await typeInto(long);

        expect(inputOf().getAttribute('maxlength')).toBe('10000');
        expect(document.body.querySelector('[data-testid="student-comment-counter"]')!.textContent?.trim()).toMatch(/^10\s000 \/ 10\s000$/);
        expect(JSON.parse(window.sessionStorage.getItem(draftKey)!).text).toBe(long);

        document.body.querySelector('[role="dialog"]')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        await flushPromises();
        await triggers(wrapper)[1].trigger('click');
        await flushPromises();

        expect(inputOf().value).toBe(long);
        wrapper.unmount();
    });

    it('guardar com sucesso limpa o rascunho', async () => {
        inertia.put.mockImplementation((_url: string, _data: unknown, options: { onSuccess: () => void; onFinish: () => void }) => {
            options.onSuccess();
            options.onFinish();
        });
        const wrapper = build();

        await triggers(wrapper)[1].trigger('click');
        await flushPromises();
        await typeInto('Nota nova');
        expect(window.sessionStorage.getItem(draftKey)).not.toBeNull();

        document.body.querySelector<HTMLButtonElement>('[data-testid="student-comment-save"]')!.click();
        await flushPromises();

        expect(window.sessionStorage.getItem(draftKey)).toBeNull();
        wrapper.unmount();
    });

    it('Ctrl+Enter guarda', async () => {
        const wrapper = build();

        await triggers(wrapper)[1].trigger('click');
        await flushPromises();
        await typeInto('Rápido');
        inputOf().dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', ctrlKey: true, bubbles: true, cancelable: true }));
        await flushPromises();

        expect(inertia.put).toHaveBeenCalledTimes(1);
        expect(inertia.put.mock.calls[0][1]).toMatchObject({ body: 'Rápido' });
        expect(document.body.textContent).toContain('Ctrl+Enter guarda · Esc fecha sem perder o texto');
        wrapper.unmount();
    });

    it('o contador muda para aviso acima de 90 %', async () => {
        const wrapper = build();

        await triggers(wrapper)[1].trigger('click');
        await flushPromises();
        const counter = () => document.body.querySelector('[data-testid="student-comment-counter"]')!;

        await typeInto('a'.repeat(9000));
        expect(counter().className).not.toContain('amber');
        await typeInto('a'.repeat(9001));
        expect(counter().className).toContain('amber');
        wrapper.unmount();
    });

    it('o nome do aluno trunca em ecrãs pequenos e leva o nome completo no title', () => {
        build();
        const name = document.body.querySelector<HTMLElement>('span[title="Aluno 1"]')!;

        expect(name.className).toContain('max-w-[7rem]');
        expect(name.className).toContain('truncate');
        expect(name.className).toContain('sm:max-w-none');
    });

    it('com comentário e rascunho, o rótulo diz os dois', async () => {
        window.sessionStorage.setItem(
            'lapis:comment-draft:/instruments/i/students/enr-1/comment',
            JSON.stringify({ owner: '17:organization-a', text: 'Outra coisa', savedAt: new Date().toISOString(), baseLockVersion: 2 }),
        );
        const wrapper = build();
        await flushPromises();

        expect(triggers(wrapper)[0].attributes('aria-label')).toBe('Aluno 1 — com observação e rascunho por guardar');
        wrapper.unmount();
    });

    it('sem comentário o tooltip do ícone ensina o atalho', async () => {
        const wrapper = build();

        await triggers(wrapper)[1].trigger('focus');
        await flushPromises();

        expect(document.body.textContent).toContain('Adicionar observação (Alt+A numa célula da linha)');
        wrapper.unmount();
    });

    describe('rascunho e versão do comentário', () => {
        const key = 'lapis:comment-draft:/instruments/i/students/enr-1/comment';
        const draftOn = (baseLockVersion: number) =>
            window.sessionStorage.setItem(key, JSON.stringify({ owner: '17:organization-a', text: 'O meu rascunho', savedAt: new Date().toISOString(), baseLockVersion }));

        it('rascunho sobre a versão atual é recuperado', async () => {
            draftOn(2);
            const wrapper = build();

            await triggers(wrapper)[0].trigger('click');
            await flushPromises();

            expect(inputOf().value).toBe('O meu rascunho');
            expect(document.body.querySelector('[data-testid="student-comment-recovered"]')!.getAttribute('role')).toBe('status');
            expect(document.body.querySelector('[data-testid="student-comment-stale"]')).toBeNull();
            wrapper.unmount();
        });

        it('rascunho sobre uma versão mais antiga NÃO é aplicado: mostra o gravado e um aviso', async () => {
            draftOn(1);
            const wrapper = build();

            await triggers(wrapper)[0].trigger('click');
            await flushPromises();

            expect(inputOf().value).toBe('Apanhado a copiar na Q2');
            const notice = document.body.querySelector('[data-testid="student-comment-stale"]')!;
            expect(notice.getAttribute('role')).toBe('status');
            expect(notice.textContent).toContain('A observação foi alterada depois deste rascunho.');
            expect(document.body.querySelector('[data-testid="student-comment-use-draft"]')!.textContent).toContain('Usar o rascunho');

            // Guardar sem escolher envia o texto gravado, não o rascunho.
            document.body.querySelector<HTMLButtonElement>('[data-testid="student-comment-save"]')!.click();
            await flushPromises();
            expect(inertia.put.mock.calls[0][1]).toEqual({ body: 'Apanhado a copiar na Q2', lock_version: 2 });
            wrapper.unmount();
        });

        it('«Usar o rascunho» aplica-o, baseado na versão atual', async () => {
            draftOn(1);
            const wrapper = build();

            await triggers(wrapper)[0].trigger('click');
            await flushPromises();
            document.body.querySelector<HTMLButtonElement>('[data-testid="student-comment-use-draft"]')!.click();
            await flushPromises();

            expect(inputOf().value).toBe('O meu rascunho');
            expect(document.body.querySelector('[data-testid="student-comment-stale"]')).toBeNull();
            expect(JSON.parse(window.sessionStorage.getItem(key)!).baseLockVersion).toBe(2);
            wrapper.unmount();
        });

        it('«Descartar rascunho» no aviso apaga-o e mantém o texto gravado', async () => {
            draftOn(1);
            const wrapper = build();

            await triggers(wrapper)[0].trigger('click');
            await flushPromises();
            document.body.querySelector<HTMLButtonElement>('[data-testid="student-comment-discard-draft"]')!.click();
            await flushPromises();

            expect(inputOf().value).toBe('Apanhado a copiar na Q2');
            expect(window.sessionStorage.getItem(key)).toBeNull();
            wrapper.unmount();
        });
    });

    describe('durante a gravação', () => {
        it('o texto fica só de leitura, o diálogo não fecha com Esc e o rascunho escrito entretanto sobrevive', async () => {
            let finish: (() => void) | null = null;
            inertia.put.mockImplementation((_url: string, _data: unknown, options: { onSuccess: () => void; onFinish: () => void }) => {
                finish = () => {
                    options.onSuccess();
                    options.onFinish();
                };
            });
            const wrapper = build();

            await triggers(wrapper)[1].trigger('click');
            await flushPromises();
            await typeInto('Enviado');
            document.body.querySelector<HTMLButtonElement>('[data-testid="student-comment-save"]')!.click();
            await flushPromises();

            expect(inputOf().readOnly).toBe(true);
            expect(inputOf().getAttribute('aria-busy')).toBe('true');

            document.body.querySelector('[role="dialog"]')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
            await flushPromises();
            expect(document.body.querySelector('[role="dialog"]')).not.toBeNull();

            // Se, apesar do readonly, o texto mudou antes da resposta, o rascunho novo não se perde.
            inputOf().readOnly = false;
            await typeInto('Enviado e mais');
            finish!();
            await flushPromises();

            expect(JSON.parse(window.sessionStorage.getItem('lapis:comment-draft:/instruments/i/students/enr-2/comment')!).text).toBe('Enviado e mais');
            wrapper.unmount();
        });
    });
});

describe('instruments/Grid — Alt+A com a observação ainda por ler', () => {
    const withScore = { scores: [{ enrollment_id: 1, instrument_item_id: 100, result_state: 'assessed', points_earned: 3, state_reason: null, lock_version: 1 }] };

    beforeEach(() => {
        inertia.put.mockReset();
        inertia.post.mockReset();
        fetchMock.mockReset();
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        document.body.innerHTML = '';
        window.localStorage.clear();
    });

    /** Escreve como o teclado escreveria: no elemento com o foco, se aceitar texto. */
    function typeDigitWhereFocused(): void {
        const focused = document.activeElement;

        if (focused instanceof HTMLInputElement || focused instanceof HTMLTextAreaElement) {
            focused.value = `${focused.value}1`;
            focused.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    for (const [label, reply] of [
        ['pendente', () => new Promise(() => {})],
        ['falhada', () => Promise.resolve({ ok: false, status: 500, json: () => Promise.resolve({}) })],
    ] as const) {
        it(`com a leitura ${label}, o foco fica dentro do diálogo e escrever um dígito não muda a nota`, async () => {
            fetchMock.mockImplementation(reply);
            const wrapper = build({}, withScore);
            const cell = document.body.querySelector<HTMLInputElement>('[data-cell="0-0"]')!;
            const before = cell.value;

            cell.focus();
            cell.dispatchEvent(new KeyboardEvent('keydown', { key: 'å', code: 'KeyA', altKey: true, bubbles: true, cancelable: true }));
            await flushPromises();
            await new Promise((resolve) => setTimeout(resolve, 0));
            await flushPromises();

            const dialog = document.body.querySelector('[role="dialog"]');
            expect(dialog).not.toBeNull();
            // O foco espera no próprio diálogo, que tem nome (o título), e nunca na célula por trás.
            expect(document.activeElement).toBe(dialog);
            expect(dialog!.getAttribute('aria-labelledby')).toBeTruthy();
            expect(document.activeElement).not.toBe(cell);

            typeDigitWhereFocused();
            await flushPromises();
            await new Promise((resolve) => setTimeout(resolve, 50));

            expect(cell.value).toBe(before);
            expect(inertia.post).not.toHaveBeenCalled();
            wrapper.unmount();
        });
    }

    it('quando o texto chega, o foco passa para a caixa de texto', async () => {
        let resolve: (value: unknown) => void = () => {};
        fetchMock.mockImplementation(() => new Promise((done) => (resolve = done)));
        const wrapper = build({}, withScore);
        const cell = document.body.querySelector<HTMLInputElement>('[data-cell="0-0"]')!;

        cell.focus();
        cell.dispatchEvent(new KeyboardEvent('keydown', { key: 'å', code: 'KeyA', altKey: true, bubbles: true, cancelable: true }));
        await flushPromises();
        resolve({ ok: true, json: () => Promise.resolve({ body: 'Texto gravado', lock_version: 2 }) });
        await flushPromises();
        await new Promise((done) => setTimeout(done, 0));
        await flushPromises();

        expect(document.activeElement).toBe(document.body.querySelector('[data-testid="student-comment-input"]'));
        wrapper.unmount();
    });
});

