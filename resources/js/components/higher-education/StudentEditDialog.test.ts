import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import StudentEditDialog from './StudentEditDialog.vue';

const put = vi.hoisted(() => vi.fn());
const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => ({
        ...data,
        errors: {},
        processing: false,
        clearErrors: vi.fn(),
        put,
        post,
    }),
}));

const passthrough = defineComponent({
    setup:
        (_, { slots }) =>
        () =>
            h('div', slots.default?.()),
});

function open() {
    return mount(StudentEditDialog, {
        props: {
            base: '/superior/unidades/u1',
            student: { enrollment: 'e1', name: 'Nome Errado', number: 'F01' },
            history: [
                {
                    previous: { name: 'Nome Antigo', number: null },
                    new: { name: 'Nome Errado', number: 'F01' },
                    by: 'Docente',
                    at: '2026-12-26T10:00:00+00:00',
                },
            ],
        },
        global: {
            stubs: {
                Dialog: passthrough,
                DialogContent: passthrough,
                DialogDescription: passthrough,
                DialogFooter: passthrough,
                DialogHeader: passthrough,
                DialogTitle: passthrough,
            },
        },
    });
}

describe('corrigir estudante', () => {
    it('mostra os dados atuais e o valor anterior', () => {
        const wrapper = open();

        expect(
            (wrapper.get('#edit-student-name').element as HTMLInputElement)
                .value,
        ).toBe('Nome Errado');
        expect(wrapper.get('[data-test="student-history"]').text()).toContain(
            'Antes: Nome Antigo · sem número',
        );
    });

    it('só anula depois de confirmar, e diz o que fica guardado', async () => {
        const wrapper = open();
        await wrapper.setProps({ records: '2 classificações' });

        expect(wrapper.text()).not.toContain('Pode repor');
        await wrapper.get('[data-test="annul-start"]').trigger('click');
        expect(wrapper.text()).toContain('2 classificações');

        const forms = wrapper.findAll('form');
        await forms[forms.length - 1].trigger('submit');
        (wrapper.emitted('submit')?.[0]?.[0] as () => void)();

        expect(post).toHaveBeenCalledWith(
            '/superior/unidades/u1/estudantes/e1/anular',
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('entrega o pedido à página, que o envia para a inscrição certa', async () => {
        const wrapper = open();

        await wrapper.get('form').trigger('submit');
        const request = wrapper.emitted('submit')?.[0]?.[0] as () => void;
        request();

        expect(put).toHaveBeenCalledWith(
            '/superior/unidades/u1/estudantes/e1',
            expect.objectContaining({ preserveScroll: true }),
        );
    });
});
