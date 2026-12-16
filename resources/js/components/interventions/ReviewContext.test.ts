import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import ReviewContext from './ReviewContext.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
}));

async function open(body: unknown, props: Record<string, unknown> = {}) {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, json: () => Promise.resolve(body) }));
    const wrapper = mount(ReviewContext, { props: { url: '/interventions/m-1/apoio-revisao', reviews: [], ...props } });
    await flushPromises();

    return wrapper;
}

const NOTHING = { comparison: null, exceptions: [], sessions: [] };

describe('ReviewContext', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('does not appear when nothing is registered', async () => {
        const wrapper = await open(NOTHING);

        expect(wrapper.find('[data-testid="review-context"]').exists()).toBe(false);
    });

    it('shows how it was applied, the exceptions and the linked sessions, with no field to fill', async () => {
        const wrapper = await open(
            {
                comparison: null,
                exceptions: [{ element: 'Teste 2', applied_on: '2027-01-10', name: 'Ana', outcome_label: 'Não foi aplicada', note: 'Sem sala' }],
                sessions: [{ occurs_on: '2027-01-12', modality_label: 'Apoio individual', status_label: 'Realizada', professional: null, students: [{ name: 'Ana', presence_label: 'Presente', appraisal_label: null }] }],
            },
            { frequency: '2x por semana', reviews: [{ ulid: 'r1', reviewed_on: '2027-01-05', implementation_label: 'Parcialmente', adequacy_label: null }] },
        );

        expect(wrapper.get('[data-testid="review-application"]').text()).toContain('Frequência: 2x por semana');
        expect(wrapper.text()).toContain('05/01/2027 · Implementação: Parcialmente');
        expect(wrapper.get('[data-testid="review-exception"]').text()).toContain('adaptação não foi aplicada: Sem sala');
        expect(wrapper.get('[data-testid="review-session"]').text()).toContain('Ana: Presente');
        expect(wrapper.find('input, select, textarea').exists()).toBe(false);
    });
});
