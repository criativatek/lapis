import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import type { GoalIndicator, ObservationOptions } from '@/lib/studentGoals';
import GoalObservationQuickAdd from './GoalObservationQuickAdd.vue';

const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[] }));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({ ...data, errors: {}, processing: false, post: vi.fn(), reset: vi.fn() });
        mocks.forms.push(form);

        return form;
    },
}));

const options: ObservationOptions = {
    scaleLevels: [
        { value: 'emerging', label: 'Emergente' },
        { value: 'developing', label: 'Em desenvolvimento' },
    ],
    autonomyLevels: [
        { value: 'independent', label: 'Sem apoio' },
        { value: 'occasional_support', label: 'Apoio pontual' },
    ],
    performances: [
        { value: 'as_expected', label: 'Dentro do esperado' },
        { value: 'above_expected', label: 'Acima do esperado' },
    ],
    today: '2026-10-15',
};

function indicator(type: string, unit: string | null = null): GoalIndicator {
    return { type, label: type, unit, target: null, target_label: null };
}

function mountWith(type: string, unit: string | null = null) {
    return mount(GoalObservationQuickAdd, { props: { goalUlid: 'goal-1', indicator: indicator(type, unit), options } });
}

describe('GoalObservationQuickAdd', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('records an observation in two taps: a level, then «Registar»', async () => {
        const wrapper = mountWith('narrative');
        const submit = wrapper.get('[data-testid="quick-add-submit"]');

        expect(submit.attributes('disabled')).toBeDefined();

        await wrapper.findAll('[data-testid="chip-autonomy"]')[1].trigger('click');
        expect(wrapper.findAll('[data-testid="chip-autonomy"]')[1].attributes('aria-pressed')).toBe('true');
        expect(submit.attributes('disabled')).toBeUndefined();

        await wrapper.get('form').trigger('submit');

        const form = mocks.forms.at(-1)!;
        expect(form.autonomy_level).toBe('occasional_support');
        expect(form.post).toHaveBeenCalledWith('/acompanhamento/objetivos/goal-1/observacoes', expect.objectContaining({ preserveScroll: true }));
    });

    it('keeps autonomy and performance apart, and a second tap clears a chip', async () => {
        const wrapper = mountWith('narrative');

        await wrapper.findAll('[data-testid="chip-autonomy"]')[0].trigger('click');
        await wrapper.findAll('[data-testid="chip-performance"]')[1].trigger('click');

        const form = mocks.forms.at(-1)!;
        expect(form.autonomy_level).toBe('independent');
        expect(form.performance).toBe('above_expected');

        await wrapper.findAll('[data-testid="chip-performance"]')[1].trigger('click');
        expect(form.performance).toBe('');
    });

    it('offers a number only for numeric indicators, and scale levels only for the qualitative scale', () => {
        expect(mountWith('narrative').find('[data-testid="value-input"]').exists()).toBe(false);
        expect(mountWith('narrative').find('[data-testid="chip-scale"]').exists()).toBe(false);

        const frequency = mountWith('frequency', 'vezes por sessão');
        expect(frequency.find('[data-testid="value-input"]').exists()).toBe(true);
        expect(frequency.text()).toContain('vezes por sessão');
        expect(frequency.find('[data-testid="chip-scale"]').exists()).toBe(false);

        expect(mountWith('percentage').text()).toContain('%');
        expect(mountWith('duration').text()).toContain('minutos');

        const scale = mountWith('qualitative_scale');
        expect(scale.findAll('[data-testid="chip-scale"]').map((chip) => chip.text())).toEqual(['Emergente', 'Em desenvolvimento']);
        expect(scale.find('[data-testid="value-input"]').exists()).toBe(false);
    });

    it('names the autonomy chips as the indicator when the goal is measured by autonomy', () => {
        expect(mountWith('autonomy_level').text()).toContain('Nível de autonomia (indicador)');
        expect(mountWith('narrative').text()).toContain('Autonomia / apoio');
    });

    it('hides the note and another day behind «Mais», with the warning about diagnoses', async () => {
        const wrapper = mountWith('narrative');

        expect(wrapper.find('[data-testid="note-input"]').exists()).toBe(false);

        await wrapper.findAll('button').find((button) => button.text().startsWith('Mais'))!.trigger('click');

        expect(wrapper.find('[data-testid="note-input"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Não escreva diagnósticos nem dados de saúde');
    });

    it('keeps every target at least 44 px tall', () => {
        const wrapper = mountWith('qualitative_scale');

        for (const button of wrapper.findAll('button')) {
            expect(button.classes().join(' ')).toMatch(/min-h-11/);
        }
    });
});
