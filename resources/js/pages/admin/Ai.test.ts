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
