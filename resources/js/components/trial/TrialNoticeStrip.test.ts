import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import TrialNoticeStrip from './TrialNoticeStrip.vue';

/**
 * A faixa do período experimental no topo: uma linha, dispensável, e nunca no
 * Painel, no Plano ou no checkout, onde o aviso já é a página.
 */
const mocks = vi.hoisted(() => ({ post: vi.fn(), page: { component: 'classes/Index', props: {} as Record<string, unknown> } }));

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        props: ['href'],
        setup: (props, { attrs, slots }) => () => h('a', { ...attrs, href: props.href }, slots.default?.()),
    }),
    router: { post: mocks.post },
    usePage: () => mocks.page,
}));

function withNotice(component: string, dismissed = false): void {
    mocks.page = {
        component,
        props: {
            trialNotice: {
                stage: 'three_days',
                title: 'Faltam 3 dias para terminar o seu período experimental',
                paragraphs: [],
                strip: 'O seu período experimental Pro termina em 04/02/2027.',
                endsAt: '04/02/2027',
                daysLeft: 3,
                dismissed: false,
                stripDismissed: dismissed,
                pending: null,
                offer: null,
                actions: [],
                dismissUrl: '/settings/plan/trial-notice/three_days/dismissal',
            },
        },
    };
}

describe('TrialNoticeStrip', () => {
    beforeEach(() => mocks.post.mockReset());

    it('diz a data numa linha e leva ao Plano', () => {
        withNotice('classes/Index');
        const wrapper = mount(TrialNoticeStrip);

        expect(wrapper.text()).toContain('O seu período experimental Pro termina em 04/02/2027.');
        expect(wrapper.find('[data-test="trial-notice-strip-plan"]').attributes('href')).toBe('/settings/plan');
    });

    it('dispensa-se no «×»', async () => {
        withNotice('classes/Index');
        await mount(TrialNoticeStrip).find('[data-test="trial-notice-strip-dismiss"]').trigger('click');

        expect(mocks.post).toHaveBeenCalledWith('/settings/plan/trial-notice/three_days/dismissal', { channel: 'strip' }, expect.objectContaining({ preserveScroll: true }));
    });

    it.each(['Dashboard', 'settings/Plan', 'settings/Checkout'])('não se repete em %s', (component) => {
        withNotice(component);

        expect(mount(TrialNoticeStrip).find('[data-trial-notice-strip]').exists()).toBe(false);
    });

    it('não volta depois de dispensada, nem existe sem aviso', () => {
        withNotice('classes/Index', true);
        expect(mount(TrialNoticeStrip).find('[data-trial-notice-strip]').exists()).toBe(false);

        mocks.page = { component: 'classes/Index', props: {} };
        expect(mount(TrialNoticeStrip).find('[data-trial-notice-strip]').exists()).toBe(false);
    });
});
