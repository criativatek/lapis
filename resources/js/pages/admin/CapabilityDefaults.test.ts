import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import CapabilityVouchers from './CapabilityVouchers.vue';
import CommercialAccount from './CommercialAccount.vue';

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, reactive } = await import('vue');
    const stub = defineComponent({ setup: () => () => null });

    return {
        Head: stub,
        Link: stub,
        Form: stub,
        router: { post: vi.fn() },
        useForm: (data: Record<string, unknown>) =>
            reactive({
                ...data,
                errors: {},
                processing: false,
                post: vi.fn(),
                reset: vi.fn(),
            }),
    };
});

const defaults = (endsOn: string | null) => ({
    experimentalKeys: ['accompaniment', 'higher_education'],
    experimentalDays: 90,
    higherEducationDays: endsOn ? 246 : 90,
    higherEducationEndsOn: endsOn,
});

const modules = [
    { key: 'accompaniment', name: 'Educação Especial e Inclusão' },
    { key: 'higher_education', name: 'Ensino Superior' },
];

const vouchers = (endsOn: string | null) =>
    mount(CapabilityVouchers, {
        props: {
            modules,
            presets: [],
            organizations: [],
            vouchers: [],
            capabilityDefaults: defaults(endsOn),
        },
    });

type Grant = {
    ulid: string;
    source: 'voucher' | 'direct';
    reason: string | null;
    startsAt: string;
    expiresAt: string;
    revokedAt: string | null;
    active: boolean;
    scheduled?: boolean;
    modules: { key: string; name: string }[];
    renewalDays?: number;
    areaGrant?: boolean;
};

const account = (
    endsOn: string | null,
    capabilityGrants: Grant[] = [],
    capabilityDefaults: ReturnType<typeof defaults> & {
        experimentalDaysByKey?: Record<string, number>;
    } = defaults(endsOn),
) =>
    mount(CommercialAccount, {
        props: {
            account: {
                ulid: 'a',
                name: 'Conta',
                type: 'personal',
                created_at: null,
                owner: null,
            },
            current: null,
            history: [],
            overrides: [],
            payments: [],
            totals: { paid_cents: 0, payment_count: 0, currency: 'EUR' },
            audit: [],
            options: { conditions: [], methods: [], statuses: [] },
            condition_locked: false,
            founderSeat: null,
            aiSwitch: {
                state: 'plan',
                off: false,
                ours: 0,
                blocked: 0,
                total: 7,
                since: null,
                by: null,
                reason: null,
            },
            capabilityModules: modules,
            capabilityGrants,
            capabilityDefaults,
        },
    });

describe.each([
    ['códigos', vouchers],
    ['conta', account],
])('duração sugerida para o Superior (%s)', (_, page) => {
    async function choose(endsOn: string | null, keys: string[]) {
        const wrapper = page(endsOn);

        for (const key of keys) {
            await wrapper
                .get(`input[type="checkbox"][value="${key}"]`)
                .setValue(true);
        }

        await nextTick();

        return wrapper;
    }

    const duration = (wrapper: {
        findAll: ReturnType<typeof page>['findAll'];
    }) =>
        wrapper
            .findAll('input[type="number"]')
            .map((input) => (input.element as HTMLInputElement).value);

    it('com data configurada, di-la e sugere até lá', async () => {
        const wrapper = await choose('31/08/2027', ['higher_education']);

        expect(duration(wrapper)).toContain('246');
        expect(wrapper.text()).toContain('31/08/2027');
    });

    it('sem data, sugere 90 dias e não promete nada', async () => {
        const wrapper = await choose(null, ['higher_education']);

        expect(duration(wrapper)).toContain('90');
        expect(wrapper.text()).not.toContain('fase experimental');
    });

    it('não dá a duração do Superior à Educação Especial', async () => {
        const wrapper = await choose('31/08/2027', [
            'higher_education',
            'accompaniment',
        ]);

        expect(duration(wrapper)).toContain('90');
        expect(duration(wrapper)).not.toContain('246');
        expect(wrapper.text()).not.toContain('31/08/2027');
    });
});

describe.each([
    [
        'códigos',
        (byKey: Record<string, number>) =>
            mount(CapabilityVouchers, {
                props: {
                    modules,
                    presets: [],
                    organizations: [],
                    vouchers: [],
                    capabilityDefaults: {
                        ...defaults('31/08/2027'),
                        experimentalDaysByKey: byKey,
                    },
                },
            }),
    ],
    [
        'conta',
        (byKey: Record<string, number>) =>
            account('31/08/2027', [], {
                ...defaults('31/08/2027'),
                experimentalDaysByKey: byKey,
            }),
    ],
])('duração sugerida pelo servidor (%s)', (_, page) => {
    async function suggested(keys: string[]): Promise<string[]> {
        const wrapper = page({ accompaniment: 200, higher_education: 246 });

        for (const key of keys) {
            await wrapper
                .get(`input[type="checkbox"][value="${key}"]`)
                .setValue(true);
        }

        await nextTick();

        return wrapper
            .findAll('input[type="number"]')
            .map((input) => (input.element as HTMLInputElement).value);
    }

    it('usa os dias que o servidor calcula para cada capacidade', async () => {
        expect(await suggested(['accompaniment'])).toContain('200');
        expect(await suggested(['higher_education'])).toContain('246');
    });

    it('com várias capacidades, vale a menor', async () => {
        const values = await suggested(['higher_education', 'accompaniment']);

        expect(values).toContain('200');
        expect(values).not.toContain('246');
    });
});

describe('revogar uma concessão de área terminada', () => {
    const grant = (reason: string, areaGrant: boolean): Grant => ({
        ulid: reason,
        source: 'direct',
        reason,
        startsAt: '2026-10-15T10:00:00+01:00',
        expiresAt: '2026-11-15T10:00:00+00:00',
        revokedAt: null,
        active: false,
        scheduled: false,
        modules: [modules[0]],
        renewalDays: 90,
        areaGrant,
    });

    it('oferece «Revogar» só à da área e avisa que revoga as outras da mesma área', async () => {
        const confirm = vi.fn(() => false);
        vi.stubGlobal('confirm', confirm);
        const wrapper = account(null, [
            grant('Concessão da área', true),
            grant('Piloto', false),
        ]);

        const buttons = wrapper.findAll(
            '[data-testid="capability-grant-revoke"]',
        );

        expect(buttons).toHaveLength(1);
        await buttons[0].trigger('click');
        expect(confirm).toHaveBeenCalledWith(
            expect.stringContaining(
                'outras concessões não revogadas da mesma área',
            ),
        );
        vi.unstubAllGlobals();
    });
});

describe('erro do motivo na atribuição direta', () => {
    it('mostra o erro do servidor junto ao campo do motivo', async () => {
        const wrapper = account(null);
        const form = (
            wrapper.vm as unknown as {
                $: {
                    setupState: {
                        capabilityGrantForm: { errors: Record<string, string> };
                    };
                };
            }
        ).$.setupState.capabilityGrantForm;

        form.errors.reason =
            'Este motivo está reservado às concessões de uma área experimental. Escreva outro.';
        await nextTick();

        expect(
            wrapper.get('[data-testid="capability-grant-reason-error"]').text(),
        ).toContain('Este motivo está reservado');
    });
});
