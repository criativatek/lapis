import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import type { AttentionData } from '@/lib/dashboard';
import PedagogicalAttention from './PedagogicalAttention.vue';

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        Link: defineComponent({
            props: { href: { type: String, default: '' } },
            setup:
                (props, { slots, attrs }) =>
                () =>
                    h('a', { href: props.href, class: attrs.class, 'data-testid': attrs['data-testid'] }, slots.default?.()),
        }),
    };
});

const mountIt = (attention: AttentionData) => mount(PedagogicalAttention, { props: { attention } });

describe('PedagogicalAttention', () => {
    it('mostra só as linhas com contagem, cada uma com a sua ligação', () => {
        const wrapper = mountIt({
            items: [
                { key: 'requests_awaiting', count: 2, href: '/colaboracao/pedidos' },
                { key: 'commitments', count: 1, href: '/colaboracao/pedidos' },
                { key: 'overdue_sent', count: 3, href: '/colaboracao/pedidos?separador=enviados' },
                { key: 'measures_to_review', count: 1, href: '/acompanhamento' },
            ],
        });

        expect(wrapper.find('h2').text()).toBe('Atenção pedagógica');
        expect(wrapper.findAll('li').map((li) => li.find('span').text())).toEqual([
            '2 pedidos de colaboração à espera da sua resposta',
            '1 compromisso com prazo',
            '3 pedidos enviados com prazo ultrapassado',
            '1 medida de alunos acompanhados a rever',
        ]);
        expect(wrapper.findAll('a').map((link) => link.attributes('href'))).toEqual(['/colaboracao/pedidos', '/colaboracao/pedidos', '/colaboracao/pedidos?separador=enviados', '/acompanhamento']);
        wrapper.findAll('a').forEach((link) => expect(link.classes()).toContain('min-h-11'));
        expect(wrapper.find('[data-testid="attention-empty"]').exists()).toBe(false);
    });

    it('usa o singular e o plural certos', () => {
        const wrapper = mountIt({ items: [{ key: 'requests_awaiting', count: 1, href: '/x' }, { key: 'commitments', count: 4, href: '/x' }] });

        expect(wrapper.text()).toContain('1 pedido de colaboração à espera da sua resposta');
        expect(wrapper.text()).toContain('4 compromissos com prazo');
    });

    it('sem nada, diz-o numa linha', () => {
        const wrapper = mountIt({ items: [] });

        expect(wrapper.find('[data-testid="attention-empty"]').text()).toBe('Sem pedidos nem prazos por tratar.');
        expect(wrapper.findAll('li')).toHaveLength(0);
    });

    it('ignora uma linha com contagem zero e nunca diz o tipo do pedido nem «Outros»', () => {
        const wrapper = mountIt({ items: [{ key: 'commitments', count: 0, href: '/x' }] });

        expect(wrapper.find('[data-testid="attention-empty"]').exists()).toBe(true);
        expect(wrapper.text()).not.toContain('Outros');
    });
});
