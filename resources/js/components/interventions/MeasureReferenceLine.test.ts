import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import MeasureReferenceLine from './MeasureReferenceLine.vue';

const reference = {
    kind: 'measure',
    group: 'additional',
    group_label: 'Medidas adicionais — artigo 10.º',
    label: 'Implementação de metodologias e estratégias de ensino estruturado',
    level_label: 'Medida adicional',
    reference: 'art. 10.º, n.º 4, al. d)',
    wording: 'DL 54/2018, na redação do DL 208/2026',
};

describe('MeasureReferenceLine', () => {
    it('shows group, designation and reference', () => {
        const text = mount(MeasureReferenceLine, { props: { reference } }).text();

        expect(text).toContain('Medidas adicionais — artigo 10.º');
        expect(text).toContain('Implementação de metodologias e estratégias de ensino estruturado');
        expect(text).toContain('art. 10.º, n.º 4, al. d)');
        expect(text).not.toContain('DL 54/2018');
    });

    it('can hide the group and show the wording', () => {
        const wrapper = mount(MeasureReferenceLine, { props: { reference, showGroup: false, showWording: true } });

        expect(wrapper.find('[data-testid="measure-reference-group"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('DL 54/2018, na redação do DL 208/2026');
    });

    it('an option with no legal reference shows no citation', () => {
        const wrapper = mount(MeasureReferenceLine, { props: { reference: { ...reference, group: 'other', reference: null, wording: null } } });

        expect(wrapper.find('[data-testid="measure-reference-citation"]').exists()).toBe(false);
    });
});
