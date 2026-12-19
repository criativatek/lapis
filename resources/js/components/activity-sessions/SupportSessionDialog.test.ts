import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import type { SupportSessionItem } from '@/lib/activitySessions';
import SupportSessionDialog from './SupportSessionDialog.vue';

vi.mock('@inertiajs/vue3', () => ({
    router: { post: vi.fn(), put: vi.fn() },
    usePage: () => ({
        props: { auth: { user: { id: 7 } }, impersonating: false },
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
}));

const session = {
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
    participants: [],
    measure_options: [],
    measure_ulids: [],
} as unknown as SupportSessionItem;

describe('SupportSessionDialog', () => {
    it('shows no «Ver no Diário» by default', async () => {
        const wrapper = mount(SupportSessionDialog, {
            props: { open: true, session, reasons: [] },
            attachTo: document.body,
        });
        await nextTick();

        expect(
            document.body.querySelector(
                '[data-testid="support-session-dialog"]',
            ),
        ).not.toBeNull();
        expect(
            document.body.querySelector(
                '[data-testid="support-session-diary-link"]',
            ),
        ).toBeNull();
        wrapper.unmount();
    });

    it('shows «Ver no Diário», pointing at that week, when asked to', async () => {
        const wrapper = mount(SupportSessionDialog, {
            props: { open: true, session, reasons: [], diaryLink: true },
            attachTo: document.body,
        });
        await nextTick();

        const link = document.body.querySelector(
            '[data-testid="support-session-diary-link"]',
        );
        expect(link?.textContent).toContain('Ver no Diário');
        expect(link?.getAttribute('href')).toBe(
            '/acompanhamento/diario?week=2026-10-13',
        );
        wrapper.unmount();
    });
});
