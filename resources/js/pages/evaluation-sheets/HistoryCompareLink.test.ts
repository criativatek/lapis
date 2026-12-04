import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { AssessmentMomentChain } from '@/types';
import History from './History.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { post: vi.fn() },
}));

vi.mock('@/components/evaluation-sheets/AssessmentMomentCard.vue', () => ({
    default: defineComponent({ setup: () => () => h('li') }),
}));

/** Só a versão importa para a ligação «Comparar momentos». */
function chain(key: string, valid: boolean): AssessmentMomentChain {
    return { key, versions: [{ ulid: key, version: 1, is_valid: valid } as AssessmentMomentChain['versions'][number]] };
}

function link(moments: AssessmentMomentChain[]) {
    const wrapper = mount(History, {
        props: { schoolClass: { ulid: 'c1', label: '7.º A', subject: 'Português' }, moments, entries: [] },
    });

    return wrapper.find('[data-test="compare-moments-link"]');
}

describe('History — ligação «Comparar momentos»', () => {
    it('aparece com pelo menos dois momentos em vigor', () => {
        const found = link([chain('a', true), chain('b', true)]);

        expect(found.exists()).toBe(true);
        expect(found.attributes('href')).toBe('/classes/c1/pauta-avaliacao/historico/comparar');
    });

    it('não aparece com um só momento em vigor, nem conta os anulados', () => {
        expect(link([chain('a', true)]).exists()).toBe(false);
        expect(link([chain('a', true), chain('b', false)]).exists()).toBe(false);
    });
});
