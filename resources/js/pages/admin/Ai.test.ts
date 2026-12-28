import type * as Inertia from '@inertiajs/vue3';
import { enableAutoUnmount, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Ai from './Ai.vue';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...(await importOriginal<typeof Inertia>()),
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    usePage: () => ({ props: { auth: {} } }),
}));

enableAutoUnmount(afterEach);

function props(serverPrevails: boolean, monthly: number) {
    return {
        settings: {
            server_prevails: serverPrevails,
            ai_enabled: !serverPrevails,
            ai_provider: null,
            ai_model: null,
            ai_timeout_seconds: null,
            ai_max_output_tokens: null,
            ai_per_minute: null,
            ai_organization_per_minute: null,
            ai_quotas: { ai_pool: {}, ai_user_tokens: { monthly } },
            credential_set: false,
            credential_hint: null,
            credential_set_at: null,
        },
        status: {
            available: true,
            unavailable_reason: null,
            effective: {
                driver: 'gemini',
                model: 'modelo',
                timeout: 25,
                max_output_tokens: 2048,
                max_output_tokens_ceiling: 8192,
                per_minute: 7,
                organization_per_minute: 40,
            },
        },
        providers: [],
        capabilities: [],
        budget: {
            month: '2026-12',
            configured: false,
            budget_cents: null,
            consumed_cents: 0,
            reserved_cents: 0,
            carried_over_cents: 0,
            balance_cents: null,
            exempt: {
                accounts: 0,
                consumed_cents: 0,
                reserved_cents: 0,
                carried_over_cents: 0,
                alert_cents: null,
                alerted_cents: null,
                by_capability: [],
                by_provider: [],
            },
            total: { consumed_cents: 0, reserved_cents: 0 },
            by_capability: [],
            by_provider: [],
            by_user: [],
            consumed_percent: null,
            committed_percent: null,
            alert_level: 0,
            exhausted_at: null,
            by_day: [],
            refusals: [],
            pending: [],
            charged_at_maximum: [],
        },
        usage: {
            since: '2026-12-01',
            totals: { calls: 0, succeeded: 0, failed: 0, blocked: 0, billable: 0, total_tokens: 0 },
            by_capability: [],
            by_use_case: [],
            blocked_reasons: [],
        },
    };
}

describe('Definições de IA — que configuração está em vigor', () => {
    it('diz, junto dos limites e da caixa, que vale a configuração do servidor', () => {
        const wrapper = mount(Ai, { props: props(true, 500000) });

        const notes = wrapper.findAll('[data-test="server-limits-note"]');
        expect(notes).toHaveLength(4);
        expect(notes[0].text()).toContain('não se aplicam');
        expect(wrapper.find('[data-test="server-switch-note"]').text()).toContain('A IA está ativa pela configuração do servidor');
        expect(wrapper.find('[data-test="server-switch-note"]').text()).toContain('a IA fica desligada');
        expect(wrapper.find('[data-test="server-credential-note"]').exists()).toBe(true);
        expect(wrapper.find('input[placeholder="Servidor: 25"]').exists()).toBe(true);
    });

    it('explica que ligar a IA confirma o modelo no catálogo ao guardar', () => {
        const wrapper = mount(Ai, { props: props(false, 500000) });

        const note = wrapper.find('[data-test="enable-confirms-model"]').text();
        expect(note).toContain('confirmado no catálogo do fornecedor no momento em que guarda');
        expect(note).toContain('a lista de modelos não é atualizada');
    });

    it('não avisa quando a IA está configurada no backoffice, e mostra os limites guardados ao mudar de estado', async () => {
        const wrapper = mount(Ai, { props: props(true, 500000) });
        const tokens = () => (wrapper.find('[data-test="user-monthly-tokens"]').element as HTMLInputElement).value;

        expect(tokens()).toBe('500000');

        await wrapper.setProps(props(false, 1000));

        expect(tokens()).toBe('1000');
        expect(wrapper.find('[data-test="server-limits-note"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="server-switch-note"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="server-credential-note"]').exists()).toBe(false);
        expect(wrapper.find('input[placeholder="Herdado do .env"]').exists()).toBe(true);
    });
});

describe('Definições de IA — modelo por guardar', () => {
    it('diz que o modelo escolhido ainda não está guardado, sem tocar em «IA ativa»', async () => {
        const wrapper = mount(Ai, { props: props(false, 1000) });
        const enabled = () => (wrapper.find('input[type="checkbox"]').element as HTMLInputElement).checked;
        const before = enabled();

        expect(wrapper.find('[data-test="engine-unsaved"]').exists()).toBe(false);

        await wrapper.find('[data-test="model-input"]').setValue('outro-modelo');

        expect(wrapper.find('[data-test="engine-unsaved"]').text()).toContain('Guardar');
        expect(enabled()).toBe(before);
    });
});

describe('Definições de IA — modo de escolha do modelo', () => {
    function automatic(overrides: Record<string, unknown> = {}) {
        const base = props(false, 1000);

        return {
            ...base,
            settings: {
                ...base.settings,
                ai_provider: 'anthropic',
                ai_model: 'claude-sonnet-5',
                ai_model_mode: 'automatic' as const,
                model_selection: {
                    changed_at: '2026-12-10T04:10:00Z',
                    checked_at: '2026-12-17T04:10:00Z',
                    failed_at: null,
                    failure: null,
                    pending: 'claude-sonnet-6',
                    pending_reason: 'price_unknown',
                },
                ...overrides,
            },
        };
    }

    it('é manual por omissão, com o aviso junto da opção, e permite ligar o automático', async () => {
        const base = props(false, 1000);
        const wrapper = mount(Ai, { props: { ...base, settings: { ...base.settings, ai_provider: 'anthropic' } } });

        expect((wrapper.find('[data-test="mode-manual"]').element as HTMLInputElement).checked).toBe(true);
        expect(wrapper.find('[data-test="mode-note"]').text()).toContain('operacional de imediato');
        expect(wrapper.find('[data-test="model-automatic"]').exists()).toBe(false);

        await wrapper.find('[data-test="mode-automatic"]').setValue();

        expect(wrapper.find('[data-test="model-input"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="engine-unsaved"]').exists()).toBe(true);
    });

    it('não oferece o modo automático a outro fornecedor', () => {
        const base = props(false, 1000);
        const wrapper = mount(Ai, { props: { ...base, settings: { ...base.settings, ai_provider: 'gemini' } } });

        expect(wrapper.find('[data-test="model-mode"]').exists()).toBe(false);
    });

    it('mostra o modelo em uso, o que aguarda validação e a última falha, e deixa voltar ao manual', async () => {
        const wrapper = mount(Ai, { props: automatic() });
        const panel = () => wrapper.find('[data-test="model-automatic"]').text();

        expect(panel()).toContain('claude-sonnet-5');
        expect(panel()).toContain('dezembro de 2026');
        expect(wrapper.find('[data-test="model-pending"]').text()).toContain('claude-sonnet-6');
        expect(wrapper.find('[data-test="model-pending"]').text()).toContain('não está na tabela');
        expect(wrapper.find('[data-test="model-failure"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="engine-unsaved"]').exists()).toBe(false);

        await wrapper.setProps(
            automatic({
                ai_model: 'claude-sonnet-6',
                model_selection: { ...automatic().settings.model_selection, pending: null, failure: 'O fornecedor devolveu um erro.' },
            }),
        );

        expect(panel()).toContain('claude-sonnet-6');
        expect(wrapper.find('[data-test="model-pending"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="model-failure"]').text()).toContain('devolveu um erro');
        expect(wrapper.find('[data-test="engine-unsaved"]').exists()).toBe(false);

        await wrapper.find('[data-test="mode-manual"]').setValue();

        expect(wrapper.find('[data-test="model-input"]').exists()).toBe(true);
    });
});
