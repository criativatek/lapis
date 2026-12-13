import { enableAutoUnmount, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import AiUsers from './AiUsers.vue';

const get = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { get },
}));

enableAutoUnmount(afterEach);

const totals = {
    requests: 3,
    succeeded: 2,
    failed: 1,
    blocked: 0,
    input_tokens: 1000,
    output_tokens: 500,
    cost: null,
    unpriced: true,
};

function props() {
    return {
        month: '2026-12',
        months: ['2026-12', '2026-11'],
        retention_months: 13,
        rows: [
            {
                ...totals,
                key: '1|1',
                user: 'Ana Martins',
                account: 'Escola Exemplo',
                capabilities: ['IA nos relatórios'],
                last_used_at: '2026-12-10T10:00:00+00:00',
                quota: { tokens: 1500, ceiling: 1500 } as { tokens: number; ceiling: number | null } | null,
            },
        ],
        models: [{ model: 'outro-modelo', requests: 3, input_tokens: 1000, output_tokens: 500, cost: null }],
        totals: { ...totals, users: 1 },
    };
}

describe('Consumo de IA por utilizador', () => {
    it('mostra «—» sem preço e diz que o total o exclui', () => {
        const wrapper = mount(AiUsers, { props: props() });

        expect(wrapper.find('[data-test="total-cost"]').text()).toContain('—');
        expect(wrapper.find('[data-test="total-cost"]').text()).toContain('Exclui o consumo de modelos sem preço.');
        expect(wrapper.find('[data-test="model-row"]').text()).toContain('—');
        expect(wrapper.text()).toContain('Custo estimado');
    });

    it('mostra o consumo face à quota do mês, e esconde a coluna sem ela', () => {
        const wrapper = mount(AiUsers, { props: props() });

        expect(wrapper.find('[data-test="quota"]').text()).toMatch(/1\s?500 \/\s+1\s?500/);
        expect(wrapper.find('[data-test="quota"]').text()).toContain('esgotada');

        const past = props();
        past.rows[0].quota = null;

        expect(mount(AiUsers, { props: past }).find('[data-test="quota"]').exists()).toBe(false);
    });

    it('junta as funcionalidades e o último uso ao nome, sem colunas próprias', () => {
        const wrapper = mount(AiUsers, { props: props() });
        const firstCell = wrapper.find('[data-test="usage-row"] td');

        expect(firstCell.text()).toContain('Ana Martins');
        expect(firstCell.text()).toContain('IA nos relatórios');
        expect(firstCell.text()).toContain('Último uso: ');
        expect(wrapper.find('thead').text()).not.toContain('Funcionalidades');
        expect(wrapper.find('thead').text()).not.toContain('Último uso');
    });

    it('exporta e muda o mês escolhido', async () => {
        const wrapper = mount(AiUsers, { props: props() });

        expect(wrapper.find('[data-test="export"]').attributes('href')).toBe('/admin/ai/users/export?month=2026-12');

        await wrapper.find('[data-test="month"]').setValue('2026-11');

        expect(get).toHaveBeenCalledWith('/admin/ai/users', { month: '2026-11' }, { preserveScroll: true });
    });
});
