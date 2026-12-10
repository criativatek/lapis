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

    it('lists the supports of the outgoing professional with none chosen, and sends only the ones chosen', async () => {
        const supports = [
            { ulid: 'sup-1', modality_label: 'Apoio individual', weekday_label: 'terça-feira', start_time: '10:00', end_time: '10:45', starts_on: '2026-09-14', ends_on: null },
            { ulid: 'sup-2', modality_label: 'Apoio em grupo', weekday_label: 'quinta-feira', start_time: '14:00', end_time: '14:45', starts_on: '2026-09-14', ends_on: null },
        ];
        const wrapper = mount(Reassign, { props: { ...props, supports } });

        const rows = wrapper.findAll('[data-testid="reassign-support"]');
        expect(rows).toHaveLength(2);
        expect(rows[0].text()).toContain('Apoio individual · terça-feira, 10:00–10:45');
        expect(rows.every((row) => !(row.get('input').element as HTMLInputElement).checked)).toBe(true);
        expect(rows.every((row) => row.classes().includes('min-h-11'))).toBe(true);
        expect(wrapper.get('[data-testid="reassign-supports"]').text()).toContain('Os apoios que não escolher ficam como estão.');

        await rows[1].get('input').setValue(true);

        expect(mocks.forms.at(-1)!.supports).toEqual(['sup-2']);
    });

    it('shows no support selection when the outgoing professional has none with the student', () => {
        const wrapper = mount(Reassign, { props: { ...props, supports: [] } });

        expect(wrapper.find('[data-testid="reassign-supports"]').exists()).toBe(false);
        expect(mocks.forms.at(-1)!.supports).toEqual([]);
    });

    it('says that goals in progress are not concluded and stay «Por rever»', () => {
        expect(mount(Reassign, { props }).text()).toContain('Os objetivos em curso não ficam concluídos: ficam «Por rever»');
    });

    it('keeps the targets at least 44 px tall', () => {
        const wrapper = mount(Reassign, { props });

        expect(wrapper.get('[data-testid="reassign-submit"]').classes()).toContain('min-h-11');
        expect(wrapper.get('[data-testid="reassign-professional"]').classes()).toContain('min-h-11');
    });
});
