import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import CollaborationKindPicker from './CollaborationKindPicker.vue';

const kinds = [
    { value: 'observation_monitoring', label: 'Observação e monitorização', note: 'Identificação de barreiras à aprendizagem.' },
    { value: 'reflection_advice', label: 'Reflexão e aconselhamento', note: 'Análise de situações e estratégias inclusivas.' },
    { value: 'other', label: 'Outros', note: 'Pedidos que não se enquadrem nas categorias anteriores. É necessário especificar.' },
];

const shown = (item: { element: Element }): boolean => (item.element as HTMLElement).style.display !== 'none';

function mountPicker(modelValue = '', other = '') {
    return mount(CollaborationKindPicker, {
        props: {
            kinds,
            modelValue,
            other,
            'onUpdate:modelValue': (value: string) => wrapper.setProps({ modelValue: value }),
            'onUpdate:other': (value: string) => wrapper.setProps({ other: value }),
        },
    });
}

let wrapper: ReturnType<typeof mountPicker>;

describe('collaboration/CollaborationKindPicker', () => {
    it('shows the designations in bold, in two columns on a computer and one on a phone', () => {
        wrapper = mountPicker();

        expect(wrapper.find('.grid').classes()).toContain('sm:grid-cols-2');
        const labels = wrapper.findAll('[data-testid="kind-label"]');
        expect(labels.map((label) => label.text())).toEqual(['Observação e monitorização', 'Reflexão e aconselhamento', 'Outros']);
        expect(labels.every((label) => label.classes().includes('font-semibold'))).toBe(true);
    });

    it('shows nothing below the options until a category is chosen, then only the note of the chosen one', async () => {
        wrapper = mountPicker();

        expect(wrapper.get('[data-testid="kind-note"]').text()).toBe('');

        await wrapper.get('input[value="reflection_advice"]').setValue(true);

        const note = wrapper.get('[data-testid="kind-note"]');
        expect(note.text()).toBe('Análise de situações e estratégias inclusivas.');
        expect(note.attributes('aria-live')).toBe('polite');
    });

    it('has an accessible information button per option, outside the label, tied to the radio by aria-describedby', async () => {
        wrapper = mountPicker();

        const button = wrapper.get('button[aria-label="Sobre «Reflexão e aconselhamento»"]');
        expect(button.attributes('type')).toBe('button');
        expect(button.element.closest('label')).toBeNull();

        const radio = wrapper.get('input[value="reflection_advice"]');
        const described = radio.attributes('aria-describedby');
        expect(described).toBeTruthy();
        expect(wrapper.get(`#${described}`).text()).toBe('Análise de situações e estratégias inclusivas.');

        // Clicking the information button does not select the option.
        await button.trigger('click');
        expect((radio.element as HTMLInputElement).checked).toBe(false);
    });

    it('opens the note by hover, keyboard focus and touch, and closes it again', async () => {
        wrapper = mountPicker();
        const option = wrapper.findAll('[data-testid="kind-option"]')[0];
        const button = option.get('[data-testid="kind-info"]');
        const popover = () => option.get('[data-testid="kind-popover"]');

        expect(shown(popover())).toBe(false);

        await button.trigger('mouseenter');
        expect(shown(popover())).toBe(true);
        await button.trigger('mouseleave');
        expect(shown(popover())).toBe(false);

        await button.trigger('focus');
        expect(shown(popover())).toBe(true);
        await button.trigger('blur');
        expect(shown(popover())).toBe(false);

        // Touch: the click toggles it.
        await button.trigger('click');
        expect(shown(popover())).toBe(true);
        expect(button.attributes('aria-expanded')).toBe('true');
        await button.trigger('click');
        expect(shown(popover())).toBe(false);
    });

    it('asks to specify the request type only for «Outros», required and limited to 120 characters', async () => {
        wrapper = mountPicker();

        expect(wrapper.find('[data-testid="kind-other"]').exists()).toBe(false);

        await wrapper.get('input[value="other"]').setValue(true);

        const field = wrapper.get('[data-testid="kind-other"]');
        expect(field.attributes('maxlength')).toBe('120');
        expect(field.attributes('required')).toBeDefined();
        expect(wrapper.text()).toContain('Especifique o tipo de pedido');
        expect(wrapper.get('[data-testid="kind-other-help"]').text()).toContain('O que pretende escreve-se em «Finalidade».');

        await field.setValue('Visita ao espaço');
        expect(wrapper.props('other')).toBe('Visita ao espaço');

        // Changing to another category clears the specification.
        await wrapper.get('input[value="reflection_advice"]').setValue(true);
        expect(wrapper.props('other')).toBe('');
        expect(wrapper.find('[data-testid="kind-other"]').exists()).toBe(false);
    });
});
