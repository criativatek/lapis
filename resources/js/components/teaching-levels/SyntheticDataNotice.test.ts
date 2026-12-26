// @vitest-environment jsdom
import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import SyntheticDataNotice from './SyntheticDataNotice.vue';

const props = vi.hoisted(() => ({ current: {} as Record<string, unknown> }));
vi.mock('@inertiajs/vue3', () => ({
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
});
