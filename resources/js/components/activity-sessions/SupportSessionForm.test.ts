import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { SupportSessionItem } from '@/lib/activitySessions';
import SupportSessionForm from './SupportSessionForm.vue';

const requests = vi.hoisted(
    () =>
        [] as Array<{
            method: string;
            url: string;
            data: Record<string, unknown>;
        }>,
);
const pageState = vi.hoisted(() => ({
    props: { auth: { user: { id: 7 } }, impersonating: false } as Record<string, unknown>,
}));

vi.mock('@inertiajs/vue3', () => ({
    router: {
        post: (url: string, data: Record<string, unknown>, options: { onSuccess?: () => void; onFinish?: () => void }) => {
            requests.push({ method: 'post', url, data });
            options.onSuccess?.();
            options.onFinish?.();
        },
        put: (url: string, data: Record<string, unknown>, options: { onSuccess?: () => void; onFinish?: () => void }) => {
            requests.push({ method: 'put', url, data });
            options.onSuccess?.();
            options.onFinish?.();
        },
    },
    usePage: () => pageState,
}));

const reasons = [
    { value: 'students_absent', label: 'Aluno(s) ausente(s)' },
    { value: 'teacher_absent', label: 'Docente ausente' },
];

function session(overrides: Partial<SupportSessionItem> = {}): SupportSessionItem {
    return {
        key: 'activity-act-1-2026-10-13',
        session_ulid: null,
        activity_ulid: 'act-1',
        title: 'Apoio Tutorial',
        kind: 'student_support',
        kind_label: 'Apoio a alunos',
        occurs_on: '2026-10-13',
        starts_at: '2026-10-13T10:00:00+01:00',
        ends_at: '2026-10-13T10:45:00+01:00',
        start_time: '10:00',
        end_time: '10:45',
        school_class: null,
        status: 'planned',
        presentation: 'planned',
        presentation_label: 'Por realizar',
        summary: null,
        has_summary: false,
        session_number: null,
        numbering_enabled: false,
        registrable: true,
        follows_schedule: true,
        modality: 'group_support',
        modality_label: 'Apoio em grupo',
        location: null,
        scheduled_minutes: 45,
        duration_minutes: 45,
        next_steps: null,
        share_next_steps: false,
        not_held_reason: null,
        not_held_reason_label: null,
        rescheduled_to: null,
        rescheduled_from: null,
        participants: [
            { student: 'stu-1', identification: 'Aluno Um', presence: null, presence_label: null, observation: null, share: false, recorded: false },
            { student: 'stu-2', identification: 'Aluno Dois', presence: null, presence_label: null, observation: null, share: false, recorded: false },
        ],
        measure_options: [{ ulid: 'med-1', label: 'Apoio tutorial — 7.º A' }],
        measure_ulids: [],
        ...overrides,
    };
}

function mountForm(item: SupportSessionItem = session()) {
    return mount(SupportSessionForm, { props: { session: item, reasons }, attachTo: document.body });
}

describe('SupportSessionForm', () => {
    beforeEach(() => {
        requests.length = 0;
        sessionStorage.clear();
        pageState.props.impersonating = false;
    });

    it('registers a held session with everybody present in ONE request and no field', async () => {
        const wrapper = mountForm();

        await wrapper.find('[data-testid="support-all-present"]').trigger('click');

        expect(requests).toHaveLength(1);
        expect(requests[0]).toEqual({
            method: 'post',
            url: '/acompanhamento/diario/sessoes',
            // Só a identificação da sessão e a ação: nenhum campo escrito.
            data: { action: 'done', activity_ulid: 'act-1', occurs_on: '2026-10-13' },
        });
        expect(wrapper.emitted('saved')).toHaveLength(1);
    });

    it('edits an existing session by its ulid, with just the action', async () => {
        const wrapper = mountForm(session({ session_ulid: 'ses-1', key: 'session-ses-1' }));

        await wrapper.find('[data-testid="support-all-present"]').trigger('click');

        expect(requests[0]).toEqual({ method: 'put', url: '/acompanhamento/diario/sessoes/ses-1', data: { action: 'done' } });
    });

    it('costs one tap for an absence and one field for an individual note — nothing else is sent', async () => {
        const wrapper = mountForm();

        await wrapper.find('[data-presence="absent"]').trigger('click');
        const toggles = wrapper.findAll('[data-testid="support-note-toggle"]');
        await toggles[1].trigger('click');
        await wrapper.find('[data-testid="support-observation"]').setValue('Concentrou-se melhor.');
        await wrapper.find('[data-testid="support-share"]').trigger('click');
        await wrapper.find('[data-testid="support-all-present"]').trigger('click');

        expect(requests).toHaveLength(1);
        expect(requests[0].data).toEqual({
            action: 'done',
            activity_ulid: 'act-1',
            occurs_on: '2026-10-13',
            participants: [
                { student: 'stu-1', presence: 'absent' },
                { student: 'stu-2', observation: 'Concentrou-se melhor.', share: true },
            ],
        });
    });

    it('saves a partially held session with the real duration', async () => {
        const wrapper = mountForm();

        await wrapper.find('#support-duration').setValue('25');
        await wrapper.find('[data-testid="support-partial"]').trigger('click');

        expect(requests[0].data).toMatchObject({ action: 'partial', duration_minutes: 25 });
    });

    it('asks for a closed-list reason before «não se realizou», and can reschedule', async () => {
        const wrapper = mountForm();

        expect(wrapper.find('[data-testid="support-not-held-panel"]').exists()).toBe(false);
        await wrapper.find('[data-testid="support-not-held"]').trigger('click');

        const confirm = wrapper.find('[data-testid="support-confirm-not-held"]');
        expect(confirm.attributes('disabled')).toBeDefined();

        await wrapper.find('#support-reason').setValue('teacher_absent');
        await wrapper.find('[data-testid="support-reschedule-toggle"]').trigger('click');
        await wrapper.find('#support-reschedule-date').setValue('2026-10-14');
        await wrapper.find('[data-testid="support-confirm-not-held"]').trigger('click');

        expect(requests[0].data).toMatchObject({
            action: 'not_held',
            not_held_reason: 'teacher_absent',
            reschedule: { date: '2026-10-14', starts_at: '10:00', ends_at: '10:45' },
        });
    });

    it('sends the active measures the teacher picked, never typed text', async () => {
        const wrapper = mountForm();

        await wrapper.find('[data-measure="med-1"]').trigger('click');
        await wrapper.find('[data-testid="support-all-present"]').trigger('click');

        expect(requests[0].data.interventions).toEqual(['med-1']);
    });

    it('keeps what was typed across a reload, and clears it once saved', async () => {
        const first = mountForm();
        await first.find('[data-testid="support-next-steps"]').setValue('Rever a tabuada.');
        await flushPromises();
        first.unmount();

        const second = mountForm();
        expect((second.find('[data-testid="support-next-steps"]').element as HTMLTextAreaElement).value).toBe('Rever a tabuada.');

        await second.find('[data-testid="support-all-present"]').trigger('click');
        expect(sessionStorage.length).toBe(0);
        second.unmount();
    });

    it('never offers to register a non-teaching day, nor in a support session', async () => {
        const wrapper = mountForm(session({ registrable: false }));

        expect(wrapper.find('[data-testid="support-non-teaching"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="support-all-present"]').attributes('disabled')).toBeDefined();
    });

    it('is read-only during a support (impersonation) session', async () => {
        pageState.props.impersonating = true;
        const wrapper = mountForm();

        expect(wrapper.find('[data-testid="support-all-present"]').attributes('disabled')).toBeDefined();
        expect(wrapper.find('[data-testid="support-summary"]').attributes('disabled')).toBeDefined();
    });

    it('keeps every target at least 44 px and the form in a single column (mobile)', () => {
        const wrapper = mountForm();

        for (const selector of ['[data-testid="support-all-present"]', '[data-testid="support-save"]', '[data-testid="support-partial"]']) {
            expect(wrapper.find(selector).classes().join(' ')).toMatch(/min-h-1[12]/);
        }

        for (const button of wrapper.findAll('[data-presence]')) {
            expect(button.classes()).toContain('min-h-11');
            expect(button.classes()).toContain('min-w-11');
        }

        // Sem rolagem horizontal: nada com largura fixa maior que o ecrã de 375 px.
        expect(wrapper.html()).not.toMatch(/min-w-\[(\d{3,})px\]|w-\[(\d{3,})px\]/);
    });

    it('shows the privacy hint on the free-text fields', () => {
        const wrapper = mountForm();

        expect(wrapper.find('[data-testid="sensitive-text-hint"]').text()).toContain('Não escreva diagnósticos nem dados de saúde');
    });
});
