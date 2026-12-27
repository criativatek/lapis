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
    by_capability: [],
    by_provider: [],
    by_user: [],
    by_day: [],
    refusals: [],
    pending: [],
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
});
