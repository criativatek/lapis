import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Compare from './Compare.vue';

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { get: mocks.get },
}));

/**
 * A página só lê: mostra o que o servidor enviou e nunca calcula uma variação.
 * Quando o par não é comparável os valores aparecem lado a lado e o aviso diz porquê.
 */

const level = { code: '3', label: 'Bom', sequence: 3, is_negative: false };

function moment(ulid: string, title: string, comparability: object | null) {
    return {
        ulid,
        title,
        kind: 'custom',
        kind_label: 'Personalizado',
        is_interim: false,
        period_label: '1.º Semestre',
        reference_date: '2026-10-15',
        version: 1,
        reading_label: 'Leitura acumulada do ano',
        has_individual_data: true,
        has_levels: true,
        comparability,
    };
}

function comparison(second: object | null, variation: string | null) {
    const cell = (value: string) => ({ value, level, partial: false, classification: null });

    return {
        reading: 'accumulated',
        limit: 8,
        truncated: false,
        enough: true,
        available: [
            { ulid: 'a', title: 'Momento A', kind_label: 'Personalizado', reference_date: '2026-10-15' },
            { ulid: 'b', title: 'Momento B', kind_label: 'Personalizado', reference_date: '2026-12-01' },
        ],
        excluded: [],
        moments: [moment('a', 'Momento A', null), moment('b', 'Momento B', second)],
        class: [
            { students_total: 2, evaluated: 2, mean: '50.0', distribution: [{ code: '3', label: 'Bom', is_negative: false, count: 2, percentage: '100.0' }], classifications: null },
            { students_total: 2, evaluated: 2, mean: '60.4', distribution: null, classifications: { positive: 2, negative: 0, decided: 2 } },
        ],
        class_variations: [null, variation],
        domains: [{ domain_id: 1, name: 'Leitura', cells: [{ evaluated: 2, mean: '40.0', weight: '50' }, null], variations: [null, null] }],
        students: [
            { enrollment_ulid: 'e1', name: 'Carolina Nunes', number: 3, cells: [cell('50'), cell('60.4')], variations: [null, variation] },
        ],
        focus: null,
    };
}

function mountPage(data: ReturnType<typeof comparison>, filters: { momentos: string[] | null; leitura: string; aluno: string | null } = { momentos: null, leitura: 'accumulated', aluno: null }) {
    return mount(Compare, {
        props: { schoolClass: { ulid: 'c1', label: '7.º A', subject: 'Português' }, filters: filters as never, comparison: data as never },
    });
}

describe('Compare — comparar momentos', () => {
    it('mostra a variação entre momentos comparáveis, em pontos percentuais', () => {
        const wrapper = mountPage(comparison({ status: 'comparable', previous_ulid: 'a', factors: [] }, '10.4'));

        expect(wrapper.find('[data-test="class-table"]').text()).toContain('+10,4 p.p.');
        expect(wrapper.find('[data-test="comparability-warnings"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="students-table"]').text()).toContain('Carolina Nunes');
        expect(wrapper.find('[data-test="students-table"] a').attributes('href')).toContain('aluno=e1');
    });

    it('avisa quando o par não é diretamente comparável e não mostra variação', () => {
        const wrapper = mountPage(
            comparison({ status: 'not_comparable', previous_ulid: 'a', factors: [{ code: 'scale', label: 'escala' }, { code: 'rounding', label: 'arredondamento' }] }, null),
        );

        const warnings = wrapper.find('[data-test="comparability-warnings"]').text();

        expect(warnings).toContain('não são diretamente comparáveis');
        // Os momentos identificam-se pelo título E pela data (dois podem ter o mesmo título).
        expect(warnings).toMatch(/«Momento A» \(15\/10\/2026\)/);
        expect(warnings).toContain('escala; arredondamento');
        expect(wrapper.find('[data-test="class-table"]').text()).not.toContain('p.p.');
        expect(wrapper.find('[data-test="class-table"]').text()).toContain('Não diretamente comparável');
        // Os valores continuam lado a lado.
        expect(wrapper.find('[data-test="class-table"]').text()).toContain('50,0%');
        expect(wrapper.find('[data-test="class-table"]').text()).toContain('60,4%');
    });

    it('diz que a comparabilidade é desconhecida quando a fundamentação não foi registada', () => {
        const wrapper = mountPage(
            comparison({ status: 'unknown', previous_ulid: 'a', factors: [{ code: 'basis_unrecorded', label: 'fundamentação não registada' }] }, null),
        );

        expect(wrapper.find('[data-test="comparability-warnings"]').text()).toContain('não se sabe se os resultados são comparáveis');
        expect(wrapper.find('[data-test="class-table"]').text()).toContain('Comparabilidade desconhecida');
    });

    it('um domínio que só existe num momento mostra «—» no outro', () => {
        const wrapper = mountPage(comparison({ status: 'comparable', previous_ulid: 'a', factors: [] }, '10.4'));

        const row = wrapper.find('[data-test="domains-table"] tbody tr');

        expect(row.text()).toContain('40,0%');
        expect(row.findAll('td')[1].text()).toBe('—');
    });

    it('estado vazio com menos de dois momentos em vigor', () => {
        const data = { ...comparison(null, null), available: [], moments: [], enough: false };
        const wrapper = mountPage(data as never);

        expect(wrapper.text()).toContain('Ainda não há dois momentos em vigor para comparar');
        expect(wrapper.find('form').exists()).toBe(false);
    });

    it('assinala o momento que ficou de fora por integridade, sem o mostrar', () => {
        const data = {
            ...comparison(null, null),
            enough: false,
            excluded: [{ ulid: 'x', title: 'Momento X', reference_date: '2026-11-01', reason: 'integrity', reason_label: 'O conteúdo guardado já não corresponde ao registo original e por isso não é mostrado.' }],
        };
        const wrapper = mountPage(data as never);

        expect(wrapper.find('[data-test="excluded"]').text()).toContain('Momento X');
        expect(wrapper.text()).toContain('Escolha pelo menos dois momentos');
    });

    it('a vista individual mostra o global e os domínios ao longo dos momentos', () => {
        const base = comparison({ status: 'comparable', previous_ulid: 'a', factors: [] }, '10.0');
        const cell = (value: string) => ({ value, level, partial: false });
        const data = {
            ...base,
            focus: {
                enrollment_ulid: 'e1',
                name: 'Carolina Nunes',
                number: 3,
                cells: [cell('50'), cell('60')],
                variations: [null, '10.0'],
                domain_cells: [[cell('40'), cell('70')]],
                domain_variations: [[null, '30.0']],
            },
        };
        const wrapper = mountPage(data as never, { momentos: null, leitura: 'accumulated', aluno: 'e1' });

        const table = wrapper.find('[data-test="student-table"]').text();

        expect(table).toContain('+10,0 p.p.');
        expect(table).toContain('+30,0 p.p.');
        expect(wrapper.find('[data-test="students-table"]').exists()).toBe(false);
    });

    it('a seleção navega por GET com os momentos e a leitura', async () => {
        const wrapper = mountPage(comparison({ status: 'comparable', previous_ulid: 'a', factors: [] }, '1.0'));

        await wrapper.findAll('input[type="radio"]')[1].setValue(true);
        await wrapper.find('form').trigger('submit');

        expect(mocks.get).toHaveBeenCalledWith('/classes/c1/pauta-avaliacao/historico/comparar', { momentos: ['a', 'b'], leitura: 'period' });
    });
});
