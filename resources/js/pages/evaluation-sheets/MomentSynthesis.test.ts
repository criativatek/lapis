import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { AssessmentMomentSummary, YearSynthesisDocument } from '@/types';
import MomentSynthesis from './MomentSynthesis.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
}));

const moment = {
    ulid: 'my',
    kind: 'year_final',
    kind_label: 'Final do ano letivo',
    title: 'Final do ano letivo 2026/2027',
    version: 2,
    status: 'superseded',
    status_label: 'substituída',
    confirmed_at: '2027-06-20T10:00:00+00:00',
} as unknown as AssessmentMomentSummary;

const reading = (value: string | null, level: { code: string; label: string } | null) => ({
    value,
    proposal: value === null ? null : '4',
    level,
    decision: null,
    units: [
        { label: '1.º Semestre', weight_percent: '40', value: value === null ? null : '70.000000', counted: value !== null },
        { label: '2.º Semestre', weight_percent: '60', value: null, counted: false },
    ],
});

const synthesis: YearSynthesisDocument = {
    version: 1,
    weights_declared: true,
    units: [
        { label: '1.º Semestre', weight_percent: '40' },
        { label: '2.º Semestre', weight_percent: '60' },
    ],
    domains: [{ name: 'Oralidade' }],
    students: [
        {
            enrollment_id: 1,
            class_number: 3,
            name: 'Carolina Nunes',
            ...reading('70.000000', { code: '4', label: 'Bom' }),
            domains: [{ name: 'Oralidade', ...reading('65.500000', null) }],
        },
        { enrollment_id: 2, class_number: 4, name: 'Rui Pinto', ...reading(null, null), domains: [] },
    ],
};

function mountPage(overrides: { synthesis?: YearSynthesisDocument | null; integrityFailure?: string | null } = {}) {
    return mount(MomentSynthesis, {
        props: {
            schoolClass: { ulid: 'c1', label: '7.º A', subject: 'Português' },
            moment,
            synthesis: overrides.synthesis === undefined ? synthesis : overrides.synthesis,
            integrityFailure: overrides.integrityFailure ?? null,
        },
    });
}

describe('MomentSynthesis', () => {
    it('lê só do documento congelado: identifica o momento, a versão e o estado', () => {
        const wrapper = mountPage();

        expect(wrapper.get('[data-testid="synthesis-banner"]').text()).toContain('versão 2');
        expect(wrapper.get('[data-testid="synthesis-status"]').text()).toBe('substituída');
        expect(wrapper.text()).toContain('só de leitura');
    });

    it('desenha a tabela alunos × unidades com o contínuo, o nível e o domínio, em ecrãs pequenos com scroll', () => {
        const wrapper = mountPage();
        const table = wrapper.get('[data-testid="synthesis-table"]');

        expect(table.element.parentElement?.className).toContain('overflow-x-auto');
        expect(table.text()).toContain('Carolina Nunes');
        expect(table.text()).toContain('4 — Bom');
        expect(table.text()).toContain('65,5%');
        expect(table.text()).toContain('70,0%');
        expect(table.text()).not.toContain('70.000000');
        expect(wrapper.text()).toContain('Média ponderada: 1.º Semestre × 40 % + 2.º Semestre × 60 %.');
        expect(table.text()).toContain('peso 40 %');
    });

    it('uma unidade que não contou ou um aluno sem resultado lê-se «—», nunca 0', () => {
        const wrapper = mountPage();
        const rows = wrapper.findAll('tbody tr');

        expect(rows[0].text()).toContain('—');
        expect(rows[1].text()).not.toMatch(/\d%/);
        expect(rows[1].text()).toContain('—');
    });

    it('sem pesos declarados diz «pesos iguais» e nunca «peso 1%»', () => {
        const wrapper = mountPage({
            synthesis: {
                ...synthesis,
                weights_declared: false,
                units: synthesis.units.map((unit) => ({ ...unit, weight_percent: '1' })),
            },
        });

        expect(wrapper.text()).toContain('Média com peso igual: 1.º Semestre e 2.º Semestre.');
        expect(wrapper.get('[data-testid="synthesis-table"]').text()).toContain('pesos iguais');
        expect(wrapper.text()).not.toContain('peso 1');
    });

    it('numa escala numérica mostra a proposta e a decisão guardadas, sem zeros à direita', () => {
        const numeric = {
            ...synthesis,
            students: [
                {
                    enrollment_id: 1,
                    class_number: 3,
                    name: 'Carolina Nunes',
                    ...reading('65.000000', null),
                    proposal: '13',
                    decision: { status: 'decided', level: null, value: '13.000' },
                    domains: [],
                },
            ],
        } as YearSynthesisDocument;
        const text = mountPage({ synthesis: numeric }).get('tbody tr').text();

        expect(text).toContain('13');
        expect(text).not.toContain('13.000');
    });

    it('falha fechada: sem documento mostra só o aviso de integridade', () => {
        const wrapper = mountPage({ synthesis: null, integrityFailure: 'Já não corresponde ao registo original.' });

        expect(wrapper.get('[data-testid="synthesis-integrity"]').text()).toContain('Já não corresponde');
        expect(wrapper.find('[data-testid="synthesis-table"]').exists()).toBe(false);
    });
});
