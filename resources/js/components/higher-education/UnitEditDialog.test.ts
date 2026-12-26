import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import UnitEditDialog from './UnitEditDialog.vue';

const put = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => ({
        ...data,
        errors: {},
        processing: false,
        clearErrors: vi.fn(),
        put,
    }),
}));

const passthrough = defineComponent({
    setup:
        (_, { slots }) =>
        () =>
            h('div', slots.default?.()),
});

describe('corrigir unidade curricular', () => {
    it('mostra o que está e o que estava, e envia para a unidade', async () => {
        const wrapper = mount(UnitEditDialog, {
            props: {
                base: '/superior/unidades/u1',
                unit: { name: 'Nome Atual', code: 'UC1', label: 'T1' },
                open: true,
                history: [
                    {
                        previous: {
                            name: 'Nome Antigo',
                            code: 'UC0',
                            label: 'T1',
                        },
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

        expect(
            (wrapper.get('#edit-unit-name').element as HTMLInputElement).value,
        ).toBe('Nome Atual');
        expect(wrapper.text()).toContain('Antes: Nome Antigo · UC0 · T1');

        await wrapper.get('form').trigger('submit');
        (wrapper.emitted('submit')?.[0]?.[0] as () => void)();

        expect(put).toHaveBeenCalledWith(
            '/superior/unidades/u1',
            expect.objectContaining({ preserveScroll: true }),
        );
    });
});
