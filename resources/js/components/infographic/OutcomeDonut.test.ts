import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import OutcomeDonut from './OutcomeDonut.vue';

/**
 * D-4: a classificação negativa é dita em tom neutro — nem anel rosa nem
 * triângulo de alerta. Continua distinguível sem cor: ícone próprio, palavra,
 * contagem e percentagem em cada linha.
 */
describe('OutcomeDonut — classificação negativa em tom neutro', () => {
    const wrapper = mount(OutcomeDonut, { props: { succeeded: 4, failed: 2, successShare: '66,7%', failureShare: '33,3%' } });

    it('não usa vermelho, rosa nem o triângulo de alerta', () => {
        expect(wrapper.html()).not.toMatch(/rose-|red-|lucide-triangle-alert/);
    });

    it('a linha da negativa tem ícone próprio, palavra, contagem e percentagem', () => {
        const icon = wrapper.get('[data-test="outcome-negative-icon"]');
        expect(icon.classes()).toContain('lucide-minus');
        expect(icon.attributes('aria-hidden')).toBe('true');
        expect(wrapper.text()).toContain('Classificação negativa');
        expect(wrapper.text()).toContain('33,3%');
    });
});
