import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import DescriptorPicker from './DescriptorPicker.vue';

const page = vi.hoisted(() => ({ props: { impersonating: false } as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({ usePage: () => page }));

const payload = {
    descriptors: [
        { ulid: 'd1', dimension: 'descriptor_consolidated', text: 'Resolve problemas de proporcionalidade', mine: true },
        { ulid: 'd2', dimension: 'descriptor_difficulty', text: 'Interpreta enunciados com várias etapas', mine: true },
        { ulid: 'd3', dimension: 'descriptor_guidance', text: 'Ler o enunciado duas vezes', mine: false },
    ],
    dimensions: [
        { value: 'descriptor_consolidated', label: 'Aprendizagens consolidadas' },
        { value: 'descriptor_difficulty', label: 'Dificuldades' },
        { value: 'descriptor_guidance', label: 'Orientações' },
    ],
    manage_url: '/descritores',
};

function reply(body: unknown, status = 200): Response {
    return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });
}

describe('DescriptorPicker — seleção rápida, sem teclado e sem texto inventado', () => {
    let fetchMock: ReturnType<typeof vi.fn>;

    beforeEach(() => {
        window.localStorage.clear();
        page.props = { impersonating: false };
        fetchMock = vi.fn(async () => reply(payload));
        vi.stubGlobal('fetch', fetchMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('recolhido não pede nada; aberto lê a biblioteca e mostra os descritores por tipo', async () => {
        const wrapper = mount(DescriptorPicker, { props: { text: '' } });

        expect(fetchMock).not.toHaveBeenCalled();
        expect(wrapper.get('[data-testid="descriptor-picker-toggle"]').attributes('aria-expanded')).toBe('false');

        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith('/descritores/seletor', expect.objectContaining({ credentials: 'same-origin' }));
        const groups = wrapper.findAll('[role="group"]');
        expect(groups.map((group) => group.attributes('aria-label'))).toEqual(['Aprendizagens consolidadas', 'Dificuldades', 'Orientações']);
        expect(wrapper.findAll('[data-testid="descriptor-option"]').map((option) => option.text())).toEqual([
            'Resolve problemas de proporcionalidade',
            'Interpreta enunciados com várias etapas',
            'Ler o enunciado duas vezes · de um colega',
        ]);
    });

    it('um toque acrescenta o texto exato numa linha própria; outro toque tira-o', async () => {
        const wrapper = mount(DescriptorPicker, { props: { text: 'Faltou à Q3.' } });
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();

        const option = wrapper.findAll('[data-testid="descriptor-option"]')[1];
        expect(option.attributes('aria-pressed')).toBe('false');
        await option.trigger('click');

        expect(wrapper.emitted('update:text')?.[0]).toEqual(['Faltou à Q3.\nInterpreta enunciados com várias etapas']);

        await wrapper.setProps({ text: 'Faltou à Q3.\nInterpreta enunciados com várias etapas' });
        expect(wrapper.findAll('[data-testid="descriptor-option"]')[1].attributes('aria-pressed')).toBe('true');

        await wrapper.findAll('[data-testid="descriptor-option"]')[1].trigger('click');
        expect(wrapper.emitted('update:text')?.[1]).toEqual(['Faltou à Q3.']);
    });

    it('desativado (a observação ainda a carregar ou a gravar) não muda o texto', async () => {
        const wrapper = mount(DescriptorPicker, { props: { text: '', disabled: true } });

        expect(wrapper.get('[data-testid="descriptor-picker-toggle"]').attributes('disabled')).toBeDefined();
        expect(wrapper.emitted('update:text')).toBeUndefined();
    });

    it('sem descritores explica o que são e deixa criar um, que entra logo no texto', async () => {
        fetchMock.mockImplementation(async (url: string, init?: RequestInit) => {
            if (init?.method === 'POST') {
                expect(JSON.parse(String(init.body))).toEqual({ dimension: 'descriptor_guidance', text: 'Rever frações' });

                return reply({ descriptor: { ulid: 'n1', dimension: 'descriptor_guidance', text: 'Rever frações', mine: true } }, 201);
            }

            return reply({ ...payload, descriptors: [] });
        });

        const wrapper = mount(DescriptorPicker, { props: { text: '' } });
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();

        expect(wrapper.get('[data-testid="descriptor-picker-empty"]').text()).toContain('Ainda não há descritores');

        await wrapper.get('[data-testid="descriptor-picker-new"]').trigger('click');
        const types = wrapper.findAll('[data-testid="descriptor-picker-dimension"]');
        await types[2].trigger('click');
        expect(types[2].attributes('aria-pressed')).toBe('true');
        await wrapper.get('[data-testid="descriptor-picker-text"]').setValue('Rever frações');
        await wrapper.get('[data-testid="descriptor-picker-form"]').trigger('submit');
        await flushPromises();

        expect(wrapper.emitted('update:text')?.[0]).toEqual(['Rever frações']);
        expect(wrapper.findAll('[data-testid="descriptor-option"]').map((option) => option.text())).toEqual(['Rever frações']);
    });

    it('mostra a recusa do servidor (um nome de aluno, um repetido) sem mexer no texto', async () => {
        fetchMock.mockImplementation(async (_url: string, init?: RequestInit) => (init?.method === 'POST'
            ? reply({ errors: { text: ['O texto tem o nome de um aluno.'] } }, 422)
            : reply(payload)));

        const wrapper = mount(DescriptorPicker, { props: { text: 'Já escrito' } });
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();
        await wrapper.get('[data-testid="descriptor-picker-new"]').trigger('click');
        await wrapper.findAll('[data-testid="descriptor-picker-dimension"]')[0].trigger('click');
        await wrapper.get('[data-testid="descriptor-picker-text"]').setValue('A Beatriz consolidou');
        await wrapper.get('[data-testid="descriptor-picker-form"]').trigger('submit');
        await flushPromises();

        expect(wrapper.text()).toContain('O texto tem o nome de um aluno.');
        expect(wrapper.emitted('update:text')).toBeUndefined();
    });

    it('numa sessão de suporte técnico escolhe-se mas não se cria', async () => {
        page.props = { impersonating: true };
        const wrapper = mount(DescriptorPicker, { props: { text: '' } });
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="descriptor-picker-new"]').exists()).toBe(false);
    });

    it('uma leitura falhada diz o que aconteceu e deixa tentar de novo', async () => {
        fetchMock.mockImplementationOnce(async () => reply({}, 500));
        const wrapper = mount(DescriptorPicker, { props: { text: '' } });
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();

        expect(wrapper.get('[data-testid="descriptor-picker-error"]').text()).toContain('Não foi possível ler os descritores.');

        await wrapper.get('[data-testid="descriptor-picker-error"] button').trigger('click');
        await flushPromises();
        expect(wrapper.findAll('[data-testid="descriptor-option"]')).toHaveLength(3);
    });

    it('uma releitura falhada não esconde a lista já lida', async () => {
        const wrapper = mount(DescriptorPicker, { props: { text: '' } });
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');

        fetchMock.mockImplementationOnce(async () => reply({}, 500));
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="descriptor-picker-error"]').exists()).toBe(false);
        expect(wrapper.findAll('[data-testid="descriptor-option"]')).toHaveLength(3);
    });
    it('«Guardar e acrescentar» nunca tira uma linha que já estava escrita', async () => {
        fetchMock.mockImplementation(async (_url: string, init?: RequestInit) => (init?.method === 'POST'
            ? reply({ descriptor: { ulid: 'n1', dimension: 'descriptor_guidance', text: 'Rever frações', mine: true } }, 201)
            : reply({ ...payload, descriptors: [] })));

        const wrapper = mount(DescriptorPicker, { props: { text: 'Faltou à Q3.\nRever frações' }, attachTo: document.body });
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();
        await wrapper.get('[data-testid="descriptor-picker-new"]').trigger('click');
        await wrapper.findAll('[data-testid="descriptor-picker-dimension"]')[2].trigger('click');
        await wrapper.get('[data-testid="descriptor-picker-text"]').setValue('Rever frações');
        await wrapper.get('[data-testid="descriptor-picker-form"]').trigger('submit');
        await flushPromises();

        expect(wrapper.emitted('update:text')).toBeUndefined();
        wrapper.unmount();
    });

    it('o foco vai para o campo ao abrir o formulário e volta ao botão ao cancelar; Esc fecha só o formulário', async () => {
        const wrapper = mount(DescriptorPicker, { props: { text: '' }, attachTo: document.body });
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();

        await wrapper.get('[data-testid="descriptor-picker-new"]').trigger('click');
        await flushPromises();
        expect(document.activeElement).toBe(wrapper.get('[data-testid="descriptor-picker-text"]').element);

        await wrapper.get('[data-testid="descriptor-picker-cancel"]').trigger('click');
        await flushPromises();
        expect(document.activeElement).toBe(wrapper.get('[data-testid="descriptor-picker-new"]').element);

        await wrapper.get('[data-testid="descriptor-picker-new"]').trigger('click');
        await flushPromises();
        const escape = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
        const reachedDocument = vi.fn();
        document.addEventListener('keydown', reachedDocument);
        wrapper.get('[data-testid="descriptor-picker-text"]').element.dispatchEvent(escape);
        await flushPromises();
        document.removeEventListener('keydown', reachedDocument);

        expect(wrapper.find('[data-testid="descriptor-picker-form"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="descriptor-picker-panel"]').isVisible()).toBe(true);
        expect(reachedDocument).not.toHaveBeenCalled();
        wrapper.unmount();
    });

    it('o tipo usado da última vez vem pré-selecionado', async () => {
        window.localStorage.setItem('lapis:descriptors:last-dimension', 'descriptor_difficulty');
        const wrapper = mount(DescriptorPicker, { props: { text: '' } });
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();
        await wrapper.get('[data-testid="descriptor-picker-new"]').trigger('click');

        expect(wrapper.findAll('[data-testid="descriptor-picker-dimension"]').map((button) => button.attributes('aria-pressed'))).toEqual(['false', 'true', 'false']);
    });

    it('uma palavra em minúsculas igual a um nome pede confirmação, e confirmar volta a enviar com confirm', async () => {
        const bodies: unknown[] = [];
        fetchMock.mockImplementation(async (_url: string, init?: RequestInit) => {
            if (init?.method !== 'POST') {
                return reply(payload);
            }

            const body = JSON.parse(String(init.body));
            bodies.push(body);

            return body.confirm
                ? reply({ descriptor: { ulid: 'c1', dimension: 'descriptor_consolidated', text: 'Explica de forma clara', mine: true } }, 201)
                : reply({ errors: { confirm: ['A palavra «clara» coincide com o nome de um aluno. Se não se refere a um aluno, confirme.'] } }, 422);
        });

        const wrapper = mount(DescriptorPicker, { props: { text: '' } });
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();
        await wrapper.get('[data-testid="descriptor-picker-new"]').trigger('click');
        await wrapper.findAll('[data-testid="descriptor-picker-dimension"]')[0].trigger('click');
        await wrapper.get('[data-testid="descriptor-picker-text"]').setValue('Explica de forma clara');
        await wrapper.get('[data-testid="descriptor-picker-form"]').trigger('submit');
        await flushPromises();

        expect(wrapper.get('[data-testid="descriptor-picker-confirm"]').text()).toContain('coincide com o nome de um aluno');
        expect(wrapper.emitted('update:text')).toBeUndefined();

        await wrapper.get('[data-testid="descriptor-picker-confirm-save"]').trigger('click');
        await flushPromises();

        expect(bodies).toEqual([
            { dimension: 'descriptor_consolidated', text: 'Explica de forma clara' },
            { dimension: 'descriptor_consolidated', text: 'Explica de forma clara', confirm: true },
        ]);
        expect(wrapper.emitted('update:text')?.[0]).toEqual(['Explica de forma clara']);
    });

    it('com a lista cortada pelo servidor, procurar pergunta ao servidor', async () => {
        vi.useFakeTimers();
        fetchMock.mockImplementation(async (url: string) => (String(url).includes('?q=')
            ? reply({ ...payload, descriptors: [{ ulid: 'x9', dimension: 'descriptor_guidance', text: 'Orientação 201', mine: true }], truncated: false, per_dimension: 200 })
            : reply({ ...payload, truncated: true, per_dimension: 200 })));

        const wrapper = mount(DescriptorPicker, { props: { text: '' } });
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="descriptor-picker-truncated"]').exists()).toBe(true);
        await wrapper.get('[data-testid="descriptor-picker-filter"]').setValue('201');
        await vi.advanceTimersByTimeAsync(350);
        await flushPromises();

        expect(fetchMock).toHaveBeenLastCalledWith('/descritores/seletor?q=201', expect.anything());
        expect(wrapper.findAll('[data-testid="descriptor-option"]').map((option) => option.text())).toEqual(['Orientação 201']);
        vi.useRealTimers();
    });

    it('uma resposta de pesquisa tardia não substitui a mais recente, e apagar o filtro repõe a lista completa', async () => {
        vi.useFakeTimers();
        const pending: Array<(value: Response) => void> = [];
        fetchMock.mockImplementation((url: string) => {
            if (!String(url).includes('?q=')) {
                return Promise.resolve(reply({ ...payload, truncated: true, per_dimension: 200 }));
            }

            return new Promise<Response>((resolve) => pending.push(resolve));
        });

        const wrapper = mount(DescriptorPicker, { props: { text: '' } });
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();

        const filter = wrapper.get('[data-testid="descriptor-picker-filter"]');
        await filter.setValue('resp');
        await vi.advanceTimersByTimeAsync(350);
        await filter.setValue('respo');
        await vi.advanceTimersByTimeAsync(350);

        pending[1](reply({ ...payload, descriptors: [{ ulid: 'r1', dimension: 'descriptor_guidance', text: 'Resposta rápida', mine: true }] }));
        await flushPromises();
        pending[0](reply({ ...payload, descriptors: [{ ulid: 'l1', dimension: 'descriptor_guidance', text: 'Resposta lenta', mine: true }] }));
        await flushPromises();

        expect(wrapper.findAll('[data-testid="descriptor-option"]').map((option) => option.text())).toEqual(['Resposta rápida']);

        await filter.setValue('');
        await flushPromises();
        expect(wrapper.findAll('[data-testid="descriptor-option"]')).toHaveLength(3);
        vi.useRealTimers();
    });

    it('um descritor reativado com outra caixa não tira a linha já escrita', async () => {
        fetchMock.mockImplementation(async (_url: string, init?: RequestInit) => (init?.method === 'POST'
            ? reply({ descriptor: { ulid: 'a1', dimension: 'descriptor_guidance', text: 'Rever Frações', mine: true } }, 201)
            : reply({ ...payload, descriptors: [] })));

        const wrapper = mount(DescriptorPicker, { props: { text: 'rever frações' } });
        await wrapper.get('[data-testid="descriptor-picker-toggle"]').trigger('click');
        await flushPromises();
        await wrapper.get('[data-testid="descriptor-picker-new"]').trigger('click');
        await wrapper.findAll('[data-testid="descriptor-picker-dimension"]')[2].trigger('click');
        await wrapper.get('[data-testid="descriptor-picker-text"]').setValue('rever frações');
        await wrapper.get('[data-testid="descriptor-picker-form"]').trigger('submit');
        await flushPromises();

        expect(wrapper.emitted('update:text')).toBeUndefined();
    });
});
