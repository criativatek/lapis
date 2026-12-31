import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import CommercialAccount from './CommercialAccount.vue';

const posts = vi.hoisted(() => [] as { url: string }[]);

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
                post: (url: string) => posts.push({ url }),
                reset: vi.fn(),
                clearErrors: vi.fn(),
            }),
    };
});

type AiSwitch = {
    off: boolean;
    since: string | null;
    by: string | null;
    reason: string | null;
};

const page = (aiSwitch: AiSwitch) =>
    mount(CommercialAccount, {
        props: {
            account: {
                ulid: 'conta-ulid',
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
            aiSwitch,
            capabilityModules: [],
            capabilityGrants: [],
            capabilityDefaults: { experimentalKeys: [], experimentalDays: 90 },
        },
    });

describe('admin/CommercialAccount — IA desligada a pedido da organização', () => {
    it('com a IA ligada, oferece desligá-la e diz o que o titular vê', async () => {
        posts.length = 0;
        const wrapper = page({
            off: false,
            since: null,
            by: null,
            reason: null,
        });
        const section = wrapper.find(
            'section[aria-labelledby="ai-switch-title"]',
        );

        expect(section.text()).toContain(
            'A IA segue o plano desta organização',
        );
        expect(section.text()).toContain('Desligar a IA nesta organização');
        expect(section.text()).toContain(
            'O titular vê apenas «IA desligada nesta organização, a pedido»',
        );

        await section.find('form').trigger('submit');
        expect(posts.at(-1)?.url).toBe('/admin/commercial/conta-ulid/ai/off');
    });

    it('com a IA desligada, mostra desde quando, por quem e porquê, e oferece voltar a ligar', async () => {
        posts.length = 0;
        const wrapper = page({
            off: true,
            since: '2026-06-01 10:00:00',
            by: 'Operadora Fictícia',
            reason: 'Pedido escrito da direção.',
        });
        const section = wrapper.find(
            'section[aria-labelledby="ai-switch-title"]',
        );

        expect(section.text()).toContain(
            'A IA está desligada nesta organização.',
        );
        expect(section.text()).toContain('Operadora Fictícia');
        expect(section.text()).toContain('Motivo: Pedido escrito da direção.');
        expect(section.text()).toContain('Voltar a ligar a IA');

        await section.find('form').trigger('submit');
        expect(posts.at(-1)?.url).toBe('/admin/commercial/conta-ulid/ai/on');
    });
});
