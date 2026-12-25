import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { RequestDetail } from '@/lib/collaborationRequests';
import Request from './Request.vue';

/**
 * A página do pedido serve também os PEDIDOS DIRETOS entre contas pessoais: os mesmos gestos,
 * enviados para o endereço do envelope; o aluno é só a identificação mínima (ou nenhuma), que
 * quem pede pode alterar.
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

describe('collaboration/Request — pedido direto entre contas pessoais', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('shows the minimal identification, the sections, and goes back to where it came from', () => {
        const wrapper = mount(Request, {
            props: { request: detail(), area: { organization: false } },
        });

        expect(wrapper.get('[data-head]').attributes('data-head')).toBe(
            'Pedido de colaboração',
        );
        expect(wrapper.get('[data-testid="request-student"]').text()).toBe(
            'A. B. · 7.º B',
        );
        expect(
            wrapper.find('[data-testid="collaboration-sections"]').exists(),
        ).toBe(true);
        expect(
            wrapper
                .findAll('a')
                .some(
                    (link) =>
                        link.attributes('href') ===
                        'http://lapis.test/colaboracao/pedidos?separador=enviados',
                ),
        ).toBe(true);
        expect(wrapper.find('[data-testid="prepared-text"]').exists()).toBe(
            false,
        );
    });

    it('lets the requester change the identification and sends the gesture to the envelope', async () => {
        const wrapper = mount(Request, {
            props: { request: detail(), area: { organization: false } },
        });

        await wrapper
            .get('[data-testid="action-change_student"]')
            .trigger('click');
        const input = wrapper.get('[data-testid="student-input"]');
        expect((input.element as HTMLInputElement).value).toBe('A. B. · 7.º B');

        await input.setValue('  ');
        await wrapper.get('[data-testid="action-form"]').trigger('submit');

        const form = mocks.forms[0];
        expect(form.post).toHaveBeenCalledWith(
            'http://lapis.test/colaboracao/diretos/dir-1/eventos',
            expect.objectContaining({ preserveScroll: true }),
        );
        expect(
            (form.transformed as Record<string, unknown>).student_label,
        ).toBeNull();
        expect((form.transformed as Record<string, unknown>).action).toBe(
            'change_student',
        );
    });

    it('reads «Sem aluno associado» when the request carries no student', () => {
        const wrapper = mount(Request, {
            props: {
                request: detail({
                    student: {
                        identification: 'Sem aluno associado',
                        href: null,
                    },
                    student_label: null,
                }),
                area: { organization: false },
            },
        });

        expect(wrapper.get('[data-testid="request-student"]').text()).toBe(
            'Sem aluno associado',
        );
    });

    it('an internal request keeps its own endpoint and no sections', async () => {
        const wrapper = mount(Request, {
            props: {
                request: detail({
                    direct: undefined,
                    endpoint: undefined,
                    back_href: undefined,
                    actions: ['follow_up'],
                }),
                area: { organization: false },
            },
        });

        expect(
            wrapper.find('[data-testid="collaboration-sections"]').exists(),
        ).toBe(false);
        await wrapper.get('[data-testid="action-follow_up"]').trigger('click');
        await wrapper.get('textarea').setValue('Nota.');
        await wrapper.get('[data-testid="action-form"]').trigger('submit');
        expect(mocks.forms[0].post).toHaveBeenCalledWith(
            '/colaboracao/pedidos/dir-1/eventos',
            expect.anything(),
        );
    });

    it('shows the minimisation sentence and the report action only on a direct request', async () => {
        const personal = {
            dataNotice: 'Comunique apenas os dados necessários.',
            reportEndpoint: '/colaboracao/diretos/dir-1/denunciar',
        };
        const wrapper = mount(Request, {
            props: { request: detail(), area: { organization: false }, personal },
        });

        expect(
            wrapper
                .get('[data-testid="personal-collaboration-data-notice"]')
                .text(),
        ).toBe('Comunique apenas os dados necessários.');

        await wrapper.get('[data-testid="abuse-report-open"]').trigger('click');
        await wrapper.get('[data-testid="abuse-report-note"]').setValue('Pedidos repetidos.');
        await wrapper.get('[data-testid="abuse-report-form"]').trigger('submit');

        const report = mocks.forms.find((form) => 'note' in form && !('action' in form));
        expect(report?.post).toHaveBeenCalledWith(
            '/colaboracao/diretos/dir-1/denunciar',
            expect.anything(),
        );

        const internal = mount(Request, {
            props: { request: detail({ direct: false }), area: { organization: false } },
        });
        expect(internal.find('[data-testid="abuse-report"]').exists()).toBe(false);
        expect(
            internal.find('[data-testid="personal-collaboration-data-notice"]').exists(),
        ).toBe(false);
    });
});
