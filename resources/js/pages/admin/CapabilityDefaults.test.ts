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

const account = (endsOn: string | null) =>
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
            capabilityModules: modules,
            capabilityGrants: [],
            capabilityDefaults: defaults(endsOn),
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
