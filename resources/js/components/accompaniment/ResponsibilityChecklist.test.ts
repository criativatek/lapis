import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ResponsibilityChecklist from './ResponsibilityChecklist.vue';

const options = [
    { value: 'direct_support', label: 'Apoio direto' },
    { value: 'co_teaching', label: 'Coadjuvação em sala' },
    { value: 'tutoring', label: 'Tutoria' },
];

function mountWith(modelValue: string[], error?: string) {
    return mount(ResponsibilityChecklist, { props: { options, modelValue, error } });
}

describe('accompaniment/ResponsibilityChecklist', () => {
    it('offers every responsibility as a touch-sized checkbox and ticks the ones held', () => {
        const wrapper = mountWith(['tutoring', 'direct_support']);
        const boxes = wrapper.findAll('input[type="checkbox"]');

        expect(wrapper.findAll('label').map((label) => label.text())).toEqual(['Apoio direto', 'Coadjuvação em sala', 'Tutoria']);
        expect(boxes.map((box) => (box.element as HTMLInputElement).checked)).toEqual([true, false, true]);
        expect(wrapper.findAll('label').every((label) => label.classes().includes('min-h-11'))).toBe(true);
        expect(boxes.every((box) => box.classes().includes('size-5'))).toBe(true);
    });

    it('emits the list in the order of the vocabulary, whatever the order of the clicks', async () => {
        const wrapper = mountWith(['tutoring']);

        await wrapper.find('input[value="direct_support"]').setValue(true);

        expect(wrapper.emitted('update:modelValue')!.at(-1)).toEqual([['direct_support', 'tutoring']]);
    });

    it('lets one be removed and says that at least one is needed when none is left', async () => {
        const wrapper = mountWith(['tutoring']);

        expect(wrapper.find('[data-testid="responsibility-required"]').exists()).toBe(false);

        await wrapper.find('input[value="tutoring"]').setValue(false);
        expect(wrapper.emitted('update:modelValue')!.at(-1)).toEqual([[]]);

        await wrapper.setProps({ modelValue: [] });
        expect(wrapper.find('[data-testid="responsibility-required"]').text()).toContain('Escolha pelo menos uma responsabilidade');
    });

    it('tells responsibilities apart from the modalities of the supports and shows the server error', () => {
        const wrapper = mountWith([], 'Escolha pelo menos uma responsabilidade.');

        expect(wrapper.text()).toContain('A modalidade de cada apoio escolhe-se no próprio apoio');
        expect(wrapper.find('fieldset').attributes('aria-describedby')).toBe('responsibilities-hint');
        expect(wrapper.text()).toContain('Escolha pelo menos uma responsabilidade.');
    });
});
