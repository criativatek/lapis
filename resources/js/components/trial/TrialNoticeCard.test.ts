import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { TrialNotice } from '@/types/trialNotice';
import TrialNoticeCard from './TrialNoticeCard.vue';

/**
 * O cartão do aviso de fim do período experimental: os textos e os botões do
 * servidor, a referência Membro Fundador, o pedido em validação, e dispensar
 * sem modal. No Plano mostra-se sem «×» e sem os botões de adesão.
 */
const mocks = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        props: ['href'],
        setup: (props, { attrs, slots }) => () => h('a', { ...attrs, href: props.href }, slots.default?.()),
    }),
    router: { post: mocks.post },
}));

function notice(overrides: Partial<TrialNotice> = {}): TrialNotice {
    return {
        stage: 'seven_days',
        title: 'Ainda tem 7 dias para explorar o Lapispro Pro',
        paragraphs: [
            'O seu período experimental termina em 04/02/2027. Aproveite os próximos dias para conhecer todas as funcionalidades do plano Pro e descobrir como podem simplificar o seu trabalho enquanto professor.',
            'Se pretender continuar a utilizar estas funcionalidades, pode aderir ao plano Pro a qualquer momento. Os seus registos serão preservados.',
        ],
        strip: 'O seu período experimental Pro termina em 04/02/2027.',
        compact: 'O seu período experimental Pro termina em 04/02/2027. Os seus registos serão preservados.',
        endsAt: '04/02/2027',
        daysLeft: 7,
        dismissed: false,
        stripDismissed: false,
        pending: null,
        offer: {
            kind: 'founder',
            title: 'Ainda pode tornar-se Membro Fundador',
            text: 'Aproveite as condições especiais de lançamento e continue a utilizar o Lapispro Pro por apenas 29,90 € nos primeiros 12 meses, preço final, sem renovação automática.',
        },
        actions: [
            { label: 'Conhecer as vantagens do Pro', href: '/planos#comparar', primary: false, id: 'advantages' },
            { label: 'Aderir ao Pro', href: '/settings/plan/checkout', primary: true, id: 'adhere' },
        ],
        dismissUrl: '/settings/plan/trial-notice/seven_days/dismissal',
        ...overrides,
    };
}

describe('TrialNoticeCard', () => {
    beforeEach(() => mocks.post.mockReset());

    it('mostra o título, o texto aprovado, a condição Membro Fundador e os dois botões', () => {
        const wrapper = mount(TrialNoticeCard, { props: { notice: notice() } });

        expect(wrapper.find('h2').text()).toBe('Ainda tem 7 dias para explorar o Lapispro Pro');
        expect(wrapper.findAll('[data-test="trial-notice-paragraph"]')).toHaveLength(2);
        expect(wrapper.find('[data-test="trial-notice-offer-founder"]').text()).toContain('29,90 €');
        expect(wrapper.find('[data-test="trial-notice-action-advantages"]').attributes('href')).toBe('/planos#comparar');
        expect(wrapper.find('[data-test="trial-notice-action-adhere"]').attributes('href')).toBe('/settings/plan/checkout');
        // O cartão é uma região com nome, não um diálogo.
        expect(wrapper.find('section').attributes('aria-labelledby')).toBe('trial-notice-title-dashboard');
        expect(wrapper.find('[role="dialog"]').exists()).toBe(false);
    });

    it('dispensa com o «×» sem sair da página', async () => {
        const wrapper = mount(TrialNoticeCard, { props: { notice: notice() } });

        const dismiss = wrapper.find('[data-test="trial-notice-dismiss"]');
        expect(dismiss.attributes('aria-label')).toBe('Dispensar este aviso');
        await dismiss.trigger('click');

        expect(mocks.post).toHaveBeenCalledWith('/settings/plan/trial-notice/seven_days/dismissal', { channel: 'panel' }, expect.objectContaining({ preserveScroll: true }));
    });

    it('no fim, «Continuar no Base» dispensa o aviso', async () => {
        const wrapper = mount(TrialNoticeCard, {
            props: {
                notice: notice({
                    stage: 'ended',
                    title: 'O seu período experimental terminou',
                    actions: [
                        { label: 'Voltar ao Pro', href: '/settings/plan/checkout', primary: true, id: 'adhere' },
                        { label: 'Continuar no Base', dismiss: true, primary: false, id: 'stay-base' },
                    ],
                    dismissUrl: '/settings/plan/trial-notice/ended/dismissal',
                }),
            },
        });

        await wrapper.find('[data-test="trial-notice-action-stay-base"]').trigger('click');

        expect(mocks.post).toHaveBeenCalledWith('/settings/plan/trial-notice/ended/dismissal', { channel: 'panel' }, expect.anything());
    });

    it('com um pedido em validação mostra o estado e leva aos dados do pagamento, sem convidar a aderir', () => {
        const wrapper = mount(TrialNoticeCard, {
            props: {
                notice: notice({
                    pending: { message: 'O seu pedido de adesão está em validação.', label: 'Ver os dados para pagamento', href: '/settings/plan/checkout/01ABC' },
                    offer: null,
                    actions: [{ label: 'Conhecer as vantagens do Pro', href: '/planos#comparar', primary: false, id: 'advantages' }],
                }),
            },
        });

        expect(wrapper.find('[data-test="trial-notice-pending"]').text()).toBe('O seu pedido de adesão está em validação.');
        expect(wrapper.find('[data-test="trial-notice-action-pending"]').attributes('href')).toBe('/settings/plan/checkout/01ABC');
        expect(wrapper.find('[data-test="trial-notice-action-adhere"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Membro Fundador');
    });

    it('no telemóvel há uma versão compacta (título, uma frase e os botões); a comparação abre num separador novo', () => {
        const wrapper = mount(TrialNoticeCard, { props: { notice: notice() } });

        const compact = wrapper.find('[data-test="trial-notice-compact"]');
        expect(compact.text()).toBe('O seu período experimental Pro termina em 04/02/2027. Os seus registos serão preservados.');
        expect(compact.classes()).toContain('sm:hidden');
        expect(wrapper.find('[data-test="trial-notice-paragraph"]').classes()).toContain('hidden');
        expect(wrapper.find('[data-test="trial-notice-offer-founder"]').classes()).toContain('hidden');

        const advantages = wrapper.find('[data-test="trial-notice-action-advantages"]');
        expect(advantages.attributes('target')).toBe('_blank');
        expect(advantages.attributes('rel')).toBe('noopener');
        expect(advantages.text()).toContain('(abre num novo separador)');
    });

    it('na etapa dos 3 dias a frase com a data fica também no computador', () => {
        const wrapper = mount(TrialNoticeCard, {
            props: {
                notice: notice({
                    stage: 'three_days',
                    title: 'Faltam 3 dias para terminar o seu período experimental',
                    paragraphs: ['Continue a beneficiar das funcionalidades avançadas do Lapispro sem interrupções. Consulte as condições disponíveis para aderir ao plano Pro.'],
                }),
            },
        });

        const compact = wrapper.find('[data-test="trial-notice-compact"]');
        expect(compact.text()).toContain('04/02/2027');
        expect(compact.classes()).not.toContain('sm:hidden');
    });

    it('no Plano leva as datas e a oferta dentro do mesmo bloco e não repete o pedido em validação', () => {
        const wrapper = mount(TrialNoticeCard, {
            props: {
                notice: notice({ pending: { message: 'O seu pedido de adesão está em validação.', label: 'Ver os dados para pagamento', href: '/x' } }),
                variant: 'plan',
            },
            slots: { default: '<p data-test="slot">Iniciado em 05/01/2027.</p>' },
        });

        expect(wrapper.find('[data-test="slot"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="trial-notice-pending"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="trial-notice-compact"]').exists()).toBe(false);
    });

    it('no Plano não tem «×», botões de adesão nem a oferta, que a página já oferece', () => {
        const wrapper = mount(TrialNoticeCard, { props: { notice: notice(), variant: 'plan' } });

        expect(wrapper.find('[data-test="trial-notice-dismiss"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="trial-notice-action-adhere"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="trial-notice-action-advantages"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="trial-notice-offer-founder"]').exists()).toBe(false);
    });
});
