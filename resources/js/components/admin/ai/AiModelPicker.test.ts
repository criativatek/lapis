import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import AiModelPicker from './AiModelPicker.vue';

enableAutoUnmount(afterEach);
afterEach(() => vi.unstubAllGlobals());

const listed = (id: string, family: string, latest = false, recommended = false) => ({
    id,
    name: id.toUpperCase(),
    family,
    latest,
    recommended,
});

const claude = [
    listed('claude-sonnet-5-5', 'sonnet', true, true),
    listed('claude-sonnet-5', 'sonnet'),
    listed('claude-haiku-4-5-20251001', 'haiku'),
    listed('claude-opus-5-5', 'opus', true),
];

function answering(body: unknown, ok = true, status = 200) {
    const fetch = vi.fn().mockResolvedValue({ ok, status, json: () => Promise.resolve(body) });
    vi.stubGlobal('fetch', fetch);

    return fetch;
}

async function picker(props: Record<string, unknown> = {}) {
    const wrapper = mount(AiModelPicker, {
        props: {
            modelValue: 'claude-sonnet-5-5',
            'onUpdate:modelValue': (value: string) => wrapper.setProps({ modelValue: value }),
            provider: 'anthropic',
            savedProvider: 'anthropic',
            savedModel: 'claude-sonnet-5-5',
            credentialSetAt: '2026-12-01T00:00:00Z',
            ...props,
        },
    });
    await flushPromises();

    return wrapper;
}

const ok = { status: 'ok', models: claude, message: null };

describe('Seletor do modelo de IA', () => {
    it('agrupa por famÃ­lia e marca o mais recente e o recomendado', async () => {
        const fetch = answering(ok);
        const wrapper = await picker();

        expect(fetch).toHaveBeenCalledWith('/admin/ai/models?provider=anthropic', expect.anything());
        expect(wrapper.findAll('optgroup').map((group) => group.attributes('label'))).toEqual(['Sonnet', 'Haiku', 'Opus']);
        expect(wrapper.find('option[value="claude-sonnet-5-5"]').text()).toContain('(mais recente, recomendado)');
        expect(wrapper.find('[data-test="model-input"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="model-missing"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="model-newer"]').exists()).toBe(false);
    });

    it('avisa que o modelo guardado nÃ£o existe, sem o mudar', async () => {
        answering(ok);
        const wrapper = await picker({ modelValue: 'Sonnet', savedModel: 'Sonnet' });

        expect(wrapper.find('[data-test="model-missing"]').text()).toContain('nÃ£o existe neste fornecedor');
        expect((wrapper.find('[data-test="model-input"]').element as HTMLInputElement).value).toBe('Sonnet');
        expect(wrapper.emitted('update:modelValue')).toBeUndefined();

        await wrapper.find('[data-test="use-latest-sonnet"]').trigger('click');

        expect(wrapper.emitted('update:modelValue')).toEqual([['claude-sonnet-5-5']]);
    });

    it('avisa de um mais recente na mesma famÃ­lia e sÃ³ o escolhe com um clique', async () => {
        answering(ok);
        const wrapper = await picker({ modelValue: 'claude-sonnet-5', savedModel: 'claude-sonnet-5' });

        expect(wrapper.emitted('update:modelValue')).toBeUndefined();

        await wrapper.find('[data-test="model-newer"] button').trigger('click');

        expect(wrapper.emitted('update:modelValue')).toEqual([['claude-sonnet-5-5']]);
        expect(wrapper.find('[data-test="model-newer"]').exists()).toBe(false);
    });

    it('aceita o alias de um id com data', async () => {
        answering(ok);
        const wrapper = await picker({ modelValue: 'claude-haiku-4-5', savedModel: 'claude-haiku-4-5' });

        expect(wrapper.find('[data-test="model-missing"]').exists()).toBe(false);
    });

    it('deixa escrever o nome Ã  mÃ£o com Â«OutroÂ»', async () => {
        answering(ok);
        const wrapper = await picker();

        await wrapper.find('[data-test="model-select"]').setValue('__other__');
        await wrapper.find('[data-test="model-input"]').setValue('claude-novo');

        expect(wrapper.props('modelValue')).toBe('claude-novo');
        expect(wrapper.find('[data-test="model-unlisted"]').exists()).toBe(true);
    });

    it('mostra a causa e o campo de texto quando a lista falha', async () => {
        answering({ status: 'failed', models: [], message: 'O fornecedor rejeitou a credencial.' });
        const wrapper = await picker();

        expect(wrapper.find('[data-test="model-list-message"]').text()).toContain('rejeitou a credencial');
        expect(wrapper.find('[data-test="model-input"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="model-missing"]').exists()).toBe(false);
    });

    it('nÃ£o parte com um pedido recusado', async () => {
        answering({}, false, 429);
        const wrapper = await picker();

        expect(wrapper.find('[data-test="model-list-message"]').text()).toContain('Demasiados pedidos');
    });

    it('atualiza a lista a pedido', async () => {
        const fetch = answering(ok);
        const wrapper = await picker();

        await wrapper.find('[data-test="model-refresh"]').trigger('click');

        expect(fetch).toHaveBeenLastCalledWith('/admin/ai/models?provider=anthropic&refresh=1', expect.anything());
    });

    it('nÃ£o envia a credencial a um fornecedor por guardar sem um clique', async () => {
        const fetch = answering(ok);
        const wrapper = await picker({ savedProvider: 'gemini', savedModel: 'gemini-3.5-flash' });

        expect(fetch).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain('envia a credencial guardada');

        await wrapper.find('[data-test="model-refresh"]').trigger('click');
        await flushPromises();

        expect(fetch).toHaveBeenCalledWith('/admin/ai/models?provider=anthropic', expect.anything());
        expect(wrapper.find('[data-test="model-missing"]').exists()).toBe(false);
    });

    it('nÃ£o pede lista a um fornecedor que nÃ£o a tem', async () => {
        const fetch = answering(ok);
        const wrapper = await picker({ provider: 'chat-completions', savedProvider: 'chat-completions' });

        expect(fetch).not.toHaveBeenCalled();
        expect(wrapper.find('[data-test="model-input"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="model-refresh"]').exists()).toBe(false);
    });

    it('com a IA desativada mostra o motivo e não deixa atualizar junto do fornecedor', async () => {
        const reason = 'A atualização da lista de modelos junto do fornecedor está indisponível: a IA está desativada.';
        const fetch = answering({ status: 'ok', models: claude, message: reason, suspended: true });
        const wrapper = await picker();

        expect(wrapper.find('[data-test="model-list-message"]').text()).toContain('a IA está desativada');
        expect(wrapper.find('option[value="claude-sonnet-5-5"]').exists()).toBe(true);

        const refresh = wrapper.find('[data-test="model-refresh"]');
        expect(refresh.attributes('disabled')).toBeDefined();

        await refresh.trigger('click');
        await flushPromises();

        expect(fetch).toHaveBeenCalledTimes(1);
    });

    it('com a IA desativada e sem lista guardada, pede o nome à mão e explica porquê', async () => {
        answering({ status: 'suspended', models: [], message: 'A IA está desativada.', suspended: true });
        const wrapper = await picker();

        expect(wrapper.find('[data-test="model-input"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="model-list-message"]').text()).toContain('desativada');
        expect(wrapper.find('[data-test="model-refresh"]').attributes('disabled')).toBeDefined();
    });
});
