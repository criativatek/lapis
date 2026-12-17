import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Edit from './Edit.vue';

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

describe('accompaniment/Edit', () => {
    const props = {
        accompaniment: { ulid: 'acc-1', responsibility_label: 'Tutoria', purpose: 'Apoiar a leitura.', shared_note: null },
        area: { organization: false },
    };

    it('warns not to write diagnoses or health data and says who reads each text', () => {
        const wrapper = mount(Edit, { props });

        expect(wrapper.find('[data-testid="sensitive-text-hint"]').text()).toContain('Não escreva diagnósticos nem dados de saúde');
        expect(wrapper.text()).toContain('Só quem acompanha o aluno lê este texto.');
        expect(wrapper.text()).toContain('Leem-no os professores das turmas do aluno');
    });

    it('asks only for what to do in class, without diagnoses, clinical information or repetition', () => {
        const wrapper = mount(Edit, { props });

        expect(wrapper.find('label[for="shared-note"]').text()).toBe('O que fazer na aula com este aluno');

        const help = wrapper.find('[data-testid="class-guidance-help"]').text();
        expect(help).toContain('Não escreva diagnósticos nem informação clínica.');
        expect(help).toContain('Não repita o perfil pedagógico, as medidas nem os objetivos partilhados.');
        expect(wrapper.find('#shared-note').attributes('aria-describedby')).toBe('shared-note-help');
    });

    it('sends what was typed in the class guidance field', async () => {
        const wrapper = mount(Edit, { props });

        await wrapper.find('#shared-note').setValue('Dar instruções uma de cada vez.');

        expect(mocks.forms.at(-1)!.shared_note).toBe('Dar instruções uma de cada vez.');
    });

    it('starts from what was written and saves through the one update route', async () => {
        const wrapper = mount(Edit, { props });

        expect((wrapper.find('#purpose').element as HTMLTextAreaElement).value).toBe('Apoiar a leitura.');

        await wrapper.find('form').trigger('submit');

        expect(mocks.forms.at(-1)!.put).toHaveBeenCalledWith('/acompanhamento/acc-1', expect.anything());
    });
});
