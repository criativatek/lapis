import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import MeasureTransitionForm from './MeasureTransitionForm.vue';

const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[] }));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({ ...data, errors: {}, processing: false, post: vi.fn() });
        mocks.forms.push(form);

        return form;
    },
}));

const decisions = [
    { value: 'maintain', label: 'Manter', requires_grounds: false, continues: true },
    { value: 'reformulate', label: 'Ajustar', requires_grounds: true, continues: true },
    { value: 'cease', label: 'Terminar', requires_grounds: true, continues: false },
];
const implementations = [{ value: 'as_planned', label: 'Como previsto' }];
const adequacies = [{ value: 'adequate', label: 'Adequada' }];

function mountForm() {
    return mount(MeasureTransitionForm, { props: { measureUlid: 'medida-1', decisions, implementations, adequacies } });
}

describe('MeasureTransitionForm', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('comes with nothing chosen: without an express decision it does not send', async () => {
        const wrapper = mountForm();
        const submit = wrapper.get('[data-testid="transition-submit"]');

        expect(submit.attributes('disabled')).toBeDefined();

        for (const option of decisions) {
            expect(wrapper.get(`[data-testid="transition-decision-${option.value}"]`).attributes('aria-checked')).toBe('false');
        }

        await wrapper.get('form').trigger('submit');
        expect(mocks.forms.at(-1)!.post).not.toHaveBeenCalled();
    });

    it('«Manter» sends without grounds and says the measure continues here', async () => {
        const wrapper = mountForm();

        await wrapper.get('[data-testid="transition-decision-maintain"]').trigger('click');

        expect(wrapper.get('[data-testid="transition-decision-maintain"]').attributes('aria-checked')).toBe('true');
        expect(wrapper.text()).toContain('A medida continua neste acompanhamento');
        expect(wrapper.get('[data-testid="transition-submit"]').attributes('disabled')).toBeUndefined();

        await wrapper.get('form').trigger('submit');
        expect(mocks.forms.at(-1)!.post).toHaveBeenCalledWith('/acompanhamento/medidas/medida-1/transicao', expect.objectContaining({ preserveScroll: true }));
        expect(mocks.forms.at(-1)!.decision).toBe('maintain');
    });

    it('«Ajustar» and «Terminar» ask for the grounds before sending', async () => {
        const wrapper = mountForm();

        await wrapper.get('[data-testid="transition-decision-cease"]').trigger('click');
        expect(wrapper.text()).toContain('Fundamento (obrigatório)');
        expect(wrapper.text()).toContain('A medida fica na história');
        expect(wrapper.get('[data-testid="transition-submit"]').attributes('disabled')).toBeDefined();

        await wrapper.get('[data-testid="transition-notes"]').setValue('   ');
        expect(wrapper.get('[data-testid="transition-submit"]').attributes('disabled')).toBeDefined();

        await wrapper.get('[data-testid="transition-notes"]').setValue('Os objetivos foram atingidos.');
        expect(wrapper.get('[data-testid="transition-submit"]').attributes('disabled')).toBeUndefined();

        await wrapper.get('[data-testid="transition-decision-reformulate"]').trigger('click');
        await wrapper.get('form').trigger('submit');
        expect(mocks.forms.at(-1)!.decision).toBe('reformulate');
        expect(mocks.forms.at(-1)!.post).toHaveBeenCalledTimes(1);
    });

    it('keeps every target at least 44 px tall and warns about sensitive text', () => {
        const wrapper = mountForm();

        for (const option of decisions) {
            expect(wrapper.get(`[data-testid="transition-decision-${option.value}"]`).classes()).toContain('min-h-11');
        }

        expect(wrapper.get('[data-testid="transition-submit"]').classes()).toContain('min-h-11');
        expect(wrapper.find('[data-testid="sensitive-text-hint"]').exists()).toBe(true);
    });
});
