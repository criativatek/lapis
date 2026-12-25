import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, nextTick, reactive } from 'vue';
import Create from './Create.vue';

const captured: {
    initial: Record<string, unknown> | null;
    form: { periods: { sequence: number }[]; errors: Record<string, string> } | null;
} = { initial: null, form: null };

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    useForm: (data: Record<string, unknown>) => {
        captured.initial = JSON.parse(JSON.stringify(data));

        captured.form = reactive({ ...data, errors: {}, processing: false, submit: vi.fn() }) as unknown as typeof captured.form;

        return captured.form;
    },
}));

const suggestion = {
    label: '2026/2027',
    starts_on: '2026-09-01',
    ends_on: '2027-08-31',
    status: 'active',
    periods: [
        { label: '1.º Semestre', kind: 'semester', sequence: 1, starts_on: '2026-09-01', ends_on: '2027-01-31' },
        { label: '2.º Semestre', kind: 'semester', sequence: 2, starts_on: '2027-02-01', ends_on: '2027-08-31' },
    ],
};

const statuses = [
    { value: 'draft', label: 'Rascunho' },
    { value: 'active', label: 'Ativo' },
];

describe('academic-years/Create — valores iniciais', () => {
    it('o formulário arranca com o ano habitual sugerido e «Ativo», e o seletor continua a poder mudar', () => {
        const wrapper = mount(Create, { props: { statuses, periodKinds: [{ value: 'semester', label: 'Semestre' }], suggestion } });

        expect(captured.initial).toMatchObject({ label: '2026/2027', starts_on: '2026-09-01', ends_on: '2027-08-31', status: 'active', country_code: 'PT', region_code: null });
        expect((captured.initial?.periods as unknown[]).length).toBe(2);
        expect(wrapper.findAll('select#status option').map((option) => option.text())).toEqual(['Rascunho', 'Ativo']);
    });

    it('sem sugestão mantém o formulário vazio em rascunho, como era', () => {
        mount(Create, { props: { statuses, periodKinds: [{ value: 'semester', label: 'Semestre' }] } });

        expect(captured.initial).toMatchObject({ label: '', starts_on: '', status: 'draft' });
    });
});

describe('academic-years/Create — formulário progressivo', () => {
    it('cada período pede nome e datas; o tipo e a ordem ficam recolhidos e ditos no resumo', () => {
        const wrapper = mount(Create, { props: { statuses, periodKinds: [{ value: 'semester', label: 'Semestre' }], suggestion } });
        const more = wrapper.findAll('[data-test="period-more"]');

        expect(more).toHaveLength(2);
        expect(more[1]!.attributes('open')).toBeUndefined();
        expect(more[1]!.get('summary').text()).toBe('Tipo e ordem: Semestre, 2.º');
        expect(more[1]!.find('input#period-seq-1').exists()).toBe(true);
    });

    it('a ordem repetida (erro em «periods») abre o grupo, que de outro modo ficaria recolhido', async () => {
        const wrapper = mount(Create, { props: { statuses, periodKinds: [{ value: 'semester', label: 'Semestre' }], suggestion } });

        // Remover o primeiro de dois e acrescentar outro dá duas ordens «2».
        await wrapper.get('button[aria-label="Remover período"]').trigger('click');
        await wrapper.findAll('button').find((button) => button.text().includes('Adicionar período'))!.trigger('click');
        expect(captured.form!.periods.map((period) => period.sequence)).toEqual([2, 2]);

        captured.form!.errors.periods = 'Cada período deve ter uma ordem distinta.';
        await nextTick();

        for (const more of wrapper.findAll('[data-test="period-more"]')) {
            expect(more.attributes('open')).toBeDefined();
        }
    });
});
