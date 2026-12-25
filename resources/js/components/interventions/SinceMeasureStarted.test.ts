import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import SinceMeasureStarted from './SinceMeasureStarted.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
}));

function open(body: unknown) {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, json: () => Promise.resolve(body) }));

    return mount(SinceMeasureStarted, { props: { url: '/interventions/m-1/desde-o-inicio' } });
}

describe('SinceMeasureStarted', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('reads only when opened and shows each element with the result of the grid, concluding nothing', async () => {
        const wrapper = open({
            started_on: '2026-11-01',
            reads_results: true,
            total_elements: 14,
            sessions: null,
            elements: [
                { title: 'Teste 1', applied_on: '2026-12-10', href: '/instruments/e1', class_label: null, provisional: true, results: [{ name: null, value: '62.5', band: 'Suficiente', status_label: 'Avaliado' }] },
                { title: 'Teste 0', applied_on: '2026-11-10', href: '/instruments/e0', class_label: null, provisional: false, results: [{ name: null, value: null, band: null, status_label: 'Por avaliar' }] },
            ],
        });
        expect(fetch).not.toHaveBeenCalled();

        await wrapper.get('button').trigger('click');
        await flushPromises();

        const rows = wrapper.findAll('[data-testid="since-element"]');
        expect(rows[0].text()).toContain('62,5% · Suficiente');
        expect(rows[0].text()).toContain('provisório');
        expect(rows[1].text()).toContain('Por avaliar');
        expect(wrapper.text()).toContain('Os 2 mais recentes de 14.');
        expect(wrapper.text()).toContain('Não mede o efeito da medida.');
        expect(wrapper.text()).not.toContain('Sessões do Diário');
    });

    it('shows only the sessions to who accompanies without teaching', async () => {
        const wrapper = open({
            started_on: '2026-11-01',
            reads_results: false,
            total_elements: 0,
            elements: [],
            sessions: [{ occurs_on: '2026-11-12', start_time: '08:00', modality_label: 'Apoio individual', status_label: 'Realizada', professional: 'Docente Fictício', presence_label: 'Presente', appraisal_label: null }],
        });
        await wrapper.get('button').trigger('click');
        await flushPromises();

        expect(wrapper.text()).not.toContain('Elementos de avaliação');
        expect(wrapper.get('[data-testid="since-session"]').text()).toContain('Apoio individual · Realizada · Presente');
    });
});
