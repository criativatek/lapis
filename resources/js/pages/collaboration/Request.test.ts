import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { RequestDetail } from '@/lib/collaborationRequests';
import Request from './Request.vue';
import type { Props } from './Request.vue';

const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[] }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => {
        const form: Record<string, unknown> = reactive({ ...data, errors: {}, processing: false, post: vi.fn(), clearErrors: vi.fn(), reset: vi.fn() });
        form.transform = vi.fn(() => form);
        mocks.forms.push(form);

        return form;
    },
}));

function detail(overrides: Partial<RequestDetail> = {}): RequestDetail {
    return {
        ulid: 'req-1',
        kind: 'observation',
        kind_label: 'Observação',
        status: 'sent',
        status_label: 'Enviado — a aguardar resposta',
        phase: 'request',
        external: false,
        student: { identification: 'Aluna Fictícia', href: null },
        context_label: '8.º B · Português',
        requester: 'Diretora de Turma Fictícia',
        recipient_label: 'Docente Fictício',
        assignee: null,
        purpose: 'Observar a leitura em aula.',
        observations: 'Hesita nas palavras longas.',
        strategies_tried: null,
        due_on: '2026-10-30',
        created_at: '2026-10-15T10:00:00+01:00',
        is_requester: false,
        measure: null,
        completed_with: null,
        events: [{ ulid: 'ev-1', type: 'created', label: 'Pedido criado', actor: 'Diretora de Turma Fictícia', occurred_at: '2026-10-15T10:00:00+01:00', note: null, to_status_label: 'Enviado — a aguardar resposta' }],
        actions: ['accept', 'unavailable', 'propose_alternative'],
        completion_accompaniments: [],
        blocked_reason: null,
        ...overrides,
    };
}

function props(overrides: Partial<RequestDetail> = {}): Props {
    return { request: detail(overrides), area: { organization: false } };
}

describe('collaboration/Request', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('keeps the title generic and shows the content, the phase and the history', () => {
        const wrapper = mount(Request, { props: props() });

        expect(wrapper.get('[data-head]').attributes('data-head')).toBe('Pedido de colaboração');
        expect(wrapper.get('[data-testid="request-phase"]').text()).toBe('Pedido pendente');
        expect(wrapper.get('[data-testid="request-content"]').text()).toContain('Observar a leitura em aula.');
        expect(wrapper.findAll('[data-testid="request-event"]')).toHaveLength(1);
        // No way to the student from the request when the reader did not already have one.
        expect(wrapper.get('[data-testid="request-summary"]').findAll('a').map((link) => link.text())).not.toContain('Aluna Fictícia');
    });

    it('offers only the gestures the server allows, and asks for the reason before marking unavailable', async () => {
        const wrapper = mount(Request, { props: props() });

        expect(wrapper.findAll('[data-testid^="action-"]').map((button) => button.text())).toEqual(['Aceitar', 'Indicar indisponibilidade', 'Propor alternativa']);

        await wrapper.get('[data-testid="action-unavailable"]').trigger('click');
        expect(wrapper.get('#action-note').attributes('required')).toBeDefined();
        expect(wrapper.get('[data-testid="action-form"]').text()).toContain('Motivo');

        await wrapper.get('#action-note').setValue('Sem horário este mês.');
        await wrapper.get('[data-testid="action-form"]').trigger('submit');

        const form = mocks.forms[0];
        expect(form.action).toBe('unavailable');
        expect(form.post).toHaveBeenCalledWith('/colaboracao/pedidos/req-1/eventos', expect.objectContaining({ preserveScroll: true }));
    });

    it('lets whoever completes refer to an accompaniment they hold, never creating one', async () => {
        const wrapper = mount(Request, {
            props: props({ status: 'answered', phase: 'commitment', actions: ['complete'], completion_accompaniments: [{ ulid: 'acc-1', label: 'Apoio direto' }] }),
        });

        await wrapper.get('[data-testid="action-complete"]').trigger('click');

        expect(wrapper.findAll('#action-accompaniment option').map((option) => option.text())).toEqual(['Nenhum', 'Apoio direto']);
        expect(wrapper.text()).toContain('concluir nunca cria um');
    });

    it('shows the prepared text of an external request, to copy or print, and says the app sends nothing', () => {
        const wrapper = mount(Request, {
            props: props({ external: true, status: 'prepared', is_requester: true, recipient_label: 'A professora de apoio', actions: ['mark_sent', 'follow_up', 'withdraw'] }),
        });

        const prepared = wrapper.get('[data-testid="prepared-text"]');
        expect(prepared.text()).toContain('Pedido de colaboração — Observação');
        expect(prepared.text()).toContain('Para: A professora de apoio');
        expect(prepared.text()).toContain('A aplicação não envia este pedido');
        expect(wrapper.find('[data-testid="copy-prepared"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="print-prepared"]').exists()).toBe(true);
        expect(wrapper.findAll('[data-testid^="action-"]').map((button) => button.text())).toEqual(['Marcar como enviado', 'Nota de seguimento', 'Retirar o pedido']);
    });

    it('says why a party can only read', () => {
        const wrapper = mount(Request, { props: props({ actions: [], blocked_reason: 'O contexto deste pedido já não está em vigor.' }) });

        expect(wrapper.get('[data-testid="request-blocked"]').text()).toContain('já não está em vigor');
        expect(wrapper.find('[data-testid="request-actions"]').exists()).toBe(false);
    });

    it('keeps the gestures at least 44 px tall', () => {
        const wrapper = mount(Request, { props: props() });

        for (const button of wrapper.findAll('[data-testid^="action-"]')) {
            expect(button.classes()).toContain('min-h-11');
        }
    });

    it('shows the derived deadline label beside the phase, only when the server sends one', () => {
        expect(mount(Request, { props: props() }).find('[data-testid="request-deadline"]').exists()).toBe(false);

        const wrapper = mount(Request, { props: props({ deadline: { state: 'overdue', days: -2, label: 'Prazo ultrapassado' } }) });

        expect(wrapper.get('[data-testid="request-deadline"]').text()).toBe('Prazo ultrapassado');
    });

    it('asks for the reason before cancelling a commitment', async () => {
        const wrapper = mount(Request, { props: props({ status: 'accepted', phase: 'commitment', actions: ['answer', 'cancel_commitment'] }) });

        expect(wrapper.findAll('[data-testid^="action-"]').map((button) => button.text())).toEqual(['Registar resposta', 'Cancelar o compromisso']);

        await wrapper.get('[data-testid="action-cancel_commitment"]').trigger('click');
        expect(wrapper.get('#action-note').attributes('required')).toBeDefined();
        expect(wrapper.get('[data-testid="action-form"]').text()).toContain('Motivo');

        await wrapper.get('#action-note').setValue('Deixei de ter esse tempo livre.');
        await wrapper.get('[data-testid="action-form"]').trigger('submit');

        expect(mocks.forms[0].action).toBe('cancel_commitment');
    });

    it('changes the due date with a date and no free text, starting from the current one', async () => {
        const wrapper = mount(Request, { props: props({ is_requester: true, today: '2026-10-15', actions: ['follow_up', 'change_due', 'withdraw'] }) });

        await wrapper.get('[data-testid="action-change_due"]').trigger('click');

        const input = wrapper.get('[data-testid="due-input"]');
        expect((input.element as HTMLInputElement).value).toBe('2026-10-30');
        expect(input.attributes('min')).toBe('2026-10-15');
        expect(wrapper.find('#action-note').exists()).toBe(false);
        expect(wrapper.get('[data-testid="action-form"]').text()).toContain('deixe vazio para retirar o prazo');

        await input.setValue('2026-11-05');
        await wrapper.get('[data-testid="action-form"]').trigger('submit');

        const form = mocks.forms[0];
        expect(form.action).toBe('change_due');
        expect(form.due_on).toBe('2026-11-05');
        expect(form.post).toHaveBeenCalledWith('/colaboracao/pedidos/req-1/eventos', expect.objectContaining({ preserveScroll: true }));
    });

    it('shows the assessment element only when the server sends it, with a link only while it can be opened', () => {
        expect(mount(Request, { props: props() }).find('[data-testid="request-instrument"]').exists()).toBe(false);

        const linked = mount(Request, { props: props({ is_requester: true, instrument: { label: 'Teste de leitura · 20/10/2026', href: '/instruments/el-1' } }) });
        expect(linked.get('[data-testid="request-instrument"] a').attributes('href')).toBe('/instruments/el-1');
        expect(linked.get('[data-testid="adaptation-independence"]').text()).toContain('aplicam-se independentemente da resposta');

        const plain = mount(Request, { props: props({ is_requester: true, instrument: { label: 'Teste de leitura · 20/10/2026', href: null } }) });
        expect(plain.get('[data-testid="request-instrument"]').text()).toBe('Teste de leitura · 20/10/2026');
        expect(plain.find('[data-testid="request-instrument"] a').exists()).toBe(false);
    });

    it('says why beside the one gesture left to someone who took the request on and no longer accompanies the student', () => {
        const wrapper = mount(Request, {
            props: props({
                status: 'accepted',
                phase: 'commitment',
                actions: ['cancel_commitment'],
                blocked_reason: 'Já não acompanha este aluno com a responsabilidade pedida: pode consultar o pedido e cancelar o compromisso, mas não responder nem concluir.',
            }),
        });

        expect(wrapper.findAll('[data-testid^="action-"]').map((button) => button.text())).toEqual(['Cancelar o compromisso']);
        expect(wrapper.get('[data-testid="request-blocked"]').text()).toContain('cancelar o compromisso');
    });

    it('shows in the history that an unavailability left the request open to the other holders', () => {
        const wrapper = mount(Request, {
            props: props({
                is_requester: true,
                actions: ['follow_up', 'change_due', 'withdraw'],
                events: [
                    { ulid: 'ev-1', type: 'created', label: 'Pedido criado', actor: 'Docente Fictício', occurred_at: '2026-10-15T10:00:00+01:00', note: null, to_status_label: 'Enviado — a aguardar resposta' },
                    {
                        ulid: 'ev-2',
                        type: 'unavailable',
                        label: 'Indisponibilidade indicada',
                        actor: 'Profissional de Apoio',
                        occurred_at: '2026-10-15T11:00:00+01:00',
                        note: 'Sem horário este mês.',
                        to_status_label: null,
                        detail: 'O pedido continua aberto a quem mais acompanha o aluno com a responsabilidade pedida.',
                    },
                ],
            }),
        });

        const events = wrapper.findAll('[data-testid="request-event"]');
        expect(events[1].text()).toContain('Profissional de Apoio');
        expect(events[1].text()).toContain('Sem horário este mês.');
        expect(events[1].get('[data-testid="request-event-detail"]').text()).toContain('continua aberto');
        expect(events[0].find('[data-testid="request-event-detail"]').exists()).toBe(false);
    });
});
