import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { MeasureComparisonView } from '@/lib/measureComparison';
import MeasureComparison from './MeasureComparison.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
}));

const READY: MeasureComparisonView = {
    state: 'ready',
    reason: null,
    domain: 'Escrita',
    started_on: '2026-12-01',
    before: { elements: [1, 2, 3].map((n) => ({ title: `Teste ${n}`, applied_on: `2026-10-0${n}`, href: `/instruments/b${n}`, provisional: false })) },
    after: { elements: [1, 2].map((n) => ({ title: `Ficha ${n}`, applied_on: `2027-01-0${n}`, href: `/instruments/a${n}`, provisional: n === 2 })) },
    students: [
        { enrollment_id: 1, name: 'Ana', before: { value: '60', partial: false }, after: { value: '48.5', partial: true }, movement: { direction: 'down', points: '-11.5' }, note: null },
        { enrollment_id: 2, name: 'Bruno', before: { value: '50', partial: false }, after: { value: '50', partial: false }, movement: { direction: 'flat', points: '0.0' }, note: null },
        { enrollment_id: 3, name: 'Carla', before: { value: null, partial: false }, after: { value: '70', partial: false }, movement: null, note: null },
    ],
    total_students: 3,
    with_both: 2,
    only_before: 0,
    only_after: 1,
    without: 0,
    movements: { up: 0, flat: 1, down: 1 },
    notices: [{ code: 'group_changed', text: 'Os alunos da medida não são os mesmos.' }],
    note: 'Isto descreve as notas, não a causa.',
};

async function open(body: unknown) {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, json: () => Promise.resolve(body) }));
    const wrapper = mount(MeasureComparison, { props: { url: '/interventions/m-1/antes-e-depois' } });
    expect(fetch).not.toHaveBeenCalled();
    await wrapper.get('button').trigger('click');
    await flushPromises();

    return wrapper;
}

describe('MeasureComparison', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('says the elements, the students with both values and the gaps, and that it describes marks only', async () => {
        const wrapper = await open(READY);

        expect(wrapper.get('[data-testid="comparison-headline"]').text()).toBe(
            'Antes do início: 3 elementos. Depois: 2 elementos. 2 alunos com valor nos dois períodos. Isto descreve as notas, não a causa.',
        );
        expect(wrapper.text()).toContain('Sem os dois valores, em 3 alunos da medida: 1 só com valor depois.');
        expect(wrapper.findAll('[data-testid="comparison-element"]')).toHaveLength(5);
    });

    it('writes a fall and no change as plainly as anything else, and a gap as no data', async () => {
        const wrapper = await open(READY);
        const rows = wrapper.findAll('[data-testid="comparison-student"]').map((row) => row.text().replace(/\s+/g, ' '));

        expect(rows[0]).toContain('antes 60,0% · depois 48,5% (parcial) · desceu 11,5 p.p.');
        expect(rows[1]).toContain('· igual');
        expect(rows[2]).toContain('antes sem dados · depois 70,0%');
        expect(wrapper.get('[data-testid="comparison-movements"]').text()).toBe('Subiu: 0 · Igual: 1 · Desceu: 1');
        expect(wrapper.text()).toContain('Os alunos da medida não são os mesmos.');
        expect(wrapper.text()).not.toMatch(/efic|efeito|resultou|melhorou/i);
    });

    it('says why there is nothing to compare', async () => {
        const wrapper = await open({ state: 'unavailable', reason: 'O domínio já não faz parte do perfil.', note: '' });

        expect(wrapper.text()).toContain('O domínio já não faz parte do perfil.');
    });
});
