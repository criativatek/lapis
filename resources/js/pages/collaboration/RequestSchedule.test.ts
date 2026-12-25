import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { RequestDetail } from '@/lib/collaborationRequests';
import { scheduleNoticeText } from '@/lib/collaborationRequests';
import Request from './Request.vue';
import RequestForm from './RequestForm.vue';
import type { Props as FormProps } from './RequestForm.vue';

/**
 * Horário, calendário e concretização dos pedidos (E14-3, E14-5): o momento, o aviso do
 * horário de quem recebe (só para ele), a alteração do momento e a concretização ao concluir.
 */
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
        form.transform = vi.fn((callback: (value: Record<string, unknown>) => Record<string, unknown>) => {
            const current = Object.fromEntries(Object.keys(data).map((key) => [key, form[key]]));
            form.transformed = callback(current);

            return form;
        });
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
        requester: 'Professora Que Pede',
        recipient_label: 'Docente Fictício',
        assignee: null,
        purpose: 'Observar a leitura em aula.',
        observations: null,
        strategies_tried: null,
        due_on: null,
        today: '2026-10-15',
        created_at: '2026-10-15T10:00:00+01:00',
        is_requester: false,
        measure: null,
        completed_with: null,
        moment: { on: '2026-10-20', starts_at: '10:00', ends_at: '11:00', label: '20/10/2026, 10:00–11:00' },
        schedule_notice: null,
        events: [],
        actions: ['accept', 'unavailable', 'propose_alternative'],
        completion_accompaniments: [],
        blocked_reason: null,
        ...overrides,
    };
}

function mountRequest(overrides: Partial<RequestDetail> = {}) {
    return mount(Request, { props: { request: detail(overrides), area: { organization: false } } });
}

describe('collaboration/Request — momento, horário e concretização', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('shows the moment to both parties', () => {
        expect(mountRequest().get('[data-testid="request-moment"]').text()).toBe('20/10/2026, 10:00–11:00');
        expect(mountRequest({ is_requester: true }).get('[data-testid="request-moment"]').text()).toBe('20/10/2026, 10:00–11:00');
        expect(mountRequest({ moment: null }).find('[data-testid="request-moment"]').exists()).toBe(false);
    });

    it('warns whoever receives about their own lesson at that time, without blocking the answer', () => {
        const wrapper = mountRequest({
            schedule_notice: { hours: true, items: [{ kind: 'lesson', label: 'Aula 9.º C', starts_at: '10:00', ends_at: '10:50' }] },
        });

        const notice = wrapper.get('[data-testid="request-schedule-notice"]');
        expect(notice.text()).toContain('A essa hora tem: Aula 9.º C (10:00–10:50).');
        expect(notice.text()).toContain('Este aviso, tirado do seu horário, só fica visível para si');
        expect(wrapper.get('[data-testid="action-accept"]').attributes('disabled')).toBeUndefined();
    });

    it('never shows a schedule notice when the server sends none (the requester)', () => {
        expect(mountRequest({ is_requester: true, schedule_notice: null }).find('[data-testid="request-schedule-notice"]').exists()).toBe(false);
    });

    it('says plainly when there is nothing at that time, or on that day', () => {
        expect(scheduleNoticeText({ hours: true, items: [] })).toBe('Não tem aulas nem outras atividades no seu horário a essa hora.');
        expect(scheduleNoticeText({ hours: false, items: [] })).toBe('Não tem aulas nem outras atividades no seu horário nesse dia.');
        expect(scheduleNoticeText({ hours: false, items: [{ kind: 'activity', label: 'Apoio a alunos', starts_at: '14:00', ends_at: '14:45' }] })).toBe(
            'Nesse dia tem: Apoio a alunos (14:00–14:45).',
        );
    });

    it('changes the moment with a day and hours, starting from the current one, and no free text', async () => {
        const wrapper = mountRequest({ is_requester: true, actions: ['follow_up', 'change_due', 'change_moment', 'withdraw'] });

        await wrapper.get('[data-testid="action-change_moment"]').trigger('click');

        expect((wrapper.get('[data-testid="moment-on"]').element as HTMLInputElement).value).toBe('2026-10-20');
        expect(wrapper.get('[data-testid="moment-on"]').attributes('min')).toBe('2026-10-15');
        expect((wrapper.get('[data-testid="moment-starts"]').element as HTMLInputElement).value).toBe('10:00');
        expect(wrapper.find('#action-note').exists()).toBe(false);

        await wrapper.get('[data-testid="moment-on"]').setValue('2026-10-22');
        await wrapper.get('[data-testid="moment-starts"]').setValue('');
        await wrapper.get('[data-testid="moment-ends"]').setValue('');
        await wrapper.get('[data-testid="action-form"]').trigger('submit');

        const form = mocks.forms[0];
        expect(form.action).toBe('change_moment');
        expect(form.transformed).toMatchObject({ moment_on: '2026-10-22', moment_starts_at: null, moment_ends_at: null });
    });

    it('removing the day removes the moment', async () => {
        const wrapper = mountRequest({ is_requester: true, actions: ['change_moment'] });

        await wrapper.get('[data-testid="action-change_moment"]').trigger('click');
        await wrapper.get('[data-testid="moment-on"]').setValue('');
        await wrapper.get('[data-testid="action-form"]').trigger('submit');

        expect(mocks.forms[0].transformed).toMatchObject({ moment_on: null, moment_starts_at: null, moment_ends_at: null });
    });

    it('concludes with the date of the intervention and an own support session, which proposes its day', async () => {
        const wrapper = mountRequest({
            status: 'answered',
            phase: 'commitment',
            actions: ['complete'],
            completion_sessions: [{ ulid: 'ses-1', label: 'Apoio a alunos · 14/10/2026, 10:00–10:45', occurs_on: '2026-10-14' }],
        });

        await wrapper.get('[data-testid="action-complete"]').trigger('click');

        expect(wrapper.get('#action-completed-on').attributes('max')).toBe('2026-10-15');
        await wrapper.get('#action-session').setValue('ses-1');
        expect((wrapper.get('#action-completed-on').element as HTMLInputElement).value).toBe('2026-10-14');

        await wrapper.get('[data-testid="action-form"]').trigger('submit');
        expect(mocks.forms[0].transformed).toMatchObject({ action: 'complete', session: 'ses-1', completed_on: '2026-10-14' });
    });

    it('offers no session to whoever has none to refer, but still the date', async () => {
        const wrapper = mountRequest({ status: 'sent', external: true, is_requester: true, actions: ['mark_completed'] });

        await wrapper.get('[data-testid="action-mark_completed"]').trigger('click');

        expect(wrapper.find('[data-testid="completion-date"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="completion-session"]').exists()).toBe(false);
    });

    it('tells the requester it was concretised in a support session, without opening it', () => {
        const wrapper = mountRequest({ is_requester: true, status: 'completed', phase: 'completed', actions: [], completed_on: '2026-10-14', completed_session: { label: null } });

        expect(wrapper.get('[data-testid="request-completed-on"]').text()).toBe('14/10/2026');
        expect(wrapper.get('[data-testid="request-completed-session"]').text()).toBe('Concretizado numa sessão de apoio');
        expect(wrapper.get('[data-testid="request-completed-session"]').find('a').exists()).toBe(false);
    });
});

function formProps(overrides: Partial<FormProps> = {}): FormProps {
    return {
        student: { ulid: 'stu-1', identification: 'Aluna Fictícia' },
        personal: false,
        contexts: [{ value: 'class:cls-1', label: 'Turma 8.º B · Português' }],
        defaults: { context: 'class:cls-1', kind: 'observation_monitoring', purpose: 'Finalidade.', intervention_ulid: null },
        kinds: [{ value: 'observation_monitoring', label: 'Observação e monitorização', note: 'Nota.' }],
        responsibilities: [],
        holders: [],
        members: [{ id: 7, name: 'Professora de Educação Especial' }],
        today: '2026-10-15',
        area: { organization: false },
        ...overrides,
    };
}

describe('collaboration/RequestForm — o momento', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('offers an optional moment and sends nothing when left empty', async () => {
        const wrapper = mount(RequestForm, { props: formProps() });

        expect(wrapper.get('[data-testid="request-moment-on"]').attributes('min')).toBe('2026-10-15');
        expect(wrapper.get('[data-testid="request-moment"]').text()).toContain('O horário de quem recebe não é mostrado');

        await wrapper.get('[data-testid="request-form"]').trigger('submit');
        expect(mocks.forms[0].transformed).toMatchObject({ moment_on: null, moment_starts_at: null, moment_ends_at: null });
    });

    it('starts from the moment the server proposes from an assessment element, and opens the details', async () => {
        const wrapper = mount(RequestForm, {
            props: formProps({
                defaults: { context: 'class:cls-1', kind: 'assessment_adaptations', purpose: 'Finalidade.', intervention_ulid: null, moment_on: '2026-10-20', moment_starts_at: '11:00', moment_ends_at: '11:50' },
            }),
        });

        expect((wrapper.get('[data-testid="request-moment-on"]').element as HTMLInputElement).value).toBe('2026-10-20');
        expect((wrapper.get('[data-testid="request-moment-starts"]').element as HTMLInputElement).value).toBe('11:00');
        expect(wrapper.get('details').attributes('open')).toBeDefined();

        await wrapper.get('[data-testid="request-form"]').trigger('submit');
        expect(mocks.forms[0].transformed).toMatchObject({ moment_on: '2026-10-20', moment_starts_at: '11:00', moment_ends_at: '11:50' });
    });
});
