import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import Edit from './Edit.vue';

const inertia = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => h('div') }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { post: inertia.post, delete: vi.fn() },
}));

vi.mock('@/pages/instruments/InstrumentForm.vue', () => ({
    default: defineComponent({ setup: () => () => h('div', { 'data-testid': 'form' }) }),
}));

const instrument = {
    ulid: 'abc', title: 'Teste 1', academic_period_id: 1, instrument_type_id: 1, applied_on: '2026-10-15',
    status: 'completed', purpose: 'summative', counts_toward_classification: true, total_points: 100,
    allow_bonus: false, groups: [], items: [],
};
const base = { instrument, schoolClass: { ulid: 'c', label: '7A' }, periods: [], types: [], domains: [] };

afterEach(() => {
    inertia.post.mockReset();
    document.body.innerHTML = '';
});

describe('Edit.vue — correção fechada (R7, T8/T9)', () => {
    it('diz o fecho à entrada e reabre daqui, depois de dizer o que a reabertura faz', async () => {
        const wrapper = mount(Edit, {
            props: { ...base, structure_lock: 'A correção está concluída: use primeiro «Reabrir correção».', can_reopen: true },
            global: { stubs: { Heading: true } },
            attachTo: document.body,
        });

        expect(wrapper.get('[data-testid="structure-lock-notice"]').text()).toContain('A correção está concluída');
        await wrapper.get('[data-testid="structure-lock-reopen"]').trigger('click');
        await nextTick();

        expect(document.body.querySelector('[data-testid="reopen-correction-description"]')?.textContent).toContain('voltam a «por avaliar»');
        (document.body.querySelector('[data-testid="structure-lock-reopen-confirm"]') as HTMLButtonElement).click();
        expect(inertia.post).toHaveBeenCalledWith('/instruments/abc/reopen', {}, expect.anything());
        wrapper.unmount();
    });

    it('num elemento publicado explica, mas não oferece reabrir', () => {
        const wrapper = mount(Edit, {
            props: { ...base, structure_lock: 'Este elemento de avaliação já foi publicado.', can_reopen: false },
            global: { stubs: { Heading: true } },
        });

        expect(wrapper.find('[data-testid="structure-lock-notice"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="structure-lock-reopen"]').exists()).toBe(false);
    });
});
