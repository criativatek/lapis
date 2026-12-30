// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import HigherEducationEntryCard from './HigherEducationEntryCard.vue';

vi.mock('@inertiajs/vue3', () => ({
    router: { post: vi.fn() },
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots, attrs }) =>
            () =>
                h('a', { ...attrs, href: props.href }, slots.default?.()),
    }),
}));

function card(units: number) {
    return mount(HigherEducationEntryCard, {
        props: { entry: { href: '/superior', units } },
    });
}

describe('HigherEducationEntryCard', () => {
    it('sem unidades, diz que não são precisas disciplinas nem turmas', () => {
        const wrapper = card(0);

        expect(wrapper.get('h2').text()).toBe(
            'As suas unidades curriculares ficam no Ensino Superior',
        );
        expect(wrapper.text()).toContain(
            'não precisa de disciplinas nem de turmas',
        );
        expect(
            wrapper
                .get('[data-test="higher-education-entry-open"]')
                .attributes('href'),
        ).toBe('/superior');
        // Diz-se que a dispensa é só desta sessão.
        expect(
            wrapper
                .get('[data-test="higher-education-entry-also-school"]')
                .attributes('aria-describedby'),
        ).toBe('higher-education-entry-session-hint');
        expect(
            wrapper.get('#higher-education-entry-session-hint').text(),
        ).toContain('oculto até terminar a sessão');
    });

    it('conta as unidades curriculares que já existem, no singular e no plural', () => {
        expect(card(1).text()).toContain(
            'A sua unidade curricular está no Ensino Superior.',
        );
        expect(card(3).text()).toContain(
            'As suas 3 unidades curriculares estão no Ensino Superior.',
        );
    });

    it('os dois botões têm alvo de toque de 44 px no telemóvel', () => {
        const wrapper = card(0);

        expect(
            wrapper
                .get('[data-test="higher-education-entry-also-school"]')
                .classes(),
        ).toContain('min-h-11');
        // O principal é o próprio botão (as-child): a classe passa para a ligação.
        expect(
            wrapper.get('[data-test="higher-education-entry-open"]').classes(),
        ).toContain('min-h-11');
    });
});
