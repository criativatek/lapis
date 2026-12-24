import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Create from './Create.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { visit: vi.fn() },
}));

/** O seletor de turma (sem turma na rota): o formulário do elemento não entra aqui. */
describe('instruments/Create — escolher a turma', () => {
    it('sem turmas, diz porquê e oferece «Criar turma»', () => {
        const wrapper = mount(Create, { props: { classes: [] }, global: { stubs: { InstrumentForm: true } } });

        const empty = wrapper.get('[data-test="picker-empty"]');
        expect(empty.text()).toContain('Ainda não tem nenhuma turma sua.');
        expect(empty.text()).toContain('Cada elemento de avaliação pertence a uma turma.');
        expect(empty.get('a[href="/classes/create"]').text()).toBe('Criar turma');
    });

    it('com turmas, mostra o seletor e «Continuar»', () => {
        const wrapper = mount(Create, { props: { classes: [{ ulid: '01CLASS', label: '7.º A' }] }, global: { stubs: { InstrumentForm: true } } });

        expect(wrapper.find('[data-test="picker-empty"]').exists()).toBe(false);
        expect(wrapper.get('#picker-class').text()).toContain('7.º A');
        expect(wrapper.get('button[type="submit"]').text()).toBe('Continuar');
    });
});
