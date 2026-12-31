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
    state: 'off' | 'partial' | 'plan';
    off: boolean;
    ours: number;
    blocked: number;
    total: number;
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
            state: 'plan',
            off: false,
            ours: 0,
            blocked: 0,
            total: 7,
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
            'A IA está desligada nesta organização, a pedido.',
        );
        expect(section.text()).toContain('não escreva nomes de pessoas');
        expect(section.text()).not.toContain('Voltar a ligar a IA');

        await section.findAll('button')[0].trigger('click');
        expect(posts.at(-1)?.url).toBe('/admin/commercial/conta-ulid/ai/off');
    });

    it('com a IA desligada, mostra desde quando, por quem e porquê, e oferece voltar a ligar', async () => {
        posts.length = 0;
        const wrapper = page({
            state: 'off',
            off: true,
            ours: 7,
            blocked: 7,
            total: 7,
            since: '2026-06-01 10:00:00',
            by: 'Operadora Fictícia',
            reason: 'Pedido escrito da direção.',
        });
        const section = wrapper.find(
            'section[aria-labelledby="ai-switch-title"]',
        );

        expect(section.text()).toContain(
            'A IA está desligada nesta organização, a pedido.',
        );
        expect(section.text()).toContain('Desde 01/06/2026');
        expect(section.text()).not.toContain('Desligar a IA nesta organização');
        expect(section.text()).toContain('Operadora Fictícia');
        expect(section.text()).toContain('Motivo: Pedido escrito da direção.');
        expect(section.text()).toContain('Voltar a ligar a IA');

        await section.findAll('button')[0].trigger('click');
        expect(posts.at(-1)?.url).toBe('/admin/commercial/conta-ulid/ai/on');
    });
    it('num estado parcial, diz quantas chaves estão fechadas e oferece os dois sentidos', () => {
        const wrapper = page({
            state: 'partial',
            off: false,
            ours: 6,
            blocked: 6,
            total: 7,
            since: '2026-06-01 10:00:00',
            by: null,
            reason: null,
        });
        const section = wrapper.find(
            'section[aria-labelledby="ai-switch-title"]',
        );

        expect(section.text()).toContain('A IA está fechada em 6 de 7 chaves.');
        expect(section.text()).toContain('Este botão fechou 6.');
        expect(section.text()).toContain('1 continua(m) aberta(s).');
        expect(section.text()).not.toContain('Outras exceções de módulo');
        expect(section.text()).toContain('Desligar a IA nesta organização');
        expect(section.text()).toContain('Voltar a ligar a IA');
    });
});
