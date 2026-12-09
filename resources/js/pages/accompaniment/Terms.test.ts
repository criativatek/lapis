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
    accompaniment: { ulid: 'acc-1', responsibility: 'tutoring', starts_on: '2026-09-14', ends_on: null },
    responsibilities: [
        { value: 'direct_support', label: 'Apoio direto' },
        { value: 'tutoring', label: 'Tutoria' },
    ],
    area: { organization: false },
};

describe('accompaniment/Terms', () => {
    it('starts from the current responsibility and dates, and asks for no text at all', () => {
        const wrapper = mount(Terms, { props });

        expect((wrapper.find('#responsibility').element as HTMLSelectElement).value).toBe('tutoring');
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
        expect(wrapper.find('#responsibility').classes()).toContain('h-11');
    });
});
