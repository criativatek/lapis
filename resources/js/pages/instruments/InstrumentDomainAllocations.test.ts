import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import ProposalImpactTable from '@/components/classes/ProposalImpactTable.vue';
import InstrumentDomainAllocations from './InstrumentDomainAllocations.vue';

const domains = [
    { id: 1, label: 'Alfa' },
    { id: 2, label: 'Gama' },
    {
        id: 9,
        label: 'Beta — versão 1 do perfil; fora do cálculo do período',
        removed: true,
    },
];

function mountAllocations(
    allocations: { domain_id: number; points: number }[],
    selected = [1, 2, 9],
) {
    return mount(InstrumentDomainAllocations, {
        props: {
            item: { points_possible: 30, domains: allocations },
            domains,
            selectedDomainIds: selected,
        },
    });
}

const optionsOf = (wrapper: ReturnType<typeof mountAllocations>) =>
    wrapper
        .findAll('select')
        .map((select) =>
            select.findAll('option').map((option) => option.text()),
        );

describe('domínio retirado do perfil na repartição de uma questão', () => {
    it('não é oferecido a uma questão que não o tem', async () => {
        const wrapper = mountAllocations([{ domain_id: 1, points: 30 }]);

        expect(optionsOf(wrapper)).toEqual([['Alfa', 'Gama']]);

        await wrapper
            .findAll('button')
            .find((button) => button.text().includes('Domínio'))!
            .trigger('click');

        expect(
            wrapper
                .props('item')
                .domains.map(
                    (allocation: { domain_id: number }) => allocation.domain_id,
                ),
        ).toEqual([1, 2]);
    });

    it('mantém-se, identificado, onde a questão já o tem', () => {
        const wrapper = mountAllocations([
            { domain_id: 1, points: 20 },
            { domain_id: 9, points: 10 },
        ]);

        expect(optionsOf(wrapper)[0]).toEqual(['Alfa', 'Gama']);
        expect(optionsOf(wrapper)[1]).toEqual([
            'Gama',
            'Beta — versão 1 do perfil; fora do cálculo do período',
        ]);
    });

    it('não é apresentado como o domínio de uma questão ainda sem domínios', () => {
        const wrapper = mountAllocations([], [9]);

        expect(wrapper.text()).not.toContain('Domínio: Beta');
    });
});

describe('impacto nas propostas', () => {
    it('identifica quem não frequenta a disciplina', () => {
        const wrapper = mount(ProposalImpactTable, {
            props: {
                periods: [],
                rows: [
                    {
                        name: 'Aluno Um',
                        class_number: 1,
                        cells: [],
                        changed: false,
                        attending: false,
                    },
                    {
                        name: 'Aluno Dois',
                        class_number: 2,
                        cells: [],
                        changed: false,
                        attending: true,
                    },
                ],
            },
        });

        const [first, second] = wrapper.findAll('tbody tr');
        expect(first.text()).toContain('não frequenta a disciplina');
        expect(second.text()).not.toContain('não frequenta a disciplina');
    });
});

describe('leitura só da parte num domínio retirado', () => {
    const readOnly = (wrapper: ReturnType<typeof mountAllocations>) =>
        wrapper.findAll('input').map((input) => input.attributes('readonly') !== undefined);

    it('numa questão repartida, a linha do domínio retirado não se edita', () => {
        const wrapper = mountAllocations([
            { domain_id: 1, points: 20 },
            { domain_id: 9, points: 10 },
        ]);

        expect(readOnly(wrapper)).toEqual([false, true]);

        const locked = wrapper.findAll('input')[1];
        expect(locked.attributes('aria-readonly')).toBe('true');
        expect(locked.attributes('title')).toContain('retirado do perfil');
        expect(locked.classes()).toContain('border-dashed');
        expect(wrapper.findAll('input')[0].classes()).not.toContain('border-dashed');
    });

    it('sozinho na questão, os pontos continuam editáveis (são sempre 100 %)', () => {
        expect(readOnly(mountAllocations([{ domain_id: 9, points: 30 }]))).toEqual([false]);
    });
});

describe('frase sobre a avaliação contínua na tabela de impacto', () => {
    const textWith = (periods: string[], unitCount: number) => mount(ProposalImpactTable, { props: { periods, unitCount, rows: [] } }).text();

    it('só aparece com mais de um período de avaliação, sem contar a coluna acumulada', () => {
        expect(textWith(['1.º semestre', '1.º semestre (acumulado)'], 1)).not.toContain('avaliação contínua');
        expect(textWith(['1.º semestre', '2.º semestre'], 2)).toContain('avaliação contínua');
    });
});
