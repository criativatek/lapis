import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { ResourceOption, ResourceReference } from '@/lib/pedagogicalResources';
import ResourcePicker from './ResourcePicker.vue';

function option(ulid: string, title: string, extra: Partial<ResourceOption> = {}): ResourceOption {
    return {
        ulid,
        title,
        kind: 'strategy',
        kind_label: 'Estratégia',
        url: null,
        archived: false,
        private: true,
        own: true,
        favourite: false,
        author: 'Docente Fictício',
        ...extra,
    };
}

function respond(resources: ResourceOption[]) {
    return vi.fn().mockResolvedValue({ ok: true, status: 200, json: async () => ({ resources }) });
}

function mountPicker(props: Partial<{ modelValue: ResourceReference[]; warnPrivate: boolean }> = {}) {
    return mount(ResourcePicker, {
        props: {
            modelValue: [],
            note: 'Quem lê este objetivo vê o título, o tipo e a ligação.',
            privateNotice: 'Quem lê o objetivo passa a ver o título, o tipo e a ligação.',
            ...props,
        },
    });
}

describe('ResourcePicker', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
        vi.useRealTimers();
    });

    it('asks the library only when opened, favourites first as the server sends them', async () => {
        const fetchMock = respond([option('fav', 'Pictogramas', { favourite: true }), option('b', 'Bingo')]);
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mountPicker();

        expect(fetchMock).not.toHaveBeenCalled();

        await wrapper.find('[data-testid="resource-picker-toggle"]').trigger('click');
        await flushPromises();

        expect(fetchMock).toHaveBeenCalledWith('/acompanhamento/biblioteca/opcoes', expect.objectContaining({ credentials: 'same-origin' }));
        expect(wrapper.findAll('[data-option]').map((button) => button.attributes('data-option'))).toEqual(['fav', 'b']);
    });

    it('chooses a shared resource with one tap and never asks for it', async () => {
        vi.stubGlobal('fetch', respond([option('shared', 'Guião partilhado', { private: false, own: false, author: 'Colega Fictícia' })]));
        const wrapper = mountPicker({ warnPrivate: true });

        await wrapper.find('[data-testid="resource-picker-toggle"]').trigger('click');
        await flushPromises();

        expect(wrapper.text()).toContain('partilhado por Colega Fictícia');
        await wrapper.find('[data-option="shared"]').trigger('click');

        expect(wrapper.find('[data-testid="resource-private-notice"]').exists()).toBe(false);
        expect(wrapper.emitted('update:modelValue')?.[0]?.[0]).toEqual([
            expect.objectContaining({ ulid: 'shared', title: 'Guião partilhado', private: false }),
        ]);
    });

    it('asks before referencing a PRIVATE resource where others read it, and cancelling chooses nothing', async () => {
        vi.stubGlobal('fetch', respond([option('mine', 'Recurso privado')]));
        const wrapper = mountPicker({ warnPrivate: true });

        await wrapper.find('[data-testid="resource-picker-toggle"]').trigger('click');
        await flushPromises();
        await wrapper.find('[data-option="mine"]').trigger('click');

        const notice = wrapper.find('[data-testid="resource-private-notice"]');
        expect(notice.text()).toContain('«Recurso privado» é privado.');
        expect(notice.text()).toContain('passa a ver o título, o tipo e a ligação');
        expect(wrapper.emitted('update:modelValue')).toBeUndefined();

        await wrapper.findAll('[data-testid="resource-private-notice"] button')[1].trigger('click');
        expect(wrapper.find('[data-testid="resource-private-notice"]').exists()).toBe(false);
        expect(wrapper.emitted('update:modelValue')).toBeUndefined();

        await wrapper.find('[data-option="mine"]').trigger('click');
        await wrapper.find('[data-testid="resource-private-confirm"]').trigger('click');
        expect(wrapper.emitted('update:modelValue')?.[0]?.[0]).toEqual([expect.objectContaining({ ulid: 'mine' })]);
    });

    it('does not ask where only the author reads (the diary session)', async () => {
        vi.stubGlobal('fetch', respond([option('mine', 'Recurso privado')]));
        const wrapper = mountPicker({ warnPrivate: false });

        await wrapper.find('[data-testid="resource-picker-toggle"]').trigger('click');
        await flushPromises();
        await wrapper.find('[data-option="mine"]').trigger('click');

        expect(wrapper.find('[data-testid="resource-private-notice"]').exists()).toBe(false);
        expect(wrapper.emitted('update:modelValue')?.[0]?.[0]).toEqual([expect.objectContaining({ ulid: 'mine' })]);
    });

    it('shows the chosen ones with a safe link and removes one with a tap of at least 44 px', async () => {
        const chosen: ResourceReference[] = [
            { ulid: 'a', title: 'Com ligação', kind: 'external_link', kind_label: 'Ligação', url: 'https://www.exemplo.test/x', archived: false, private: true, own: true },
            { ulid: 'b', title: 'Ligação perigosa', kind: 'external_link', kind_label: 'Ligação', url: 'javascript:alert(1)', archived: true, private: false, own: false },
        ];
        const wrapper = mountPicker({ modelValue: chosen });

        const links = wrapper.findAll('[data-testid="resource-chosen"] a');
        expect(links).toHaveLength(1);
        expect(links[0].attributes('href')).toBe('https://www.exemplo.test/x');
        expect(links[0].attributes('rel')).toBe('noopener noreferrer');
        expect(links[0].attributes('target')).toBe('_blank');
        expect(wrapper.text()).toContain('exemplo.test');
        expect(wrapper.text()).toContain('arquivado');

        const remove = wrapper.findAll('[data-testid="resource-remove"]')[1];
        expect(remove.classes()).toContain('min-h-11');
        await remove.trigger('click');
        expect(wrapper.emitted('update:modelValue')?.[0]?.[0]).toEqual([chosen[0]]);
    });

    it('searches after a pause and keeps the form when the library fails to load', async () => {
        vi.useFakeTimers();
        const fetchMock = vi
            .fn()
            .mockResolvedValueOnce({ ok: true, status: 200, json: async () => ({ resources: [] }) })
            .mockResolvedValueOnce({ ok: false, status: 500, json: async () => ({}) });
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mountPicker();

        await wrapper.find('[data-testid="resource-picker-toggle"]').trigger('click');
        await flushPromises();
        expect(wrapper.text()).toContain('A biblioteca ainda não tem recursos.');

        await wrapper.find('[data-testid="resource-search"]').setValue('sílabas');
        await vi.advanceTimersByTimeAsync(350);
        await flushPromises();

        expect(fetchMock).toHaveBeenLastCalledWith(`/acompanhamento/biblioteca/opcoes?q=${encodeURIComponent('sílabas')}`, expect.anything());
        expect(wrapper.text()).toContain('Não foi possível carregar a biblioteca.');
    });
});
