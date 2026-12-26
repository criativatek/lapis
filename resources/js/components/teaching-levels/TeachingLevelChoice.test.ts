// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import TeachingLevelChoice from './TeachingLevelChoice.vue';

function choice(modelValue: 'school' | 'higher' | 'both' | null) {
    return mount(TeachingLevelChoice, {
        props: { modelValue, legend: 'Em que nível de ensino leciona?' },
    });
}

describe('TeachingLevelChoice', () => {
    it('não marca nenhuma opção quando não há escolha', () => {
        const radios = choice(null).findAll('input[type="radio"]');

        expect(radios).toHaveLength(3);
        expect(
            radios.filter(
                (radio) => (radio.element as HTMLInputElement).checked,
            ),
        ).toHaveLength(0);
    });

    it('é um grupo de rádio com legenda e devolve o valor escolhido', async () => {
        const wrapper = choice(null);

        expect(wrapper.find('fieldset legend').text()).toBe(
            'Em que nível de ensino leciona?',
        );
        await wrapper.find('input[value="both"]').trigger('change');

        expect(wrapper.emitted('update:modelValue')).toEqual([['both']]);
    });
});
