import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import AiBudgetPanel from './AiBudgetPanel.vue';
import type { AiBudget } from './AiBudgetPanel.vue';

const empty: AiBudget = {
    month: '2027-01',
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
};

describe('Orçamento global da IA', () => {
    it('diz que sem orçamento nada é enviado', () => {
        const wrapper = mount(AiBudgetPanel, {
            props: { budget: empty, capabilities: [] },
        });

        expect(
            wrapper.find('[data-test="budget-unconfigured"]').text(),
        ).toContain('nenhum pedido faturável');
        expect(wrapper.find('[data-test="budget-total"]').text()).toBe('—');
    });

    it('mostra o saldo, o consumo por utilizador interno e os pendentes', () => {
        const wrapper = mount(AiBudgetPanel, {
            props: {
                capabilities: [
                    { value: 'help_assistant', label: 'Assistente' },
                ],
                budget: {
                    ...empty,
                    configured: true,
                    budget_cents: 1000,
                    balance_cents: 900,
                    by_capability: [
                        { key: 'help_assistant', calls: 2, cents: 100 },
                    ],
                    by_user: [{ key: '7', calls: 2, cents: 100 }],
                    refusals: [{ reason: 'platform_budget', count: 3 }],
                    pending: [
                        {
                            operation_id: 'OP1',
                            capability: 'help_assistant',
                            month: '2027-01',
                            provider: 'fake',
                            model: 'modelo',
                            reserved_cents: 50,
                            created_at: '2027-01-02T10:00:00+00:00',
                        },
                    ],
                },
            },
        });

        const text = wrapper.text();
        expect(wrapper.find('[data-test="budget-unconfigured"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-test="budget-balance"]').text()).toContain(
            '9,00',
        );
        expect(text).toContain('Assistente');
        expect(text).toContain('#7');
        expect(text).toContain('Saldo global insuficiente: 3');
        expect(text).toContain('OP1');
    });

    it('mostra o mês por extenso, as percentagens, o último alerta e a falta de saldo', () => {
        const wrapper = mount(AiBudgetPanel, {
            props: {
                capabilities: [],
                budget: {
                    ...empty,
                    configured: true,
                    budget_cents: 1000,
                    consumed_percent: 80,
                    committed_percent: 92,
                    alert_level: 90,
                    exhausted_at: '2027-01-20T10:00:00+00:00',
                },
            },
        });

        expect(wrapper.find('h2').text()).toContain('janeiro de 2027');
        expect(wrapper.find('[data-test="budget-percent"]').text()).toContain(
            '80 %',
        );
        expect(wrapper.find('[data-test="budget-percent"]').text()).toContain(
            '92 %',
        );
        expect(wrapper.find('[data-test="budget-percent"]').text()).toContain(
            'Último alerta: 90 %',
        );
        expect(wrapper.find('[data-test="budget-exhausted"]').text()).toContain(
            'falta de saldo',
        );
    });

    it('não mostra consumo por utilizador a quem o servidor não o envia', () => {
        const wrapper = mount(AiBudgetPanel, {
            props: { budget: { ...empty, by_user: null }, capabilities: [] },
        });

        expect(wrapper.text()).not.toContain('Por utilizador');
    });

    it('lista o que foi cobrado pelo máximo e como corrigir', () => {
        const wrapper = mount(AiBudgetPanel, {
            props: {
                capabilities: [
                    { value: 'help_assistant', label: 'Assistente' },
                ],
                budget: {
                    ...empty,
                    charged_at_maximum: [
                        {
                            operation_id: 'OP2',
                            month: '2027-01',
                            capability: 'help_assistant',
                            provider: 'fake',
                            model: 'modelo',
                            reserved_cents: 50,
                            created_at: '2027-01-02T10:00:00+00:00',
                        },
                    ],
                },
            },
        });

        const text = wrapper.find('[data-test="budget-maximum"]').text();
        expect(text).toContain('OP2');
        expect(text).toContain('Assistente');
        expect(text).toContain('modelo');
        expect(text).toContain('2 de janeiro de 2027');
        expect(text).toContain('--input=N --output=N');
    });

    it('mostra o consumo regular, o de administração e o total, com aviso informativo', () => {
        const wrapper = mount(AiBudgetPanel, {
            props: {
                capabilities: [],
                budget: {
                    ...empty,
                    configured: true,
                    consumed_cents: 100,
                    reserved_cents: 10,
                    exempt: {
                        ...empty.exempt,
                        accounts: 2,
                        consumed_cents: 250,
                        reserved_cents: 20,
                        alerted_cents: 200,
                        by_provider: [
                            { key: 'anthropic', calls: 1, cents: 250 },
                        ],
                    },
                    total: { consumed_cents: 350, reserved_cents: 30 },
                },
            },
        });

        const split = wrapper.find('[data-test="budget-split"]').text();
        expect(split).toContain('1,00');
        expect(split).toContain('2,50');
        expect(split).toContain('3,50');
        expect(split).toContain('Contas de administração configuradas: 2.');
        expect(split).toContain('despesa faturada');
        expect(
            wrapper.find('[data-test="budget-exempt-alert"]').text(),
        ).toContain('Nada é');
        expect(wrapper.text()).toContain('Administração, por fornecedor');
    });
    it('identifica a conta de demonstração interna dentro dos utilizadores regulares, sem a tirar do total', () => {
        const wrapper = mount(AiBudgetPanel, {
            props: {
                capabilities: [{ value: 'ai_assessment', label: 'Resultados' }],
                budget: {
                    ...empty,
                    configured: true,
                    consumed_cents: 100,
                    exempt: { ...empty.exempt, consumed_cents: 250 },
                    internal_demo: {
                        organizations: 1,
                        calls: 3,
                        exempt_calls: 0,
                        consumed_cents: 40,
                        reserved_cents: 0,
                        by_capability: [
                            { key: 'ai_assessment', calls: 3, cents: 40 },
                        ],
                    },
                    total: { consumed_cents: 350, reserved_cents: 0 },
                },
            },
        });

        const rows = wrapper.findAll('[data-test="budget-split"] tbody tr');
        const labels = rows.map((row) => row.find('th').text());
        // The demonstration line sits right under the regular users, as a part of them.
        expect(labels.indexOf('dos quais, conta de demonstração interna')).toBe(
            labels.indexOf('Utilizadores regulares') + 1,
        );
        expect(
            wrapper.find('[data-test="budget-internal-demo"]').text(),
        ).toContain('0,40');
        // The total is the platform's, not reduced by the demonstration line.
        const total = rows.find((row) =>
            row.text().includes('Total da plataforma'),
        );
        expect(total?.text()).toContain('3,50');
        expect(
            wrapper.find('[data-test="budget-internal-demo-note"]').text(),
        ).toContain('já incluídas nos utilizadores regulares');
        expect(wrapper.text()).toContain(
            'Conta de demonstração interna, por funcionalidade',
        );
        expect(
            wrapper.find('[data-test="budget-internal-demo-exempt"]').exists(),
        ).toBe(false);
    });

    it('avisa quando uma operação da conta de demonstração foi feita como conta de administração', () => {
        const wrapper = mount(AiBudgetPanel, {
            props: {
                capabilities: [],
                budget: {
                    ...empty,
                    internal_demo: {
                        organizations: 1,
                        calls: 0,
                        exempt_calls: 1,
                        consumed_cents: 0,
                        reserved_cents: 0,
                        by_capability: [],
                    },
                },
            },
        });

        expect(
            wrapper.find('[data-test="budget-internal-demo-exempt"]').text(),
        ).toContain('não está nesta linha e conta nas contas de administração');
    });

    it('sem conta de demonstração interna, nenhuma linha a mais', () => {
        const wrapper = mount(AiBudgetPanel, {
            props: { budget: empty, capabilities: [] },
        });

        expect(
            wrapper.find('[data-test="budget-internal-demo"]').exists(),
        ).toBe(false);
        expect(
            wrapper.find('[data-test="budget-internal-demo-note"]').exists(),
        ).toBe(false);
    });
});
