import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import InstrumentImportBox from './InstrumentImportBox.vue';

describe('InstrumentImportBox', () => {
    it('o seletor tem nome acessível: a etiqueta está associada a ele', () => {
        const wrapper = mount(InstrumentImportBox, {
            props: { instruments: [] },
        });

        const select = wrapper.get('[data-testid="import-select"]');
        const label = wrapper.get('label');

        expect(select.attributes('id')).toBeTruthy();
        expect(label.attributes('for')).toBe(select.attributes('id'));
        expect(label.text()).toBe('Importar de outro elemento de avaliação');
    });
});
