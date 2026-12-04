import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { FormalMoment } from '@/types';
import FormalMomentsList from './FormalMomentsList.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
}));

/**
 * O bloco «Momentos formais» do Histórico: unidade, tipo e estado; só os «por
 * consolidar» têm ligação, e «não realizado» informa sem alarmar.
 */

function moment(overrides: Partial<FormalMoment>): FormalMoment {
    return {
        key: 'period_final:p1',
        type: 'period_final',
        type_label: 'Final de período',
        moment: 'final',
        period_ulid: 'p1',
        unit_label: '1.º Semestre',
        title: '1.º Semestre',
        state: 'consolidated',
        state_label: 'Consolidado',
        moment_ulid: 'm1',
        href: null,
        starts_on: '2026-09-14',
        ends_on: '2027-01-29',
        ...overrides,
    };
}

describe('FormalMomentsList', () => {
    it('não se desenha sem momentos', () => {
        const wrapper = mount(FormalMomentsList, { props: { moments: [] } });

        expect(wrapper.find('[data-testid="formal-moments"]').exists()).toBe(false);
    });

    it('lista unidade, tipo e estado, e só liga o que está por consolidar', () => {
        const wrapper = mount(FormalMomentsList, {
            props: {
                moments: [
                    moment({}),
                    moment({
                        key: 'interim:p1',
                        type: 'interim',
                        type_label: 'Intercalar',
                        moment: 'interim',
                        state: 'not_done',
                        state_label: 'Não realizado',
                        moment_ulid: null,
                    }),
                    moment({
                        key: 'period_final:p2',
                        period_ulid: 'p2',
                        unit_label: '2.º Semestre',
                        state: 'to_consolidate',
                        state_label: 'Por consolidar',
                        moment_ulid: null,
                        href: '/classes/c1/pauta-avaliacao/p2?consolidar=period_final',
                    }),
                    moment({
                        key: 'year_final:p2',
                        type: 'year_final',
                        type_label: 'Final do ano letivo',
                        title: 'Final do ano letivo 2026/2027',
                        state: 'not_yet',
                        state_label: 'Ainda não chegou',
                        moment_ulid: null,
                    }),
                ],
            },
        });

        const rows = wrapper.findAll('li');

        expect(rows).toHaveLength(4);
        expect(rows[0].text()).toContain('1.º Semestre');
        expect(rows[0].text()).toContain('Final de período');
        expect(rows[0].text()).toContain('Consolidado');
        expect(rows[1].text()).toContain('Não realizado');
        expect(rows[1].find('a').exists()).toBe(false);
        expect(rows[2].text()).toContain('Por consolidar');
        expect(rows[2].find('a').attributes('href')).toBe('/classes/c1/pauta-avaliacao/p2?consolidar=period_final');
        expect(rows[3].text()).toContain('Final do ano letivo 2026/2027');
        expect(rows[3].text()).toContain('Ainda não chegou');
        expect(wrapper.findAll('a')).toHaveLength(1);
    });
});
