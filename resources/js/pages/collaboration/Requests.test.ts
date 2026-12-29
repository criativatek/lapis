import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { RequestRow } from '@/lib/collaborationRequests';
import Requests from './Requests.vue';
import type { Props } from './Requests.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

function row(overrides: Partial<RequestRow> = {}): RequestRow {
    return {
        ulid: 'req-1',
        href: '/colaboracao/pedidos/req-1',
        kind_label: 'Observação',
        status: 'sent',
        status_label: 'Enviado — a aguardar resposta',
        phase: 'request',
        student: 'Aluna Fictícia',
        context_label: '8.º B · Português',
        counterpart: 'Diretora de Turma Fictícia',
        due_on: '2026-10-30',
        created_on: '2026-10-15',
        external: false,
        awaiting_me: true,
        ...overrides,
    };
}

function props(overrides: Partial<Props> = {}): Props {
    return { tab: 'received', personal: false, requests: [row()], awaiting: 1, canCreate: true, area: { organization: false }, ...overrides };
}

describe('collaboration/Requests', () => {
    it('keeps the title generic, marks the «Pedidos» tab of the area when the organization has it, and says it is not the legal procedure', () => {
        const wrapper = mount(Requests, { props: props({ area: { organization: false, accompaniment: true } }) });

        expect(wrapper.get('[data-head]').attributes('data-head')).toBe('Colaboração');
        expect(wrapper.get('[data-testid="accompaniment-tabs"] [aria-current="page"]').text()).toBe('Pedidos');
        expect(wrapper.get('[data-testid="collaboration-request-notice"]').text()).toContain('Não é o procedimento de identificação');
    });

    it('filters only the current list and restores its order', async () => {
        const wrapper = mount(Requests, { props: props({ requests: [row({ awaiting_me: true }), row({ ulid: 'req-2', awaiting_me: false })] }) });
        const toggle = wrapper.get('[data-testid="pending-only"]');
        expect(toggle.text()).toBe('Só os que esperam uma ação sua (1)');
        expect(toggle.attributes('aria-pressed')).toBe('false');
        await toggle.trigger('click');
        expect(wrapper.findAll('[data-testid="request-phase"]')).toHaveLength(1);
        // Ligado, o botão mostra-o: aria-pressed e a variante cheia.
        expect(wrapper.get('[data-testid="pending-only"]').attributes('aria-pressed')).toBe('true');
        expect(wrapper.get('[data-testid="pending-only"]').attributes('data-variant')).toBe('default');
        await toggle.trigger('click');
        expect(wrapper.findAll('[data-testid="request-phase"]')).toHaveLength(2);
        expect(wrapper.get('[data-testid="pending-only"]').attributes('data-variant')).toBe('outline');
    });

    it('shows the phase of each request so a request, a commitment and a completed intervention never look alike', () => {
        const wrapper = mount(Requests, {
            props: props({
                requests: [
                    row(),
                    row({ ulid: 'req-2', phase: 'commitment', status_label: 'Aceite — compromisso assumido', awaiting_me: false }),
                    row({ ulid: 'req-3', phase: 'completed', status_label: 'Concluído — intervenção concretizada', awaiting_me: false }),
                ],
            }),
        });

        expect(wrapper.findAll('[data-testid="request-phase"]').map((badge) => badge.text())).toEqual([
            'Pedido pendente',
            'Compromisso assumido',
            'Intervenção concretizada',
        ]);
        expect(wrapper.text()).toContain('Espera uma ação sua');
        expect(wrapper.get('[data-testid="awaiting-count"]').text()).toBe('1 pedido espera uma ação sua.');
    });

    it('offers received and sent in an institution, and only the own list in a personal account', () => {
        const school = mount(Requests, { props: props() });
        expect(school.findAll('[data-testid="request-tabs"] a').map((link) => link.text())).toEqual(['Recebidos', 'Enviados']);

        const personal = mount(Requests, { props: props({ personal: true, tab: 'sent', awaiting: 0, requests: [row({ external: true, awaiting_me: false })] }) });
        expect(personal.find('[data-testid="request-tabs"]').exists()).toBe(false);
        expect(personal.find('[data-testid="awaiting-count"]').exists()).toBe(false);
        expect(personal.text()).toContain('Para Diretora de Turma Fictícia');
    });

    it('keeps every target at least 44 px tall', () => {
        const wrapper = mount(Requests, { props: props() });

        for (const target of [...wrapper.findAll('[data-testid="request-row"]'), ...wrapper.findAll('[data-testid="request-tabs"] a')]) {
            expect(target.classes()).toContain('min-h-11');
        }
    });

    it('explains how to start when there is nothing', () => {
        const wrapper = mount(Requests, { props: props({ requests: [], awaiting: 0, tab: 'sent' }) });

        expect(wrapper.text()).toContain('Sem pedidos');
    });

    it('labels a deadline that is near or past, and nothing on the other rows', () => {
        const wrapper = mount(Requests, {
            props: props({
                requests: [
                    row({ deadline: { state: 'overdue', days: -1, label: 'Prazo ultrapassado' } }),
                    row({ ulid: 'req-2', deadline: { state: 'soon', days: 3, label: 'Prazo em 3 dias' } }),
                    row({ ulid: 'req-3', deadline: null }),
                ],
            }),
        });

        expect(wrapper.findAll('[data-testid="request-deadline"]').map((label) => label.text())).toEqual(['Prazo ultrapassado', 'Prazo em 3 dias']);
    });

    it('marks a request the reader already declined, which no longer waits for them', () => {
        const wrapper = mount(Requests, {
            props: props({
                awaiting: 0,
                requests: [row({ awaiting_me: false, declined_by_me: true }), row({ ulid: 'req-2', awaiting_me: true, declined_by_me: false })],
            }),
        });

        const rows = wrapper.findAll('[data-testid="request-row"]');
        expect(rows[0].get('[data-testid="request-declined"]').text()).toContain('Indicou indisponibilidade');
        expect(rows[0].text()).not.toContain('Espera uma ação sua');
        expect(rows[1].find('[data-testid="request-declined"]').exists()).toBe(false);
    });

    it('stands on its own, without the tabs of the special education area, when the organization does not have it', () => {
        const wrapper = mount(Requests, { props: props({ area: { organization: false, accompaniment: false } }) });

        expect(wrapper.find('[data-testid="accompaniment-tabs"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="request-tabs"]').findAll('a').map((link) => link.attributes('href'))).toEqual(['/colaboracao/pedidos', '/colaboracao/pedidos?separador=enviados']);
        expect(wrapper.get('[data-testid="new-request"]').attributes('href')).toBe('/colaboracao/pedidos/novo');
    });

    it('hides «Novo pedido» and says why when the plan receives and answers but does not initiate', () => {
        const wrapper = mount(Requests, { props: props({ tab: 'sent', requests: [], awaiting: 0, canCreate: false }) });

        expect(wrapper.find('[data-testid="new-request"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('não iniciar pedidos a outros profissionais');
    });
    it('with the direct collaboration on, a personal account gets the sections, received and sent, and the colleague request only with the plan that allows it', () => {
        const pro = mount(Requests, { props: props({ personal: true, direct: { canInitiate: true }, requests: [row({ direct: true, context_label: 'Entre contas pessoais', student: 'Sem aluno associado' })] }) });
        expect(pro.find('[data-testid="collaboration-sections"]').exists()).toBe(true);
        expect(pro.findAll('[data-testid="request-tabs"] a').map((link) => link.text())).toEqual(['Recebidos', 'Enviados']);
        expect(pro.get('[data-testid="new-direct-request"]').attributes('href')).toBe('/colaboracao/diretos/novo');
        // 0.260.0: o formulário a partir de um aluno oferece o colega e o destinatário externo.
        expect(pro.get('[data-testid="new-request"]').text()).toBe('Pedido sobre um aluno');
        expect(pro.text()).toContain('Sem aluno associado');

        const base = mount(Requests, { props: props({ personal: true, direct: { canInitiate: false } }) });
        expect(base.find('[data-testid="new-direct-request"]').exists()).toBe(false);
        expect(base.get('[data-testid="new-request"]').text()).toBe('Preparar pedido externo');

        const off = mount(Requests, { props: props({ personal: true, tab: 'sent' }) });
        expect(off.find('[data-testid="collaboration-sections"]').exists()).toBe(false);
        expect(off.find('[data-testid="new-direct-request"]').exists()).toBe(false);
    });
});
