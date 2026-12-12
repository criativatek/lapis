import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Terms from './Terms.vue';

const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[] }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({ ...data, errors: {}, processing: false, put: vi.fn() });
        mocks.forms.push(form);

        return form;
    },
}));

const props = {
    accompaniment: { ulid: 'acc-1', responsibilities: ['tutoring'], starts_on: '2026-09-14', ends_on: null },
    responsibilities: [
        { value: 'direct_support', label: 'Apoio direto' },
        { value: 'tutoring', label: 'Tutoria' },
    ],
    area: { organization: false },
};

describe('accompaniment/Terms', () => {
    it('starts from the current responsibilities and dates, and asks for no text at all', () => {
        const wrapper = mount(Terms, { props });

        expect((wrapper.find('input[type="checkbox"][value="tutoring"]').element as HTMLInputElement).checked).toBe(true);
        expect((wrapper.find('input[type="checkbox"][value="direct_support"]').element as HTMLInputElement).checked).toBe(false);
        expect((wrapper.find('#starts-on').element as HTMLInputElement).value).toBe('2026-09-14');
        expect((wrapper.find('#ends-on').element as HTMLInputElement).value).toBe('');
        expect(wrapper.find('textarea').exists()).toBe(false);
    });

    it('says that a past end terminates and that shortening withdraws access', () => {
        const text = mount(Terms, { props }).text();

        expect(text).toContain('Um fim anterior a hoje termina o acompanhamento');
        expect(text).toContain('retira o acesso no pedido seguinte');
    });

    it('saves through the one terms route and keeps controls touch-sized', async () => {
        const wrapper = mount(Terms, { props });

        await wrapper.find('form').trigger('submit');

        expect(mocks.forms.at(-1)!.put).toHaveBeenCalledWith('/acompanhamento/acc-1/condicoes', expect.anything());
        expect(wrapper.find('button[type="submit"]').classes()).toContain('min-h-11');
        expect(wrapper.find('[data-testid="responsibility-checklist"] label').classes()).toContain('min-h-11');
    });

    it('lets several responsibilities be held at once, sent as a list in the vocabulary order', async () => {
        const wrapper = mount(Terms, { props });

        await wrapper.find('input[type="checkbox"][value="direct_support"]').setValue(true);

        // Chosen second, listed first: the order is the vocabulary's, never the order of the clicks.
        expect(mocks.forms.at(-1)!.responsibilities).toEqual(['direct_support', 'tutoring']);
        expect(wrapper.text()).toContain('Retirar uma responsabilidade não termina o acompanhamento');
    });

    it('never saves with no responsibility at all', async () => {
        const wrapper = mount(Terms, { props });

        await wrapper.find('input[type="checkbox"][value="tutoring"]').setValue(false);

        expect(mocks.forms.at(-1)!.responsibilities).toEqual([]);
        expect(wrapper.find('[data-testid="responsibility-required"]').text()).toContain('Escolha pelo menos uma responsabilidade');
        expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeDefined();
    });
});
