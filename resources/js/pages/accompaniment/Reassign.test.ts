import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Reassign from './Reassign.vue';

const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[] }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    usePage: () => ({ props: { auth: { organization: { type: 'institutional', is_owner: true } } }, url: '/acompanhamento/organizacao' }),
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({ ...data, errors: {}, processing: false, post: vi.fn() });
        mocks.forms.push(form);

        return form;
    },
}));

const props = {
    accompaniment: {
        ulid: 'acc-1',
        professional: 'Profissional Atual',
        identification: 'Aluno Fictício',
        responsibility_label: 'Apoio direto',
        starts_on: '2026-09-14',
        ends_on: null,
    },
    members: [
        { id: 7, name: 'Profissional Nova' },
        { id: 9, name: 'Outro Membro' },
    ],
    today: '2026-10-15',
    area: { organization: true },
};

describe('accompaniment/Reassign', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('shows what the head already reads and nothing of the content', () => {
        const wrapper = mount(Reassign, { props });

        expect(wrapper.get('[data-testid="reassign-current"]').text()).toContain('Aluno Fictício');
        expect(wrapper.get('[data-testid="reassign-current"]').text()).toContain('Profissional Atual · Apoio direto · desde 14/09/2026');
    });

    it('says what passes and what never passes', () => {
        const text = mount(Reassign, { props }).get('[data-testid="reassign-what-passes"]').text();

        expect(text).toContain('medidas por rever, objetivos, estratégias e sínteses finalizadas');
        expect(text).toContain('Não passam: lembretes e etiquetas pessoais, rascunhos de sínteses');
    });

    it('starts today, never before, and needs a professional before sending', async () => {
        const wrapper = mount(Reassign, { props });
        const date = wrapper.get('[data-testid="reassign-starts-on"]');

        expect((date.element as HTMLInputElement).value).toBe('2026-10-15');
        expect(date.attributes('min')).toBe('2026-10-15');
        expect(wrapper.get('[data-testid="reassign-submit"]').attributes('disabled')).toBeDefined();

        await wrapper.get('form').trigger('submit');
        expect(mocks.forms.at(-1)!.post).not.toHaveBeenCalled();

        await wrapper.get('[data-testid="reassign-professional"]').setValue('7');
        expect(wrapper.get('[data-testid="reassign-submit"]').attributes('disabled')).toBeUndefined();

        await wrapper.get('form').trigger('submit');
        expect(mocks.forms.at(-1)!.post).toHaveBeenCalledWith('/acompanhamento/acc-1/reatribuir', expect.anything());
    });

    it('keeps the targets at least 44 px tall', () => {
        const wrapper = mount(Reassign, { props });

        expect(wrapper.get('[data-testid="reassign-submit"]').classes()).toContain('min-h-11');
        expect(wrapper.get('[data-testid="reassign-professional"]').classes()).toContain('min-h-11');
    });
});
