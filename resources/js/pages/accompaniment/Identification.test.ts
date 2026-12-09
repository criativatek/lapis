import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Identification from './Identification.vue';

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
    student: { ulid: 's-1', pseudonym: 'ALU-AB12', kind: 'name' as const, text: 'Nome Fictício' },
    area: { organization: false },
};

describe('accompaniment/Identification', () => {
    it('starts from the stored identification and says the pseudonym never changes', () => {
        const wrapper = mount(Identification, { props });

        expect(wrapper.text()).toContain('ALU-AB12');
        expect((wrapper.find('#identification-text').element as HTMLInputElement).value).toBe('Nome Fictício');
    });

    it('offers the pseudonym alone, which hides the text field and says it removes what was stored', async () => {
        const wrapper = mount(Identification, { props });

        await wrapper.find('input[value="pseudonym"]').setValue(true);

        expect(wrapper.find('#identification-text').exists()).toBe(false);
        expect(wrapper.text()).toContain('remove o nome ou as iniciais guardados');
        expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeUndefined();
    });

    it('does not let a name or initials be saved empty', async () => {
        const wrapper = mount(Identification, { props });

        await wrapper.find('#identification-text').setValue('  ');

        expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeDefined();
    });

    it('saves through the one update route', async () => {
        const wrapper = mount(Identification, { props });

        await wrapper.find('form').trigger('submit');

        expect(mocks.forms.at(-1)!.put).toHaveBeenCalledWith('/acompanhamento/alunos/s-1/identificacao', expect.anything());
    });
});
