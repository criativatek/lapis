import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { PedagogicalProfile } from '@/lib/studentProfile';
import PedagogicalProfileSummary from './PedagogicalProfileSummary.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

function profile(overrides: Partial<PedagogicalProfile> = {}): PedagogicalProfile {
    return {
        student_ulid: 'stu-1',
        exists: true,
        interests: 'Gosta de música.',
        strengths: 'Persistente em tarefas práticas.',
        activities: [
            {
                ulid: 'act-1',
                kind: 'extracurricular',
                kind_label: 'Atividade extraescolar',
                label: 'Futebol no clube',
                weekday: 3,
                weekday_label: 'Quarta-feira',
                starts_at: '17:30',
                ends_at: '19:00',
                note: 'Sai mais cedo às quartas.',
            },
            {
                ulid: 'act-2',
                kind: 'extracurricular',
                kind_label: 'Atividade extraescolar',
                label: 'Escuteiros',
                weekday: null,
                weekday_label: null,
                starts_at: null,
                ends_at: null,
                note: null,
            },
        ],
        changes: {
            interests: { by: 'Docente Fictício', on: '2026-10-14' },
            strengths: { by: 'Professora Fictícia', on: '2026-10-12' },
            activities: { by: 'Docente Fictício', on: '2026-10-14' },
        },
        lock_version: 3,
        edit_href: '/acompanhamento/alunos/stu-1/perfil',
        ...overrides,
    };
}

describe('PedagogicalProfileSummary', () => {
    it('shows each part with who changed it and when, and the activities with their time', () => {
        const wrapper = mount(PedagogicalProfileSummary, { props: { profile: profile() } });

        expect(wrapper.get('[data-testid="pedagogical-interests"]').text()).toContain('Gosta de música.');
        expect(wrapper.get('[data-testid="pedagogical-interests"]').text()).toContain('Atualizado por Docente Fictício a 14/10/2026');
        expect(wrapper.get('[data-testid="pedagogical-strengths"]').text()).toContain('Atualizado por Professora Fictícia a 12/10/2026');

        const activities = wrapper.findAll('[data-testid="pedagogical-activity"]');
        expect(activities).toHaveLength(2);
        expect(activities[0].text()).toContain('Futebol no clube');
        expect(activities[0].text()).toContain('Quarta-feira, 17:30–19:00');
        expect(activities[0].text()).toContain('Sai mais cedo às quartas.');
        expect(activities[1].text()).toBe('Escuteiros');
    });

    it('offers to edit with a 44 px target', () => {
        const link = mount(PedagogicalProfileSummary, { props: { profile: profile() } }).get('[data-testid="edit-pedagogical-profile"]');

        expect(link.attributes('href')).toBe('/acompanhamento/alunos/stu-1/perfil');
        expect(link.classes()).toContain('min-h-11');
        expect(link.text()).toBe('Editar o perfil');
    });

    it('invites to fill an empty profile instead of showing empty fields', () => {
        const wrapper = mount(PedagogicalProfileSummary, {
            props: {
                profile: profile({ exists: false, interests: null, strengths: null, activities: [], changes: { interests: null, strengths: null, activities: null } }),
            },
        });

        expect(wrapper.find('[data-testid="pedagogical-profile-empty"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="pedagogical-interests"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="edit-pedagogical-profile"]').text()).toBe('Preencher o perfil');
    });

    it('is a titled section on the student progress page', () => {
        const wrapper = mount(PedagogicalProfileSummary, { props: { profile: profile(), variant: 'section' } });

        expect(wrapper.get('section').attributes('aria-labelledby')).toBe('pedagogical-profile-heading');
        expect(wrapper.get('h2').text()).toBe('Perfil pedagógico');
    });
});
