import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import RewritePreview from './RewritePreview.vue';
import type { RewriteSuggestion } from './RewritePreview.vue';

const NOTE =
    'A IA apoia a redação e pode cometer erros. Reveja o texto proposto antes de o usar.';

const suggestion: RewriteSuggestion = {
    section: '01JSECTION',
    section_key: 'summary',
    heading: 'Síntese',
    mode: 'improve',
    mode_label: 'Aperfeiçoar',
    current: 'Texto atual da secção.',
    text: 'Texto proposto.',
    provider: 'Motor de teste',
    model: 'teste',
    pseudonymised: true,
    message: null,
};

describe('RewritePreview — nota de que a IA pode errar', () => {
    it('mostra a nota junto da sugestão, sem retirar nada do que já lá estava', () => {
        const wrapper = mount(RewritePreview, {
            props: { suggestion, busy: false },
        });

        expect(wrapper.get('[data-ai-generated="true"]').text()).toContain(
            NOTE,
        );
        expect(wrapper.text()).toContain('Texto proposto.');
        expect(wrapper.text()).toContain('nomes substituídos no envio');
        expect(wrapper.text()).toContain('Nada foi alterado.');
        expect(
            wrapper.findAll('button').map((button) => button.text()),
        ).toEqual(['Usar sugestão', 'Voltar a tentar', 'Manter atual']);
        expect(wrapper.find('input').exists()).toBe(false);
    });

    it('não a mostra quando o pedido foi recusado e não há texto', () => {
        const wrapper = mount(RewritePreview, {
            props: {
                suggestion: {
                    ...suggestion,
                    text: null,
                    message: 'O texto original foi mantido.',
                },
                busy: false,
            },
        });

        expect(wrapper.text()).toContain('O texto original foi mantido.');
        expect(wrapper.text()).not.toContain('pode cometer erros');
    });
});
