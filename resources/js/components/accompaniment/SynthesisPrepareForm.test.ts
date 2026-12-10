import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import type { SynthesisPreset } from '@/lib/syntheses';
import SynthesisPrepareForm from './SynthesisPrepareForm.vue';

const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[] }));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({ ...data, errors: {}, processing: false, post: vi.fn(), reset: vi.fn() });
        mocks.forms.push(form);

        return form;
    },
}));

const presets: SynthesisPreset[] = [
    { key: 'period', label: '1.º Período', starts_on: '2026-09-14', ends_on: '2026-10-15' },
    { key: 'last_30_days', label: 'Últimos 30 dias', starts_on: '2026-09-16', ends_on: '2026-10-15' },
];

describe('SynthesisPrepareForm', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('opens in place and prepares a draft for the student of the page with the first preset', async () => {
        const wrapper = mount(SynthesisPrepareForm, { props: { presets, studentUlid: 'stu-1' } });

        expect(wrapper.find('form').exists()).toBe(false);
        await wrapper.get('[data-testid="synthesis-open"]').trigger('click');

        // O aluno está fixo: não há escolha de aluno.
        expect(wrapper.find('[data-testid="synthesis-student"]').exists()).toBe(false);
        expect(wrapper.findAll('[data-testid="synthesis-preset"]')).toHaveLength(2);
        expect(wrapper.text()).toContain('14/09/2026 a 15/10/2026');
        expect(wrapper.text()).toContain('Nada é concluído por si');

        await wrapper.get('form').trigger('submit');

        const form = mocks.forms.at(-1)!;
        expect(form.preset).toBe('period');
        expect(form.post).toHaveBeenCalledWith('/acompanhamento/alunos/stu-1/sinteses', expect.anything());
    });

    it('needs both dates for another interval', async () => {
        const wrapper = mount(SynthesisPrepareForm, { props: { presets, studentUlid: 'stu-1' } });
        await wrapper.get('[data-testid="synthesis-open"]').trigger('click');

        await wrapper.get('[data-testid="synthesis-preset-custom"] input').setValue(true);
        const submit = wrapper.get('[data-testid="synthesis-submit"]');
        expect(submit.attributes('disabled')).toBeDefined();

        await wrapper.get('[data-testid="synthesis-from"]').setValue('2026-10-01');
        expect(submit.attributes('disabled')).toBeDefined();
        await wrapper.get('[data-testid="synthesis-to"]').setValue('2026-10-10');
        expect(submit.attributes('disabled')).toBeUndefined();

        await wrapper.get('form').trigger('submit');
        const form = mocks.forms.at(-1)!;
        expect(form.preset).toBe('custom');
        expect(form.starts_on).toBe('2026-10-01');
        expect(form.ends_on).toBe('2026-10-10');
    });

    it('lets the professional choose the student from the overview', async () => {
        const wrapper = mount(SynthesisPrepareForm, {
            props: {
                presets,
                students: [
                    { ulid: 'stu-a', identification: 'A. A.' },
                    { ulid: 'stu-b', identification: 'B. B.' },
                ],
            },
        });
        await wrapper.get('[data-testid="synthesis-open"]').trigger('click');

        await wrapper.get('[data-testid="synthesis-student"]').setValue('stu-b');
        await wrapper.get('form').trigger('submit');

        expect(mocks.forms.at(-1)!.post).toHaveBeenCalledWith('/acompanhamento/alunos/stu-b/sinteses', expect.anything());
    });

    it('keeps every control at least 44 px tall for the phone', async () => {
        const wrapper = mount(SynthesisPrepareForm, { props: { presets, studentUlid: 'stu-1' } });
        await wrapper.get('[data-testid="synthesis-open"]').trigger('click');

        for (const control of wrapper.findAll('[data-testid="synthesis-preset"], [data-testid="synthesis-submit"]')) {
            expect(control.classes()).toContain('min-h-11');
        }
    });
});
