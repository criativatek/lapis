import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import UnsavedFormsGuard from '@/components/UnsavedFormsGuard.vue';
import { resetUnsavedFormsForTests } from '@/composables/useUnsavedForms';
import type { InertiaFake } from '@/testing/inertiaFake';
import Grid from './Grid.vue';

/**
 * SAIR DA GRELHA SEM PERDER NOTAS (N1, revisão crítica de 25/12/2026).
 *
 * Antes: quem saía menos de três segundos depois de escrever, ou com a célula em edição,
 * deixava as notas só no rascunho deste browser — sem aviso e sem gravação no servidor.
 * Agora a saída grava primeiro e só depois segue; se não puder gravar, pergunta a guarda
 * de sempre da aplicação.
 */

type PostOptions = {
    onSuccess: (page: unknown) => void;
    onError: (errors: Record<string, string>) => void;
    onFinish: () => void;
};

type PostCall = { url: string; data: { cells: Record<string, unknown>[]; autosave: boolean }; options: PostOptions };

const inertia = vi.hoisted(() => ({
    fake: null as unknown,
    posts: [] as PostCall[],
    puts: [] as Array<{ url: string; data: unknown; options: PostOptions }>,
    formPosts: [] as Array<{ url: string; options: PostOptions }>,
    page: {
        props: {
            auth: {
                user: { id: 17 },
                organization: { ulid: 'organization-a' },
            },
        },
    },
}));

vi.mock('@inertiajs/vue3', async () => {
    const { createInertiaFake } = await import('@/testing/inertiaFake');
    const fake = createInertiaFake();

    inertia.fake = fake;

    return {
        Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
        Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
        router: {
            on: fake.router.on,
            visit: fake.router.visit,
            // O pedido das notas passa pelo `before`, como no Inertia, e o teste faz de servidor.
            post: (url: string, data: PostCall['data'], options: PostOptions) => {
                if (fake.fireBefore('post', url, { data })) {
                    inertia.posts.push({ url, data, options });
                }
            },
            put: (url: string, data: unknown, options: PostOptions) => {
                if (fake.fireBefore('put', url, { data })) {
                    inertia.puts.push({ url, data, options });
                }
            },
        },
        useForm: () => ({
            reason: '',
            errors: {},
            processing: false,
            reset: vi.fn(),
            clearErrors: vi.fn(),
            post: (url: string, options: PostOptions) => {
                if (fake.fireBefore('post', url, {})) {
                    inertia.formPosts.push({ url, options });
                }
            },
        }),
        usePage: () => inertia.page,
    };
});

function fake(): InertiaFake {
    return inertia.fake as InertiaFake;
}

const item = {
    id: 31,
    code: 'Q1',
    label: 'Questão 1',
    points_possible: 20,
    is_bonus: false,
    domains: [{ domain_id: 4, name: 'Conhecimento', percent: 100 }],
};

function props() {
    return {
        instrument: {
            ulid: 'instrument-a',
            title: 'Teste',
            applied_on: '2026-08-24',
            status_label: 'Em correção',
            is_completed: false,
            can_complete: false,
            pending_count: 1,
            applicable_count: 1,
            completed_count: 0,
            completed_at: null,
            pending_students: ['Aluno Teste'],
            status: 'applied',
            cancellation_reason: null,
            total_points: 20,
            class_label: '7.º A',
            class_ulid: 'class-a',
            period: '1.º período',
        },
        items: [item],
        students: [{
            enrollment_id: 11,
            name: 'Aluno Teste',
            photo_url: null,
            class_number: 1,
            enrolled_on: '2026-01-01',
            is_late_entry: false,
            joined_after_instrument: false,
        }],
        scores: [{
            enrollment_id: 11,
            instrument_item_id: 31,
            result_state: 'pending',
            points_earned: null,
            state_reason: null,
            lock_version: 7,
        }],
        states: [
            { value: 'pending', label: 'Por avaliar', carries_value: false, resolves: false },
            { value: 'assessed', label: 'Avaliado', carries_value: true, resolves: true },
            { value: 'absent', label: 'Faltou', carries_value: false, resolves: true },
        ],
        scaleBands: [
            { label: 'Insuficiente', band_min: '0', band_max: '49.4', sequence: 1, is_negative: true },
            { label: 'Suficiente', band_min: '49.5', band_max: '100', sequence: 2, is_negative: false },
        ],
        official: {
            status: 'official' as 'official' | 'provisional',
            label: 'Desempenho por domínio',
            threshold: '49.5' as string | null,
            domains: [{ key: 'd4', id: 4, name: 'Conhecimento' }],
            students: {
                11: {
                    status: 'classified',
                    status_label: 'Classificado',
                    global: { value: '72.4', value_precise: null as string | null, exact: '72.399123', band: { key: 'suf', code: 'Suf', label: 'Suficiente', sequence: 2, is_negative: false }, below_threshold: false, is_partial: false },
                    weighted: { value: '72.4', value_precise: null as string | null, exact: '72.399123', band: { key: 'suf', code: 'Suf', label: 'Suficiente', sequence: 2, is_negative: false }, below_threshold: false, is_partial: false },
                    domains: {
                        d4: { value: '72.4', value_precise: null as string | null, exact: '72.399123', band: { key: 'suf', code: 'Suf', label: 'Suficiente', sequence: 2, is_negative: false }, below_threshold: false, is_partial: false },
                    },
                },
            },
        },
    };
}

function resolveSaved(call: PostCall, lockVersion: number): void {
    call.options.onSuccess({
        flash: {
            scoreSaveResult: {
                written: call.data.cells.length,
                versions: call.data.cells.map((cell) => ({ enrollment_id: cell.enrollment_id, instrument_item_id: cell.instrument_item_id, lock_version: lockVersion })),
                stale: [],
            },
        },
    });
    call.options.onFinish();
}

function rejected(call: PostCall, errors: Record<string, string>): void {
    call.options.onError(errors);
    call.options.onFinish();
}

/** Ajustes ao elemento para um teste (p. ex. «pode concluir»). */
let instrumentOverride: Record<string, unknown> = {};

const Shell = defineComponent({
    setup() {
        return () => {
            const base = props();

            return h('div', [h(Grid, { ...base, instrument: { ...base.instrument, ...instrumentOverride } }), h(UnsavedFormsGuard)]);
        };
    },
});

function dialogText(): string {
    return (document.body.querySelector('[data-testid="unsaved-changes-dialog"]')?.textContent ?? '').replace(/\s+/g, ' ').trim();
}

async function settle(): Promise<void> {
    await flushPromises();
    await nextTick();
    await flushPromises();
}

function leaveTo(url = '/classes/class-a'): boolean {
    return fake().router.visit(url);
}

function beforeUnload(): Event {
    const event = new Event('beforeunload', { cancelable: true });

    window.dispatchEvent(event);

    return event;
}

describe('instruments/Grid — sair sem perder notas (N1)', () => {
    let wrapper: VueWrapper;

    beforeEach(() => {
        vi.useFakeTimers();
        resetUnsavedFormsForTests();
        fake().reset();
        inertia.posts.length = 0;
        inertia.puts.length = 0;
        inertia.formPosts.length = 0;
        instrumentOverride = {};
        localStorage.clear();
        Object.defineProperty(navigator, 'onLine', { configurable: true, value: true });
        wrapper = mount(Shell, { attachTo: document.body });
    });

    afterEach(() => {
        wrapper.unmount();
        document.body.innerHTML = '';
        vi.restoreAllMocks();
        vi.useRealTimers();
    });

    async function typePoints(points: string, leave = true): Promise<void> {
        const input = wrapper.get('input[data-cell="0-0"]');

        await input.setValue(points);

        if (leave) {
            await input.trigger('blur');
        }
    }

    it('sem nada por guardar, a navegação segue sem perguntas nem pedidos', async () => {
        expect(leaveTo()).toBe(true);
        expect(inertia.posts).toHaveLength(0);
        expect(beforeUnload().defaultPrevented).toBe(false);
    });

    it('sair um segundo depois de escrever grava já e só depois segue', async () => {
        await typePoints('13');
        await vi.advanceTimersByTimeAsync(1000);

        expect(leaveTo()).toBe(false);
        expect(inertia.posts).toHaveLength(1);
        expect(inertia.posts[0].url).toBe('/instruments/instrument-a/scores');
        expect(inertia.posts[0].data.cells[0]).toMatchObject({ points_earned: 13, result_state: 'assessed' });
        await nextTick();
        expect(wrapper.get('[data-testid="autosave-status"]').text()).toBe('A guardar…');
        expect(fake().visits).toHaveLength(0);

        resolveSaved(inertia.posts[0], 8);
        await settle();

        expect(fake().visits.map((visit) => visit.url)).toEqual([expect.stringContaining('/classes/class-a')]);
        expect(dialogText()).toBe('');
    });

    it('com a célula ainda em edição, a nota também vai — a automática deixá-la-ia de fora', async () => {
        await typePoints('9', false);

        expect(leaveTo()).toBe(false);
        expect(inertia.posts).toHaveLength(1);
        expect(inertia.posts[0].data.cells[0]).toMatchObject({ points_earned: 9 });

        resolveSaved(inertia.posts[0], 8);
        await settle();

        expect(fake().visits).toHaveLength(1);
    });

    it('a meio de uma gravação automática, espera por ela e não a interrompe', async () => {
        await typePoints('13');
        await vi.advanceTimersByTimeAsync(3000);
        expect(inertia.posts).toHaveLength(1);

        expect(leaveTo()).toBe(false);
        expect(inertia.posts).toHaveLength(1);

        resolveSaved(inertia.posts[0], 8);
        await settle();

        expect(inertia.posts).toHaveLength(1);
        expect(fake().visits).toHaveLength(1);
    });

    it('se o servidor recusar, não sai: pergunta a guarda de sempre, e a nota continua por guardar', async () => {
        await typePoints('13');

        expect(leaveTo()).toBe(false);
        rejected(inertia.posts[0], { cells: 'A correção está fechada.' });
        await settle();

        expect(fake().visits).toHaveLength(0);
        expect(dialogText()).toContain('Tem alterações por guardar');
        expect(dialogText()).toContain('Grelha de correção');
        expect(wrapper.get('[data-testid="autosave-status"]').text()).toBe('Não foi possível guardar.');
    });

    it('se o pedido não chegar a lado nenhum (sessão expirada, erro do servidor), também pergunta', async () => {
        await typePoints('13');

        expect(leaveTo()).toBe(false);
        inertia.posts[0].options.onFinish();
        await settle();

        expect(fake().visits).toHaveLength(0);
        expect(dialogText()).toContain('Tem alterações por guardar');
    });

    it('sem ligação não tenta: pergunta logo', async () => {
        Object.defineProperty(navigator, 'onLine', { configurable: true, value: false });
        window.dispatchEvent(new Event('offline'));
        await typePoints('13');

        expect(leaveTo()).toBe(false);
        await settle();

        expect(inertia.posts).toHaveLength(0);
        expect(dialogText()).toContain('Tem alterações por guardar');
    });

    it('com uma nota acima da cotação, pergunta em vez de gravar', async () => {
        await typePoints('25');

        expect(leaveTo()).toBe(false);
        await settle();

        expect(inertia.posts).toHaveLength(0);
        expect(dialogText()).toContain('Grelha de correção');
    });

    it('fechar ou recarregar o separador grava já e pede a proteção do browser', async () => {
        await typePoints('13', false);

        expect(beforeUnload().defaultPrevented).toBe(true);
        expect(inertia.posts).toHaveLength(1);
        expect(inertia.posts[0].data.cells[0]).toMatchObject({ points_earned: 13 });
    });

    it('a gravação da própria grelha nunca é interrogada', async () => {
        await typePoints('13');
        await vi.advanceTimersByTimeAsync(3000);

        expect(inertia.posts).toHaveLength(1);
        expect(dialogText()).toBe('');
    });

    function button(testid: string): HTMLButtonElement | null {
        return document.body.querySelector(`[data-testid="${testid}"]`);
    }

    /** O «voltar» do browser: o Inertia nunca o vê pelo `before`, só pelo `popstate`. */
    function pressBack(): { go: ReturnType<typeof vi.spyOn>; inertiaSaw: () => boolean } {
        const go = vi.spyOn(window.history, 'go').mockImplementation(() => {});
        let saw = false;
        const inertiaListener = (): void => {
            saw = true;
        };

        window.addEventListener('popstate', inertiaListener);
        window.dispatchEvent(new PopStateEvent('popstate', { state: null }));
        window.removeEventListener('popstate', inertiaListener);

        return { go, inertiaSaw: () => saw };
    }

    /** O `popstate` da reposição do endereço que a grelha pediu (o browser responde ao `go`). */
    async function restoreArrives(): Promise<void> {
        window.dispatchEvent(new PopStateEvent('popstate', { state: null }));
        await vi.advanceTimersByTimeAsync(0);
    }

    it('«voltar» meio segundo depois de escrever: trava o passo, grava, e só então volta', async () => {
        await typePoints('13', false);
        await vi.advanceTimersByTimeAsync(500);

        const back = pressBack();

        expect(back.inertiaSaw()).toBe(false);
        // Repõe o endereço da grelha (um passo para a frente) e só grava depois de reposto.
        expect(back.go).toHaveBeenCalledWith(1);
        expect(inertia.posts).toHaveLength(0);

        await restoreArrives();
        expect(inertia.posts).toHaveLength(1);
        expect(inertia.posts[0].data.cells[0]).toMatchObject({ points_earned: 13 });

        resolveSaved(inertia.posts[0], 8);
        await settle();

        // Gravado: repete o «voltar».
        expect(back.go).toHaveBeenLastCalledWith(-1);
        expect(dialogText()).toBe('');
    });

    it('«voltar» com a gravação recusada: pergunta, e «Sair sem guardar» repete o passo', async () => {
        await typePoints('13');

        const back = pressBack();

        await restoreArrives();
        rejected(inertia.posts[0], { cells: 'A correção está fechada.' });
        await settle();

        expect(back.go).toHaveBeenCalledTimes(1);
        expect(dialogText()).toContain('Grelha de correção');

        button('unsaved-leave')!.click();
        await settle();

        expect(back.go).toHaveBeenLastCalledWith(-1);
    });

    it('se a reposição do endereço nunca responder, grava na mesma ao fim de um segundo', async () => {
        await typePoints('13');
        pressBack();

        await vi.advanceTimersByTimeAsync(999);
        expect(inertia.posts).toHaveLength(0);

        await vi.advanceTimersByTimeAsync(50);
        expect(inertia.posts).toHaveLength(1);
    });

    it('«voltar» sem nada por guardar não é travado', async () => {
        const back = pressBack();

        expect(back.inertiaSaw()).toBe(true);
        expect(back.go).not.toHaveBeenCalled();
    });

    it('texto inválido numa caixa: pergunta, e «Guardar e continuar» não sai sem guardar', async () => {
        await typePoints('1a');

        expect(leaveTo()).toBe(false);
        await settle();
        expect(dialogText()).toContain('Grelha de correção');

        button('unsaved-save')!.click();
        await settle();

        expect(inertia.posts).toHaveLength(0);
        expect(fake().visits).toHaveLength(0);
    });

    it('uma célula válida que passa a inválida não leva o último valor válido na automática', async () => {
        const input = wrapper.get('input[data-cell="0-0"]');

        await input.setValue('13');
        await input.setValue('13x');
        await input.trigger('blur');
        wrapper.get('[data-testid="grid-scroll"]').element.dispatchEvent(new FocusEvent('focusout', { bubbles: true, relatedTarget: null }));
        await vi.advanceTimersByTimeAsync(3000);

        expect(inertia.posts).toHaveLength(0);
    });

    it('com o «Conteúdo» a gravar, as notas esperam por ele em vez de o interromper', async () => {
        const content = wrapper.get('[data-testid="content-input"]');

        await content.setValue('Inferências');
        await content.trigger('blur');
        expect(inertia.puts).toHaveLength(1);

        await typePoints('13');
        await vi.advanceTimersByTimeAsync(3000);
        expect(inertia.posts).toHaveLength(0);

        inertia.puts[0].options.onFinish();
        await vi.advanceTimersByTimeAsync(200);

        expect(inertia.posts).toHaveLength(1);
    });

    it('uma gravação interrompida por outro pedido volta a ficar marcada', async () => {
        await typePoints('13');
        await vi.advanceTimersByTimeAsync(3000);
        expect(inertia.posts).toHaveLength(1);

        (inertia.posts[0].options as PostOptions & { onCancel: () => void }).onCancel();
        inertia.posts[0].options.onFinish();
        await vi.advanceTimersByTimeAsync(3000);

        expect(inertia.posts).toHaveLength(2);
    });

    it('uma célula alterada noutro sítio durante a gravação de saída: pergunta em vez de sair', async () => {
        await typePoints('13');

        expect(leaveTo()).toBe(false);
        inertia.posts[0].options.onSuccess({
            flash: {
                scoreSaveResult: {
                    written: 0,
                    versions: [],
                    stale: [{ enrollment_id: 11, instrument_item_id: 31, result_state: 'assessed', points_earned: 9, state_reason: null, lock_version: 9 }],
                },
            },
        });
        inertia.posts[0].options.onFinish();
        await settle();

        expect(fake().visits).toHaveLength(0);
        // Sem o diálogo genérico: o que se escreveu já foi substituído; diz-se o quê.
        expect(dialogText()).toBe('');
        expect(blockedText()).toContain('Não saiu da grelha');
        expect(wrapper.get('[data-testid="stale-notice"]').text()).toContain('Aluno Teste (Q1): escreveu 13; está 9.');

        button('blocked-exit-stay')!.click();
        await settle();
        expect(blockedText()).toBe('');
        // Visto o aviso, sair de novo já não é travado.
        expect(leaveTo()).toBe(true);
    });

    function blockedText(): string {
        return (document.body.querySelector('[data-testid="blocked-exit-dialog"]')?.textContent ?? '').replace(/\s+/g, ' ').trim();
    }

    function resolveStale(call: PostCall): void {
        call.options.onSuccess({
            flash: {
                scoreSaveResult: {
                    written: 0,
                    versions: [],
                    stale: [{ enrollment_id: 11, instrument_item_id: 31, result_state: 'assessed', points_earned: 9, state_reason: null, lock_version: 9 }],
                },
            },
        });
        call.options.onFinish();
    }

    it.each([
        ['/logout', 'A sessão não terminou', 'Terminar sessão mesmo assim'],
        ['/organizations/switch', 'A mudança não foi feita', 'Mudar mesmo assim'],
    ])('um conflito que trava %s diz que não aconteceu, e deixa fazê-lo mesmo assim', async (path, title, leave) => {
        const scroll = vi.fn();

        HTMLElement.prototype.scrollIntoView = scroll;
        await typePoints('13');
        expect(fake().router.post(path)).toBe(false);
        resolveStale(inertia.posts[0]);
        await settle();

        expect(blockedText()).toContain(title);
        expect(blockedText()).toContain('escreveu 13; está 9.');
        expect(wrapper.get('[data-testid="stale-notice"]').text()).toContain(title);
        expect(scroll).toHaveBeenCalled();
        expect(fake().visits).toHaveLength(0);

        expect(button('blocked-exit-leave')!.textContent).toContain(leave);
        button('blocked-exit-leave')!.click();
        await settle();

        expect(fake().visits.map((visit) => visit.url)).toEqual([expect.stringContaining(path)]);
        delete (HTMLElement.prototype as { scrollIntoView?: unknown }).scrollIntoView;
    });

    it('o diálogo de sempre, num terminar sessão, diz que a sessão não terminou', async () => {
        await typePoints('25');
        fake().router.post('/logout');
        await settle();

        expect(dialogText()).toContain('a sessão não terminou');
    });

    it('«Guardar e continuar» que acaba em conflito diz que a sessão não terminou', async () => {
        await typePoints('13');
        fake().router.post('/logout');
        rejected(inertia.posts[0], { cells: 'Falhou.' });
        await settle();

        button('unsaved-save')!.click();
        await settle();
        resolveStale(inertia.posts[1]);
        await settle();

        expect(blockedText()).toContain('A sessão não terminou');
        expect(fake().visits).toHaveLength(0);
    });

    it('a linha do conflito sai quando a célula volta a ser gravada', async () => {
        await typePoints('13');
        await vi.advanceTimersByTimeAsync(3000);
        resolveStale(inertia.posts[0]);
        await settle();
        expect(wrapper.find('[data-testid="stale-notice"]').exists()).toBe(true);

        await typePoints('13');
        await vi.advanceTimersByTimeAsync(3000);
        resolveSaved(inertia.posts[1], 10);
        await settle();

        expect(wrapper.find('[data-testid="stale-notice"]').exists()).toBe(false);
    });

    it('concluir com uma gravação da página a caminho: espera, e o diálogo fecha-se ao concluir', async () => {
        wrapper.unmount();
        document.body.innerHTML = '';
        instrumentOverride = { can_complete: true, pending_count: 0 };
        wrapper = mount(Shell, { attachTo: document.body });

        const content = wrapper.get('[data-testid="content-input"]');

        await content.setValue('Inferências');
        await content.trigger('blur');
        await wrapper.findAll('button').find((candidate) => candidate.text() === 'Concluir correção')!.trigger('click');
        await settle();

        const confirm = [...document.body.querySelectorAll<HTMLButtonElement>('[role="dialog"] button')].find((candidate) => candidate.textContent?.trim() === 'Concluir correção')!;

        confirm.click();
        await settle();
        expect(inertia.posts).toHaveLength(0);

        // Confirmado: nada no diálogo promete um «Cancelar» que já não cancela (R3).
        const dialog = document.body.querySelector('[role="dialog"]')!;
        const buttons = [...dialog.querySelectorAll('button')];

        expect(buttons.map((candidate) => [candidate.textContent?.trim(), candidate.disabled])).toEqual([
            ['Cancelar', true],
            ['Concluir correção', true],
        ]);

        expect(dialog.textContent).toContain('A guardar as notas…');

        dialog.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        await settle();
        expect(document.body.querySelector('[role="dialog"]')).not.toBeNull();

        inertia.puts[0].options.onFinish();
        await vi.advanceTimersByTimeAsync(200);

        expect(inertia.posts.map((call) => call.url)).toEqual(['/instruments/instrument-a/complete']);

        const options = inertia.posts[0].options as PostOptions & { onStart: () => void };

        options.onStart();
        options.onSuccess({ flash: {} });
        options.onFinish();
        await settle();
        await vi.advanceTimersByTimeAsync(500);

        expect(document.body.querySelector('[role="dialog"]')).toBeNull();
    });

    it('concluir com a gravação das notas recusada: o diálogo de conclusão volta a ficar utilizável', async () => {
        wrapper.unmount();
        document.body.innerHTML = '';
        instrumentOverride = { can_complete: true, pending_count: 0 };
        wrapper = mount(Shell, { attachTo: document.body });

        const content = wrapper.get('[data-testid="content-input"]');

        await content.setValue('Inferências');
        await content.trigger('blur');

        const open = async (): Promise<HTMLButtonElement> => {
            await wrapper.findAll('button').find((candidate) => candidate.text() === 'Concluir correção')!.trigger('click');
            await settle();

            return [...document.body.querySelectorAll<HTMLButtonElement>('[role="dialog"] button')].find((candidate) => candidate.textContent?.trim() === 'Concluir correção')!;
        };

        (await open()).click();
        await settle();
        // Sem ligação a meio da espera: as notas escritas entretanto não vão, e a guarda pergunta.
        Object.defineProperty(navigator, 'onLine', { configurable: true, value: false });
        window.dispatchEvent(new Event('offline'));
        await typePoints('13');
        inertia.puts[0].options.onFinish();
        await vi.advanceTimersByTimeAsync(200);
        await settle();
        expect(dialogText()).toContain('a correção não foi concluída');

        button('unsaved-stay')!.click();
        await settle();
        expect(inertia.posts).toHaveLength(0);

        // «Ficar» não deixa o ecrã preso em «ocupado».
        Object.defineProperty(navigator, 'onLine', { configurable: true, value: true });
        window.dispatchEvent(new Event('online'));
        await vi.advanceTimersByTimeAsync(5000);
        resolveSaved(inertia.posts[0], 8);
        await settle();
        expect((await open()).disabled).toBe(false);
    });

    function dialogButton(text: string): HTMLButtonElement {
        return [...document.body.querySelectorAll<HTMLButtonElement>('[role="dialog"] button')].find((candidate) => candidate.textContent?.trim() === text)!;
    }

    async function openFromPage(text: string): Promise<void> {
        await wrapper.findAll('button').find((candidate) => candidate.text() === text)!.trigger('click');
        await settle();
    }

    function remount(override: Record<string, unknown>): void {
        wrapper.unmount();
        document.body.innerHTML = '';
        instrumentOverride = override;
        wrapper = mount(Shell, { attachTo: document.body });
    }

    async function pressEscape(): Promise<void> {
        document.body.querySelector('[role="dialog"]')!.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        await settle();
    }

    it('um conflito durante a espera de «Concluir correção» não deixa o diálogo preso em «ocupado»', async () => {
        remount({ can_complete: true, pending_count: 0 });
        const content = wrapper.get('[data-testid="content-input"]');

        await content.setValue('Inferências');
        await content.trigger('blur');
        await openFromPage('Concluir correção');
        dialogButton('Concluir correção').click();
        await settle();
        await typePoints('13');
        inertia.puts[0].options.onFinish();
        await vi.advanceTimersByTimeAsync(200);
        resolveStale(inertia.posts[0]);
        await settle();
        expect(blockedText()).toContain('A correção não foi concluída');

        button('blocked-exit-stay')!.click();
        await settle();
        await openFromPage('Concluir correção');

        expect(dialogButton('Concluir correção').disabled).toBe(false);
        expect(dialogButton('Cancelar').disabled).toBe(false);
        expect(button('saving-before-send')).toBeNull();
    });

    it('«Anular elemento»: ocupado desde a confirmação e livre quando o pedido acaba', async () => {
        remount({ can_cancel: true });
        const content = wrapper.get('[data-testid="content-input"]');

        await content.setValue('Inferências');
        await content.trigger('blur');
        await openFromPage('Anular elemento de avaliação');

        const submit = (): HTMLButtonElement => document.body.querySelector<HTMLButtonElement>('[role="dialog"] button[type="submit"]')!;

        submit().form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await settle();

        // À espera das notas: nada parte, o botão e o Esc ficam sem efeito.
        expect(inertia.formPosts).toHaveLength(0);
        expect(submit().disabled).toBe(true);
        expect(button('saving-before-send')).not.toBeNull();
        await pressEscape();
        expect(submit()).not.toBeNull();

        inertia.puts[0].options.onFinish();
        await vi.advanceTimersByTimeAsync(200);
        await settle();

        expect(inertia.formPosts.map((call) => call.url)).toEqual(['/instruments/instrument-a/cancel']);
        expect(submit().disabled).toBe(true);
        expect(button('saving-before-send')).toBeNull();

        // O pedido falhou (sem onSuccess): o diálogo continua aberto e volta a ficar utilizável.
        inertia.formPosts[0].options.onFinish();
        await settle();

        expect(submit().disabled).toBe(false);
        await pressEscape();
        expect(document.body.querySelector('[role="dialog"]')).toBeNull();
    });

    it('um conflito durante a espera de «Anular elemento» fecha o diálogo de anular: fica só o do conflito', async () => {
        remount({ can_cancel: true });
        const content = wrapper.get('[data-testid="content-input"]');

        await content.setValue('Inferências');
        await content.trigger('blur');
        await openFromPage('Anular elemento de avaliação');
        document.body
            .querySelector<HTMLButtonElement>('[role="dialog"] button[type="submit"]')!
            .form!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await settle();
        await typePoints('13');
        inertia.puts[0].options.onFinish();
        await vi.advanceTimersByTimeAsync(200);
        resolveStale(inertia.posts[0]);
        await settle();

        expect(blockedText()).toContain('O elemento não foi anulado');
        expect(inertia.formPosts).toHaveLength(0);
        expect(document.body.querySelector('#cancel-reason')).toBeNull();
    });

    /**
     * Um histórico a sério, com endereços: o `go` muda o endereço e responde com um `popstate`;
     * fora dos limites não faz nada. O que o Inertia chega a ver fica em `seen`.
     */
    function browserHistory(entries: string[]) {
        let index = 0;
        const seen: string[] = [];
        const show = (): void => window.history.replaceState(null, '', entries[index]);
        const inertiaListener = (): void => {
            seen.push(window.location.pathname);
        };
        const arrive = (): void => {
            show();
            window.dispatchEvent(new PopStateEvent('popstate', { state: null }));
        };

        show();
        window.addEventListener('popstate', inertiaListener);
        vi.spyOn(window.history, 'go').mockImplementation((delta = 0) => {
            if (entries[index + delta] !== undefined) {
                index += delta;
                setTimeout(arrive, 0);
            }
        });

        return {
            seen,
            forward: (): void => {
                index++;
                arrive();
            },
            stop: (): void => {
                window.removeEventListener('popstate', inertiaListener);
                window.history.replaceState(null, '', '/');
            },
        };
    }

    it.each([
        ['no fim do histórico', ['/', '/dashboard']],
        ['com mais uma entrada à frente', ['/', '/dashboard', '/classes']],
    ])('sem a Navigation API, «avançar» %s grava a partir da grelha e acaba no destino pedido', async (_, entries) => {
        const browser = browserHistory(entries);

        await typePoints('6', false);
        browser.forward();
        await vi.advanceTimersByTimeAsync(1100);
        await vi.advanceTimersByTimeAsync(100);

        // O pedido parte com o endereço da grelha: é para lá que o servidor responde.
        expect(inertia.posts).toHaveLength(1);
        expect(window.location.pathname).toBe('/');
        expect(browser.seen).toEqual([]);

        resolveSaved(inertia.posts[0], 8);
        await settle();
        await vi.advanceTimersByTimeAsync(200);

        expect(window.location.pathname).toBe('/dashboard');
        expect(browser.seen).toEqual(['/dashboard']);
        browser.stop();
    });

    it('com o browser noutro endereço, a automática não envia nada', async () => {
        const browser = browserHistory(['/', '/dashboard']);

        await typePoints('6');
        await vi.advanceTimersByTimeAsync(2900);
        browser.forward();
        await vi.advanceTimersByTimeAsync(200);

        expect(inertia.posts).toHaveLength(0);
        browser.stop();
    });

    it('um POST que sai (terminar a sessão) com uma nota acima da cotação pergunta', async () => {
        await typePoints('25');

        expect(fake().router.post('/logout')).toBe(false);
        await settle();

        expect(fake().visits).toHaveLength(0);
        expect(dialogText()).toContain('Tem alterações por guardar');

        button('unsaved-leave')!.click();
        await settle();

        expect(fake().visits.map((visit) => [visit.method, visit.url])).toEqual([['post', expect.stringContaining('/logout')]]);
    });

    it('trocar de organização com texto inválido numa caixa pergunta', async () => {
        await typePoints('1a');

        expect(fake().router.post('/organizations/switch', { organization: 'x' })).toBe(false);
        await settle();

        expect(dialogText()).toContain('Grelha de correção');
    });

    it('um POST que sai com notas que se podem gravar grava primeiro e depois segue', async () => {
        await typePoints('13');

        expect(fake().router.post('/logout')).toBe(false);
        expect(inertia.posts).toHaveLength(1);

        resolveSaved(inertia.posts[0], 8);
        await settle();

        expect(fake().visits.map((visit) => visit.method)).toEqual(['post']);
    });

    it('texto inválido trava «Concluir correção», mesmo sem nada por guardar', async () => {
        await typePoints('1a');

        expect(fake().router.post('/instruments/instrument-a/complete')).toBe(false);
        await settle();

        expect(dialogText()).toContain('Grelha de correção');
        expect(wrapper.findAll('button').find((candidate) => candidate.text().includes('Concluir correção'))!.attributes('disabled')).toBeDefined();
    });

    it('com as notas a gravar, o «Conteúdo» espera por elas em vez de as interromper', async () => {
        await typePoints('7');
        await vi.advanceTimersByTimeAsync(3000);
        expect(inertia.posts).toHaveLength(1);

        const content = wrapper.get('[data-testid="content-input"]');

        await content.setValue('Inferências');
        await content.trigger('blur');
        expect(inertia.puts).toHaveLength(0);

        resolveSaved(inertia.posts[0], 8);
        await settle();

        expect(inertia.puts).toHaveLength(1);

        // E uma nota nova espera pelo «Conteúdo», já com o lock_version atualizado.
        await typePoints('3');
        await vi.advanceTimersByTimeAsync(3000);
        expect(inertia.posts).toHaveLength(1);

        inertia.puts[0].options.onFinish();
        await vi.advanceTimersByTimeAsync(200);

        expect(inertia.posts).toHaveLength(2);
        expect(inertia.posts[1].data.cells[0]).toMatchObject({ points_earned: 3, lock_version: 8 });
    });

    it('sair com o «Conteúdo» à espera da sua vez leva-o antes de seguir', async () => {
        await typePoints('7');
        await vi.advanceTimersByTimeAsync(3000);

        const content = wrapper.get('[data-testid="content-input"]');

        await content.setValue('Inferências');
        await content.trigger('blur');

        expect(leaveTo()).toBe(false);
        resolveSaved(inertia.posts[0], 8);
        await settle();

        expect(inertia.puts).toHaveLength(1);
        expect(fake().visits).toHaveLength(0);

        inertia.puts[0].options.onFinish();
        await vi.advanceTimersByTimeAsync(200);

        expect(fake().visits).toHaveLength(1);
    });

    it('sem a Navigation API, se o passo repetido acabar na grelha pede-a de novo ao servidor', async () => {
        await typePoints('13');
        pressBack();
        await restoreArrives();
        resolveSaved(inertia.posts[0], 8);
        await settle();

        // O `popstate` do passo repetido, ainda no endereço da grelha.
        window.dispatchEvent(new PopStateEvent('popstate', { state: null }));
        await vi.advanceTimersByTimeAsync(100);

        expect(fake().visits).toHaveLength(1);
        expect(fake().visits[0].options).toMatchObject({ preserveState: false, replace: true });
    });

    it('a guarda nunca intercepta, por conta da grelha, o pedido do «Conteúdo»', async () => {
        await typePoints('25');
        const content = wrapper.get('[data-testid="content-input"]');

        await content.setValue('Inferências');
        await content.trigger('blur');
        await settle();

        expect(inertia.puts).toHaveLength(1);
        expect(dialogText()).toBe('');
    });

    it('o foco a sair da tabela grava já, sem esperar os três segundos', async () => {
        await typePoints('13');
        wrapper.get('[data-testid="grid-scroll"]').element.dispatchEvent(new FocusEvent('focusout', { bubbles: true, relatedTarget: null }));
        await nextTick();

        expect(inertia.posts).toHaveLength(1);
    });
});

describe('instruments/Grid — onde se escreve a primeira nota (N9)', () => {
    let wrapper: VueWrapper | null = null;

    beforeEach(() => {
        resetUnsavedFormsForTests();
        fake().reset();
        localStorage.clear();
    });

    afterEach(() => {
        wrapper?.unmount();
        wrapper = null;
        document.body.innerHTML = '';
        vi.unstubAllGlobals();
    });

    /** O foco é posto depois de a página assentar (o Inertia repõe o deslocamento). */
    async function focused(): Promise<void> {
        await new Promise((resolve) => setTimeout(resolve, 1));
        await nextTick();
    }

    function pointer(fine: boolean): void {
        vi.stubGlobal('matchMedia', (query: string) => ({ matches: fine && query === '(pointer: fine)', media: query, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
    }

    it('com rato, o foco começa na primeira célula de nota, não no «Conteúdo»', async () => {
        pointer(true);
        wrapper = mount(Grid, { props: props(), attachTo: document.body });
        await focused();

        expect(document.activeElement?.getAttribute('data-cell')).toBe('0-0');
        expect(wrapper.find('[data-testid="content-input"]').exists()).toBe(true);
    });

    function twoQuestions(firstPoints: number | null, secondPoints: number | null) {
        const base = props();
        const second = { ...base.items[0], id: 32, code: 'Q2', label: 'Questão 2' };
        const score = (itemId: number, points: number | null) => ({
            enrollment_id: 11,
            instrument_item_id: itemId,
            result_state: points === null ? 'pending' : 'assessed',
            points_earned: points,
            state_reason: null,
            lock_version: 1,
        });

        return { ...base, items: [base.items[0], second], scores: [score(31, firstPoints), score(32, secondPoints)] };
    }

    it('com a primeira célula já preenchida, o foco vai para a primeira VAZIA', async () => {
        pointer(true);
        wrapper = mount(Grid, { props: twoQuestions(14, null), attachTo: document.body });
        await focused();

        expect(document.activeElement?.getAttribute('data-cell')).toBe('0-1');
    });

    it('com tudo preenchido, o conteúdo vai selecionado: escrever substitui, não junta («34» + «1» ≠ «341»)', async () => {
        pointer(true);
        wrapper = mount(Grid, { props: twoQuestions(14, 12), attachTo: document.body });
        await focused();

        const active = document.activeElement as HTMLInputElement;

        expect(active.getAttribute('data-cell')).toBe('0-0');
        expect(active.selectionStart).toBe(0);
        expect(active.selectionEnd).toBe(active.value.length);
        expect(active.value.length).toBeGreaterThan(0);
    });

    it('num ecrã tátil não abre o teclado sozinho', async () => {
        pointer(false);
        wrapper = mount(Grid, { props: props(), attachTo: document.body });
        await focused();

        expect(document.activeElement).toBe(document.body);
    });

    it('não foca uma coluna de bónus nem quem entrou depois do elemento', async () => {
        pointer(true);
        const base = props();
        const bonus = { ...base.items[0], id: 32, code: 'B1', is_bonus: true };
        const late = { ...base.students[0], enrollment_id: 12, name: 'Aluno Tardio', class_number: 0, joined_after_instrument: true };

        wrapper = mount(Grid, { props: { ...base, items: [bonus, base.items[0]], students: [late, base.students[0]] }, attachTo: document.body });
        await focused();

        expect(document.activeElement?.getAttribute('data-cell')).toBe('1-1');
    });

    it('com a célula escolhida fora do ecrã não foca nenhuma: não se escreve às cegas', async () => {
        pointer(true);
        vi.spyOn(HTMLInputElement.prototype, 'getBoundingClientRect').mockReturnValue({ top: 1074, bottom: 1102, left: 300, right: 380, width: 80, height: 28 } as DOMRect);
        wrapper = mount(Grid, { props: props(), attachTo: document.body });
        await focused();

        expect(document.activeElement).toBe(document.body);
        vi.restoreAllMocks();
    });
});
