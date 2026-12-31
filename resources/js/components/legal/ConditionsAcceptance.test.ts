// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ConditionsAcceptance from './ConditionsAcceptance.vue';

// Dados fictícios.
const acceptance = {
    label: 'Li e aceito os Termos de Utilização, o Acordo de Tratamento de Dados, quando aplicável, e a Declaração de Responsabilidade do Utilizador. Tomei conhecimento da Política de Privacidade.',
    segments: [
        { text: 'Li e aceito os ' },
        { text: 'Termos de Utilização', href: '/termos' },
        { text: ', o ' },
        { text: 'Acordo de Tratamento de Dados', href: '/tratamento-de-dados' },
        { text: ', quando aplicável, e a ' },
        {
            text: 'Declaração de Responsabilidade do Utilizador',
            href: '/termos#declaracao-de-responsabilidade',
        },
        { text: '. Tomei conhecimento da ' },
        { text: 'Política de Privacidade', href: '/privacidade' },
        { text: '.' },
    ],
    text_hash: 'a'.repeat(64),
    versions: { declaration_version: '2027-01-08' },
};

describe('ConditionsAcceptance', () => {
    it('é uma só caixa, desmarcada, com a frase aprovada e os quatro documentos em separador novo', () => {
        const wrapper = mount(ConditionsAcceptance, { props: { acceptance } });
        const boxes = wrapper.findAll('input[type="checkbox"]');

        expect(boxes).toHaveLength(1);
        expect((boxes[0].element as HTMLInputElement).checked).toBe(false);
        expect(boxes[0].attributes('name')).toBe('accept_conditions');

        const label = wrapper.get('label[for="accept_conditions"]');
        expect(
            label
                .text()
                .replace(' (abre num separador novo)', '')
                .replace(/ \(abre num separador novo\)/g, ''),
        ).toBe(acceptance.label);

        const links = label.findAll('a');
        expect(links.map((link) => link.attributes('href'))).toEqual([
            '/termos',
            '/tratamento-de-dados',
            '/termos#declaracao-de-responsabilidade',
            '/privacidade',
        ]);
        links.forEach((link) => {
            expect(link.attributes('aria-describedby')).toBe(
                'conditions-new-tab',
            );
            expect(link.attributes('target')).toBe('_blank');
            expect(link.attributes('rel')).toContain('noopener');
        });

        // O hash do texto apresentado segue com o formulário.
        expect(
            wrapper
                .get('input[name="conditions_text_hash"]')
                .attributes('value'),
        ).toBe(acceptance.text_hash);
        // No registo, diz que o que se escreveu fica.
        expect(wrapper.text()).toContain(
            'Os documentos abrem num separador novo: o que já escreveu fica aqui.',
        );
        expect(wrapper.get('#conditions-new-tab').text()).toBe(
            'Abre num separador novo.',
        );
        // Sem declaração por extenso nem caixas adicionais.
        expect(wrapper.text()).not.toContain(
            'Ao utilizar o Lapispro, o utilizador declara',
        );
    });

    it('mostra o erro do servidor, e um texto novo volta a deixar a caixa por assinalar', async () => {
        const wrapper = mount(ConditionsAcceptance, {
            props: {
                acceptance,
                errors: {
                    accept_conditions:
                        'Para continuar, assinale a caixa de aceitação das condições de utilização.',
                },
            },
        });

        expect(wrapper.text()).toContain('Para continuar, assinale a caixa');
        expect(
            wrapper.get('input[type="checkbox"]').attributes('aria-invalid'),
        ).toBe('true');

        await wrapper.get('input[type="checkbox"]').setValue(true);
        await wrapper.setProps({
            acceptance: { ...acceptance, text_hash: 'b'.repeat(64) },
        });

        expect(
            (wrapper.get('input[type="checkbox"]').element as HTMLInputElement)
                .checked,
        ).toBe(false);
    });
});
