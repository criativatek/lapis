// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import SyntheticDataNotice from './SyntheticDataNotice.vue';

const props = vi.hoisted(() => ({ current: {} as Record<string, unknown> }));
vi.mock('@inertiajs/vue3', () => ({
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    usePage: () => ({ props: props.current }),
}));

describe('SyntheticDataNotice', () => {
    it('depois do fim diz que só se consulta e exporta, sem anunciar datas passadas', () => {
        props.current = {
            higherExperiment: {
                syntheticDataOnly: false,
                endsOn: null,
                ended: true,
            },
        };
        const text = mount(SyntheticDataNotice).text().replace(/\s+/g, ' ');

        expect(text).toContain('terminou');
        expect(text).toContain('consultar e exportar');
        expect(text).not.toContain('termina a');
    });

    it('sem aceitação diz que só se consulta e exporta, com ligação para as condições', () => {
        props.current = {
            higherExperiment: {
                syntheticDataOnly: true,
                experimentalUntil: null,
                endsOn: null,
                ended: false,
                conditionsPending: true,
            },
        };
        const wrapper = mount(SyntheticDataNotice);

        expect(wrapper.find('[data-test="conditions-pending"]').exists()).toBe(
            true,
        );
        expect(wrapper.find('a').attributes('href')).toBe(
            '/superior/condicoes',
        );
    });
});
