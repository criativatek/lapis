import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { RequestDetail } from '@/lib/collaborationRequests';
import Request from './Request.vue';

/**
 * O PEDIDO DIRETO NOS CONTEXTOS DE ORIGEM (0.260.0): quem pediu lê a que aluno, medida e elemento
 * o ligou na sua conta; quem recebe nunca recebe essa ligação. O momento e o aviso de horário
 * aparecem como nos pedidos internos.
 */
const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[] }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => {
        const form: Record<string, unknown> = reactive({
            ...data,
            errors: {},
            processing: false,
            post: vi.fn(),
            clearErrors: vi.fn(),
            reset: vi.fn(),
        });
        form.transform = vi.fn(
            (
                callback: (
                    value: Record<string, unknown>,
                ) => Record<string, unknown>,
            ) => {
                form.transformed = callback({ ...form });

                return form;
            },
        );
        mocks.forms.push(form);

        return form;
    },
}));

function detail(overrides: Partial<RequestDetail> = {}): RequestDetail {
    return {
        ulid: 'dir-1',
        kind: 'consultation',
        kind_label: 'Consultoria',
        status: 'sent',
        status_label: 'Enviado — a aguardar resposta',
        phase: 'request',
        external: false,
        direct: true,
        endpoint: 'http://lapis.test/colaboracao/diretos/dir-1/eventos',
        back_href: 'http://lapis.test/colaboracao/pedidos?separador=enviados',
        student: { identification: 'A. B. · 7.º B', href: null },
        student_label: 'A. B. · 7.º B',
        context_label: 'Entre contas pessoais',
        requester: 'Docente Fictício',
        recipient_label: 'Colega Fictícia',
        assignee: null,
        purpose: 'Pedir ideias para a leitura.',
        observations: null,
        strategies_tried: null,
        due_on: null,
        created_at: '2026-10-15T10:00:00+01:00',
        is_requester: true,
        measure: null,
        completed_with: null,
        events: [
            {
                ulid: 'ev-1',
                type: 'created',
                label: 'Pedido criado',
                actor: 'Docente Fictício',
                occurred_at: '2026-10-15T10:00:00+01:00',
                note: null,
                to_status_label: null,
            },
        ],
        actions: ['follow_up', 'change_due', 'change_student', 'withdraw'],
        completion_accompaniments: [],
        blocked_reason: null,
        ...overrides,
    };
}

describe('collaboration/Request — pedido direto ligado ao contexto de origem', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('shows the requester where the request started, with a link to the element', () => {
        const wrapper = mount(Request, {
            props: {
                request: detail({
                    origin: { student: 'Ana Beatriz Fictícia', measure: null, instrument: { label: 'Teste fictício · 20/10/2026', href: '/instruments/el-1' } },
                }),
                area: { organization: false },
            },
        });

        const origin = wrapper.get('[data-testid="request-origin"]');
        expect(origin.text()).toContain('Ana Beatriz Fictícia');
        expect(origin.text()).toContain('Esta ligação só fica visível para si');
        expect(origin.get('a').attributes('href')).toBe('/instruments/el-1');
    });

    it('shows nothing of the origin without it (the recipient never receives it)', () => {
        const wrapper = mount(Request, {
            props: { request: detail({ is_requester: false, origin: null, requester: 'Professora Fictícia', recipient_label: 'Docente Fictício' }), area: { organization: false } },
        });

        expect(wrapper.find('[data-testid="request-origin"]').exists()).toBe(false);
    });

    it('shows the moment and, to the recipient, the schedule notice', () => {
        const wrapper = mount(Request, {
            props: {
                request: detail({
                    is_requester: false,
                    origin: null,
                    moment: { on: '2026-10-20', starts_at: '10:00', ends_at: '11:00', label: '20/10/2026, 10:00–11:00' },
                    schedule_notice: { hours: true, items: [{ kind: 'lesson', label: 'Aula 9.º C', starts_at: '10:00', ends_at: '10:50' }] },
                }),
                area: { organization: false },
            },
        });

        expect(wrapper.get('[data-testid="request-moment"]').text()).toBe('20/10/2026, 10:00–11:00');
        expect(wrapper.get('[data-testid="request-schedule-notice"]').text()).toContain('Aula 9.º C');
    });
});
