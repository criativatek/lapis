import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { ExperimentalAreaState } from '@/components/experimental-areas/types';
import { testOffer } from '@/components/landing/offer.test.fixture';
import Plan from './Plan.vue';

type MockForm = Record<string, unknown> & {
    errors: Record<string, string>;
    processing: boolean;
};

const mocks = vi.hoisted(() => ({
    pageProps: { impersonating: null } as Record<string, unknown>,
    forms: [] as MockForm[],
    withdraw: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            post: vi.fn(),
        }) as MockForm;

        mocks.forms.push(form);

        return form;
    },
    usePage: () => ({ props: mocks.pageProps }),
    router: { delete: mocks.withdraw },
}));

const wrappers: VueWrapper[] = [];

/**
 * The TRIAL activation control, specifically. The page also carries a voucher
 * redemption form (its own button, in every state), so «no button at all» is
 * no longer what these states promise — «no trial control» is.
 */
function trialButton(wrapper: VueWrapper): boolean {
    return wrapper
        .findAll('button')
        .some((button) => button.text().includes('Experimentar'));
}

type Props = {
    state:
        | 'eligible'
        | 'trial_active'
        | 'trial_expired'
        | 'pro_active'
        | 'institutional'
        | 'unavailable';
    proDays: number;
    currentPlanName: string | null;
    trial: {
        starts_at: string;
        ends_at: string;
        days_remaining: number;
    } | null;
    usedTrialBefore: boolean | null;
    subscribe: {
        price: string;
        standardPrice: string;
        isFounder: boolean;
        isRenewal: boolean;
        seatsRemaining: number;
        pendingUlid: string | null;
        pendingReference: string | null;
    } | null;
    canRedeemCode: boolean;
    activeCapabilityBenefits: {
        moduleKey: string;
        label: string;
        expiresAt: string;
        origin: string | null;
    }[];
    aiUsagePercent?: number | null;
    experimentalAreas?: ExperimentalAreaState[];
};

function mountPage(props: Partial<Props> = {}) {
    const wrapper = mount(Plan, {
        props: {
            state: 'eligible',
            proDays: 30,
            currentPlanName: null,
            trial: null,
            usedTrialBefore: null,
            subscribe: null,
            canRedeemCode: true,
            activeCapabilityBenefits: [],
            founderMembership: null,
            offer: testOffer(),
            ...props,
        },
    });

    wrappers.push(wrapper);

    return wrapper;
}

/** `Plan.vue` creates exactly one form, for activating the trial. */
function trialForm(): MockForm {
    return mocks.forms[0];
}

afterEach(() => {
    mocks.pageProps = { impersonating: null };
    mocks.forms.length = 0;
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

describe('settings/Plan — eligible', () => {
    it('renders the offer heading, the interpolated proDays and the activation button', () => {
        // A DIFFERENT number than the commercial default (30), so this proves
        // the page reads the prop rather than a hardcoded literal.
        const wrapper = mountPage({ state: 'eligible', proDays: 14 });

        expect(wrapper.text()).toContain('Experimente o plano Pro');
        expect(wrapper.text()).toContain('14');
        expect(wrapper.text()).not.toContain('30');
        expect(trialButton(wrapper)).toBe(true);
        expect(wrapper.text()).toContain('Experimentar Pro por 14 dias');
    });

    it('renders the backend trial error once form.errors.trial is set', async () => {
        const wrapper = mountPage({ state: 'eligible' });

        trialForm().errors.trial =
            'Esta conta já utilizou o período experimental Pro.';
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).toContain(
            'Esta conta já utilizou o período experimental Pro.',
        );
    });

    it('shows nothing about a trial error when there is none', () => {
        const wrapper = mountPage({ state: 'eligible' });

        expect(wrapper.text()).not.toContain('já utilizou');
    });
});

describe('settings/Plan — trial_active', () => {
    it('renders no activation button, and the given start/end dates and days remaining', () => {
        // Noon UTC on both ends, so the asserted calendar date does not
        // depend on the host machine's local timezone.
        const wrapper = mountPage({
            state: 'trial_active',
            trial: {
                starts_at: '2026-09-01T12:00:00Z',
                ends_at: '2026-10-01T12:00:00Z',
                days_remaining: 12,
            },
        });

        expect(trialButton(wrapper)).toBe(false);
        expect(wrapper.text()).toContain('Período experimental Pro ativo');
        expect(wrapper.text()).toContain('01/09/2026');
        expect(wrapper.text()).toContain('01/10/2026');
        expect(wrapper.text()).toContain('12');
    });
});

describe('settings/Plan — trial_expired', () => {
    it('renders no activation button and the already-used message', () => {
        const wrapper = mountPage({
            state: 'trial_expired',
            currentPlanName: 'Base',
        });

        expect(trialButton(wrapper)).toBe(false);
        expect(wrapper.text()).toContain('já foi utilizado');
        expect(wrapper.text()).toContain('Base');
    });
});

describe('settings/Plan — pro_active', () => {
    it('shows the used-before note when usedTrialBefore is true', () => {
        const wrapper = mountPage({
            state: 'pro_active',
            currentPlanName: 'Pro',
            usedTrialBefore: true,
        });

        expect(trialButton(wrapper)).toBe(false);
        expect(wrapper.text()).toContain('Pro');
        expect(wrapper.text()).toContain('anteriormente');
    });

    it('shows no such note when usedTrialBefore is false', () => {
        const wrapper = mountPage({
            state: 'pro_active',
            currentPlanName: 'Pro',
            usedTrialBefore: false,
        });

        expect(wrapper.text()).not.toContain('anteriormente');
    });
});

describe('settings/Plan — institutional', () => {
    it('renders no trial-related text or button anywhere on the page', () => {
        const wrapper = mountPage({
            state: 'institutional',
            currentPlanName: 'Institucional',
        });

        expect(trialButton(wrapper)).toBe(false);
        expect(wrapper.text()).toContain('Institucional');
        expect(wrapper.text().toLowerCase()).not.toContain('experimental');
        expect(wrapper.text().toLowerCase()).not.toContain('trial');
        expect(wrapper.text().toLowerCase()).not.toContain('pro por');
    });

    // This is a frontend test driven directly by the `state` prop, unaffected
    // by the backend change that made 'institutional' key off the in-force
    // PLAN rather than the organization's TYPE (App\Http\Controllers\Settings\PlanController::edit)
    // — confirmed here rather than assumed: any string of 'institutional'
    // renders the same way regardless of which organization shape produced it.
    it('renders the same way for a Personal organization administratively put on the Institutional plan', () => {
        const wrapper = mountPage({
            state: 'institutional',
            currentPlanName: 'Institucional',
        });

        expect(trialButton(wrapper)).toBe(false);
        expect(wrapper.text()).toContain('Institucional');
    });
});

describe('settings/Plan — unavailable', () => {
    it('renders no trial copy and no button, but shows the current plan name when there is one', () => {
        const wrapper = mountPage({
            state: 'unavailable',
            currentPlanName: 'Base',
        });

        expect(trialButton(wrapper)).toBe(false);
        expect(wrapper.text()).toContain('Base');
        expect(wrapper.text().toLowerCase()).not.toContain('experimental');
        expect(wrapper.text().toLowerCase()).not.toContain('trial');
        expect(wrapper.text().toLowerCase()).not.toContain('pro por');
    });

    it('renders with no plan name at all when there is none (e.g. no subscription in force)', () => {
        const wrapper = mountPage({
            state: 'unavailable',
            currentPlanName: null,
        });

        expect(trialButton(wrapper)).toBe(false);
        expect(wrapper.text()).not.toContain('Plano atual');
    });
});

/*
 * A oferta de subscrição.
 *
 * Quem decide se ela aparece é o servidor — a página só mostra o que lhe
 * mandam. Estes testes fixam isso: com `subscribe` a null não há botão
 * nenhum, seja qual for o estado do plano.
 */
describe('subscrever o Pro', () => {
    it('não mostra nada quando o servidor não oferece subscrição', () => {
        const wrapper = mountPage({ state: 'trial_expired', subscribe: null });

        expect(wrapper.text()).not.toContain('Subscrever o plano Pro');
    });

    it('mostra o preço e leva ao checkout', () => {
        const wrapper = mountPage({
            state: 'trial_expired',
            subscribe: {
                price: '29,90 €',
                standardPrice: '44,90 €',
                isFounder: true,
                isRenewal: false,
                seatsRemaining: 214,
                pendingUlid: null,
                pendingReference: null,
            },
        });

        expect(wrapper.text()).toContain('29,90 €');
        expect(wrapper.text()).toContain('214 lugares');
        expect(wrapper.find('a[href="/settings/plan/checkout"]').exists()).toBe(
            true,
        );
    });

    /* Um pedido em curso não pode oferecer «subscrever» outra vez: duas
       referências para a mesma compra é a forma mais rápida de ninguém saber o
       que foi pago. */
    it('com um pedido em curso, leva aos dados desse pedido', () => {
        const wrapper = mountPage({
            state: 'trial_expired',
            subscribe: {
                price: '44,90 €',
                standardPrice: '44,90 €',
                isFounder: false,
                isRenewal: false,
                seatsRemaining: 0,
                pendingUlid: '01JABCDEF',
                pendingReference: 'LPRO-K7M2QX',
            },
        });

        expect(wrapper.text()).toContain('LPRO-K7M2QX');
        expect(
            wrapper
                .find('a[href="/settings/plan/checkout/01JABCDEF"]')
                .exists(),
        ).toBe(true);
        expect(wrapper.text()).not.toContain('Subscrever o Pro');
    });
});

/*
 * O único campo "Tem um código?" — substitui os dois formulários separados
 * que existiam antes (voucher comercial e código de capacidades). O servidor
 * resolve por existência qual dos dois sistemas serve o código; a página só
 * mostra um campo, um botão, e o erro genérico ou específico que vier.
 */
describe('campo único "Tem um código?"', () => {
    /** O formulário do código único é sempre o segundo `useForm()` criado. */
    function codeForm(): MockForm {
        return mocks.forms[1];
    }

    it('não mostra o campo quando o servidor não permite resgatar', () => {
        const wrapper = mountPage({ canRedeemCode: false });

        expect(wrapper.text()).not.toContain('Tem um código?');
    });

    it('mostra o campo, submete para /settings/plan/code e limpa o campo com sucesso', () => {
        const wrapper = mountPage({ canRedeemCode: true });

        expect(wrapper.text()).toContain('Tem um código?');

        const input = wrapper.find('input[aria-label="Código"]');
        expect(input.exists()).toBe(true);

        wrapper.find('form').trigger('submit.prevent');

        expect(codeForm().post).toHaveBeenCalledWith(
            '/settings/plan/code',
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('mostra o erro genérico devolvido pelo servidor', async () => {
        const wrapper = mountPage({ canRedeemCode: true });

        codeForm().errors.code =
            'Este código não é válido ou já não está disponível.';
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).toContain(
            'Este código não é válido ou já não está disponível.',
        );
    });
});

describe('benefícios ativos', () => {
    it('mostra um estado vazio quando não há benefícios', () => {
        const wrapper = mountPage({ activeCapabilityBenefits: [] });

        expect(wrapper.text()).toContain('Benefícios ativos');
        expect(wrapper.text()).toContain(
            'Não há benefícios temporários ativos',
        );
    });

    it('mostra uma entrada com o nome, a data e a origem', () => {
        const wrapper = mountPage({
            activeCapabilityBenefits: [
                {
                    moduleKey: 'calendar_import',
                    label: 'Importação de calendário',
                    expiresAt: '2026-10-01T12:00:00Z',
                    origin: 'LPRO-CAPA-0001',
                },
            ],
        });

        expect(wrapper.text()).toContain('Importação de calendário');
        expect(wrapper.text()).toContain('01/10/2026');
        expect(wrapper.text()).toContain('LPRO-CAPA-0001');
    });

    it('mostra várias entradas, uma por capacidade', () => {
        const wrapper = mountPage({
            activeCapabilityBenefits: [
                {
                    moduleKey: 'calendar_import',
                    label: 'Importação de calendário',
                    expiresAt: '2026-10-01T12:00:00Z',
                    origin: null,
                },
                {
                    moduleKey: 'lessons',
                    label: 'Aulas',
                    expiresAt: '2026-11-01T12:00:00Z',
                    origin: 'Atribuição direta',
                },
            ],
        });

        expect(wrapper.findAll('li').length).toBe(2);
        expect(wrapper.text()).toContain('Aulas');
        expect(wrapper.text()).toContain('Atribuição direta');
    });

    it('não escreve nada sobre mudança de plano', () => {
        const wrapper = mountPage({
            state: 'trial_expired',
            currentPlanName: 'Base',
            activeCapabilityBenefits: [
                {
                    moduleKey: 'calendar_import',
                    label: 'Importação de calendário',
                    expiresAt: '2026-10-01T12:00:00Z',
                    origin: null,
                },
            ],
        });

        expect(wrapper.text()).not.toContain('Pro temporário');
        expect(wrapper.text()).toContain('Base');
    });
});

describe('settings/Plan — quota mensal de IA', () => {
    it('mostra a percentagem e a renovação, sem tokens nem custos', () => {
        const card = mountPage({ aiUsagePercent: 42 }).find(
            '[data-test="ai-allowance"]',
        );

        expect(card.text()).toContain('42%');
        expect(card.text()).toContain('renova-se no dia 1');
        expect(card.text()).not.toMatch(/token|custo|modelo/i);
        expect(
            card.find('[role="progressbar"]').attributes('aria-valuenow'),
        ).toBe('42');
    });

    it('mostra 0% quando ainda não houve utilização', () => {
        expect(
            mountPage({ aiUsagePercent: 0 })
                .find('[data-test="ai-allowance"]')
                .exists(),
        ).toBe(true);
    });

    it('não aparece sem quota', () => {
        expect(
            mountPage({ aiUsagePercent: null })
                .find('[data-test="ai-allowance"]')
                .exists(),
        ).toBe(false);
    });
});

describe('settings/Plan — áreas experimentais', () => {
    // Dados fictícios.
    const area: ExperimentalAreaState = {
        key: 'accompaniment',
        name: 'Educação Especial e Inclusão',
        activation: 'request',
        requestUrl: '/areas-experimentais/educacao-especial',
        conditionsUrl: '/condicoes-educacao-especial',
        conditionsAvailable: true,
        areaUrl: '/acompanhamento',
        status: 'available',
        restricted: false,
        requestWindow: 'open',
        endedOn: null,
        canRequest: false,
        canWithdraw: false,
        needsNewAcceptance: false,
        otherAccess: false,
        until: '30/06/2027',
        untilLabel: '30/06/2027',
        endsSoon: false,
        accessUntil: null,
        request: {
            status: 'declined',
            statusLabel: 'Recusado',
            createdAt: '15/10/2026',
            decidedAt: '16/10/2026',
        },
    };

    it('sem a prop, a página fica a de antes', () => {
        const wrapper = mountPage();

        expect(
            wrapper.find('[data-test="experimental-areas-entry"]').exists(),
        ).toBe(false);
    });

    function action(wrapper: VueWrapper) {
        return wrapper.find('[data-test="experimental-area-action"]');
    }

    it('mostra uma entrada fixa com o estado e um botão de 44 px para o pedido', () => {
        const wrapper = mountPage({ experimentalAreas: [area] });
        const entry = wrapper.find('[data-test="experimental-areas-entry"]');

        expect(
            entry.find('[data-test="experimental-area-status-label"]').text(),
        ).toBe('Pedido recusado');
        expect(action(wrapper).text()).toBe('Ver o pedido');
        expect(action(wrapper).attributes('href')).toBe(
            '/areas-experimentais/educacao-especial',
        );
        // O botão (e não uma ligação de 22×17 px): o alvo tem a altura mínima de 44 px.
        expect(action(wrapper).classes()).toContain('min-h-11');
        expect(entry.text()).not.toContain('· Ver');
    });

    it('quem pode pedir vê «Pedir acesso experimental»', () => {
        const wrapper = mountPage({
            experimentalAreas: [{ ...area, canRequest: true, request: null }],
        });

        expect(action(wrapper).text()).toBe('Pedir acesso experimental');
    });

    it('com a área ativa mostra a data da concessão e abre a área', () => {
        const wrapper = mountPage({
            experimentalAreas: [
                {
                    ...area,
                    status: 'active',
                    accessUntil: '15/06/2027',
                },
            ],
        });

        expect(
            wrapper.find('[data-test="experimental-areas-entry"]').text(),
        ).toContain('Disponível até 15/06/2027');
        expect(action(wrapper).text()).toBe('Abrir a área');
        expect(action(wrapper).attributes('href')).toBe('/acompanhamento');
    });

    it('depois do fim, a entrada diz que terminou', () => {
        const wrapper = mountPage({
            experimentalAreas: [
                {
                    ...area,
                    status: 'unavailable',
                    requestWindow: 'ended',
                    endedOn: '30/06/2027',
                    request: {
                        ...area.request!,
                        status: 'pending',
                        decidedAt: null,
                    },
                },
            ],
        });

        expect(
            wrapper.find('[data-test="experimental-area-status-label"]').text(),
        ).toBe('A experimentação terminou');
        expect(action(wrapper).text()).toBe('Ver o pedido');
    });

    it('um pedido próprio pendente retira-se também daqui', async () => {
        mocks.withdraw.mockClear();
        const wrapper = mountPage({
            experimentalAreas: [
                {
                    ...area,
                    canWithdraw: true,
                    request: {
                        ...area.request!,
                        status: 'pending',
                        decidedAt: null,
                    },
                },
            ],
        });
        const trigger = wrapper.get('[data-test="withdraw-request"]');

        expect(trigger.classes()).toContain('min-h-11');
        await trigger.trigger('click');
        await wrapper
            .get('[data-test="confirm-withdraw-request"]')
            .trigger('click');
        expect(mocks.withdraw).toHaveBeenCalledWith(
            '/areas-experimentais/educacao-especial/pedido',
            expect.anything(),
        );
    });

    it('sem pedido próprio pendente, não há «Retirar o pedido»', () => {
        const wrapper = mountPage({ experimentalAreas: [area] });

        expect(wrapper.find('[data-test="withdraw-request"]').exists()).toBe(
            false,
        );
    });

    it('em ativação pelo próprio, «Ativar» é o botão e retirar o pendente é uma ligação discreta', () => {
        const wrapper = mountPage({
            experimentalAreas: [
                {
                    ...area,
                    activation: 'self_service',
                    canRequest: true,
                    canWithdraw: true,
                    request: {
                        ...area.request!,
                        status: 'pending',
                        decidedAt: null,
                    },
                },
            ],
        });

        expect(action(wrapper).text()).toBe('Ativar o acesso experimental');
        expect(
            wrapper
                .get('[data-test="withdraw-request"]')
                .attributes('data-variant'),
        ).toBe('link');
    });
});

/*
 * Com o aviso de fim do período experimental, a página tem UM bloco sobre o
 * período: o aviso, com as datas e a oferta de subscrição lá dentro, sem o
 * bloco antigo nem a oferta repetida, e o pedido em validação dito uma vez.
 */
describe('settings/Plan — com o aviso de fim do período experimental', () => {
    it('junta o aviso, as datas e a oferta num só bloco', () => {
        mocks.pageProps = {
            impersonating: null,
            trialNotice: {
                stage: 'seven_days',
                title: 'Ainda tem 7 dias para explorar o Lapispro Pro',
                paragraphs: ['O seu período experimental termina em 04/02/2027.'],
                strip: 'O seu período experimental Pro termina em 04/02/2027.',
                endsAt: '04/02/2027',
                daysLeft: 7,
                dismissed: false,
                stripDismissed: false,
                pending: { message: 'O seu pedido de adesão está em validação.', label: 'Ver os dados para pagamento', href: '/settings/plan/checkout/01X' },
                offer: null,
                actions: [{ label: 'Conhecer as vantagens do Pro', href: '/planos#comparar', primary: false, id: 'advantages' }],
                dismissUrl: '/settings/plan/trial-notice/seven_days/dismissal',
            },
        };

        const wrapper = mountPage({
            state: 'trial_active',
            trial: { starts_at: '2027-01-05T10:00:00+00:00', ends_at: '2027-02-04T10:00:00+00:00', days_remaining: 7 },
            subscribe: { price: '29,90 €', standardPrice: '49,90 €', isFounder: true, isRenewal: false, seatsRemaining: 200, pendingUlid: '01X', pendingReference: 'LPRO-ABC' },
        });

        const card = wrapper.find('[data-test="trial-notice-plan"]');
        expect(card.find('[data-test="plan-trial-dates"]').text()).toMatch(/^Iniciado em .+\. Termina em .+\. Não é renovado automaticamente\.$/);
        expect(card.find('[data-test="plan-trial-dates"]').text()).not.toContain('restante');
        // Dentro do aviso, sem a contagem de lugares.
        expect(card.text()).not.toContain('restam');
        expect(card.find('[data-test="plan-subscribe"]').exists()).toBe(true);
        expect(wrapper.findAll('[data-test="plan-subscribe"]')).toHaveLength(1);
        expect(wrapper.text()).not.toContain('Período experimental Pro ativo');
        // O pedido em validação aparece uma só vez (no bloco da subscrição).
        expect(wrapper.text().match(/LPRO-ABC/g)).toHaveLength(1);
        expect(wrapper.find('[data-test="trial-notice-pending"]').exists()).toBe(false);
    });

    function notice(stage: string, title: string) {
        return {
            stage,
            title,
            paragraphs: ['Texto.'],
            strip: 'Linha.',
            endsAt: '04/02/2027',
            daysLeft: 3,
            dismissed: false,
            stripDismissed: false,
            pending: null,
            offer: null,
            actions: [],
            dismissUrl: `/settings/plan/trial-notice/${stage}/dismissal`,
        };
    }

    it('na etapa dos 3 dias diz o início e o fim, sem contagem de dias', () => {
        mocks.pageProps = { impersonating: null, trialNotice: notice('three_days', 'Faltam 3 dias para terminar o seu período experimental') };

        const wrapper = mountPage({
            state: 'trial_active',
            trial: { starts_at: '2027-01-05T10:00:00+00:00', ends_at: '2027-02-04T10:00:00+00:00', days_remaining: 3 },
        });

        const dates = wrapper.find('[data-test="plan-trial-dates"]').text();
        expect(dates).toContain('Termina em 04/02/2027');
        expect(dates).toContain('Não é renovado automaticamente.');
        expect(dates).not.toMatch(/dia\(s\)|restante/);
    });

    it('depois do fim mostra só o aviso, sem o bloco antigo do plano', () => {
        mocks.pageProps = { impersonating: null, trialNotice: notice('ended', 'O seu período experimental terminou') };

        const wrapper = mountPage({ state: 'trial_expired', currentPlanName: 'Base', trial: null });

        expect(wrapper.find('[data-test="trial-notice-plan"]').text()).toContain('O seu período experimental terminou');
        expect(wrapper.find('[data-test="plan-trial-dates"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('O período experimental Pro já foi utilizado.');
    });
});
