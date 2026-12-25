import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { StudentGoal } from '@/lib/studentGoals';
import type { StudentProfile } from '@/lib/studentProfile';
import StudentProfileCard from './StudentProfileCard.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

function profile(overrides: Partial<StudentProfile> = {}): StudentProfile {
    return {
        grade_levels_label: '7.º ano',
        characterisation: { teaches: false, rows: [] },
        diary: {
            from: '2026-09-16',
            to: '2026-10-15',
            days: 30,
            registered: 4,
            done: 2,
            partial: 1,
            not_held: 1,
            present: 1,
            partial_presence: 1,
            absent: 1,
            last_on: '2026-10-13',
        },
        schedule: { week_starts_on: '2026-10-12', lessons: 3, supports: 1, conflicts: 0, hidden_classes: 0 },
        ...overrides,
    };
}

function goal(overrides: Partial<StudentGoal> = {}): StudentGoal {
    return {
        ulid: 'goal-1',
        active: true,
        full: true,
        can_write: true,
        area: 'reading',
        area_label: 'Leitura',
        starts_on: '2026-09-20',
        due_on: null,
        overdue: false,
        status: 'in_progress',
        status_label: 'Em curso',
        status_changed_on: null,
        shared: false,
        author: 'Docente Fictício',
        indicator: { type: 'narrative', label: 'Narrativa', unit: null, target: null, target_label: null },
        observations_count: 1,
        description: 'Ler um texto curto em voz alta.',
        strategies: null,
        initial_situation: null,
        expected_outcome: null,
        monitoring_criteria: null,
        responsibles: [],
        responsible_ids: [],
        observations: [
            {
                ulid: 'obs-1',
                observed_on: '2026-10-10',
                value: null,
                value_label: null,
                scale_level: null,
                scale_label: null,
                autonomy_level: 'occasional_support',
                autonomy_label: 'Apoio pontual',
                performance: null,
                performance_label: null,
                note: null,
                author: 'Docente Fictício',
                is_own: true,
                can_remove: true,
                session_on: null,
            },
        ],
        reviews: [],
        ...overrides,
    };
}

function mountCard(overrides: Record<string, unknown> = {}) {
    return mount(StudentProfileCard, {
        props: {
            studentUlid: 'stu-1',
            identification: 'A. F.',
            pseudonym: 'ALU-AB12',
            classes: [
                { label: '7.º A', subject: 'Português', grade_level: '7.º', current: true },
                { label: '6.º A', subject: 'Português', grade_level: '6.º', current: false },
            ],
            measures: [],
            assessmentAdaptations: [],
            goals: [],
            supports: [],
            interventions: [],
            profile: profile(),
            ...overrides,
        },
    });
}

describe('StudentProfileCard', () => {
    it('shows the chosen identification, the grade and only the current classes', () => {
        const text = mountCard().find('[data-testid="profile-classes"]').text();

        expect(mountCard().find('[data-testid="profile-identification"]').text()).toContain('A. F.');
        expect(mountCard().find('[data-testid="profile-identification"]').text()).toContain('ALU-AB12');
        expect(text).toContain('7.º ano');
        expect(text).toContain('7.º A · Português');
        expect(text).not.toContain('6.º A');
    });

    it('explains, without inventing, that the characterisation belongs to the class teachers', () => {
        const text = mountCard().find('[data-testid="profile-characterisation"]').text();

        expect(text).toContain('professores das turmas');
        expect(text).not.toContain('Potencialidades:');
    });

    it('shows strengths and interests only as the server sent them', () => {
        const wrapper = mountCard({
            profile: profile({
                characterisation: {
                    teaches: true,
                    rows: [{ class_label: '7.º A', subject: 'Português', strengths: 'Gosta de desenhar.', interests: null, updated_on: '2026-10-01' }],
                },
            }),
        });
        const text = wrapper.find('[data-testid="profile-characterisation"]').text();

        expect(text).toContain('Potencialidades: Gosta de desenhar.');
        expect(text).not.toContain('Interesses:');
    });

    it('summarises measures, in-class guidance and assessment adaptations with a link to the section', () => {
        const wrapper = mountCard({
            measures: [
                {
                    ulid: 'm-1',
                    anchor: 'accompaniment',
                    measures: [{ level: null, label: 'Apoio tutorial' }],
                    adaptation: null,
                    status: 'in_progress',
                    status_label: 'Em curso',
                    started_on: '2026-09-20',
                    expected_end_on: null,
                    class_label: null,
                    subject: null,
                    academic_year: null,
                    class_guidance: 'Sentar perto do quadro.',
                },
            ],
            assessmentAdaptations: [{ designation: 'Tempo suplementar', scope: '7.º A · Português' }],
        });
        const block = wrapper.find('[data-testid="profile-measures"]');

        expect(block.text()).toContain('1 medida, estratégia ou adaptação ativa');
        expect(block.text()).toContain('1 adaptação à avaliação');
        expect(block.text()).toContain('Em aula: Sentar perto do quadro.');
        expect(block.text()).toContain('Na avaliação: Tempo suplementar');
        expect(block.find('a[href="#seccao-medidas"]').exists()).toBe(true);
    });

    it('lists at most three goals in progress, each with its latest observation, never a score', () => {
        const goals = [1, 2, 3, 4].map((index) => goal({ ulid: `goal-${index}`, description: `Objetivo ${index}` }));
        goals.push(goal({ ulid: 'goal-done', description: 'Já alcançado', status: 'achieved' }));
        const block = mountCard({ goals }).find('[data-testid="profile-goals"]');

        expect(block.findAll('a[href^="/acompanhamento/objetivos/"]')).toHaveLength(3);
        expect(block.text()).toContain('Última observação 10/10/2026 · Apoio pontual');
        expect(block.text()).toContain('e mais 1');
        expect(block.text()).not.toContain('Já alcançado');
        expect(block.text()).not.toMatch(/%|pontuação|média/);
    });

    it('shows who, when and how for each support', () => {
        const text = mountCard({
            supports: [{ weekday_label: 'terça-feira', start_time: '10:00', end_time: '10:45', modality_label: 'Apoio individual', professional: 'Docente Fictício' }],
        })
            .find('[data-testid="profile-supports"]')
            .text();

        expect(text).toContain('terça-feira, 10:00–10:45');
        expect(text).toContain('Apoio individual');
        expect(text).toContain('Docente Fictício');
    });

    it('counts the diary in plain numbers and quotes the two latest observations', () => {
        const block = mountCard({
            interventions: [
                { occurs_on: '2026-10-13', observation: 'Leu sem ajuda.', professional: 'Docente Fictício' },
                { occurs_on: '2026-10-07', observation: null, professional: 'Colega' },
                { occurs_on: '2026-10-06', observation: 'Precisou de pausas.', professional: 'Colega' },
                { occurs_on: '2026-10-01', observation: 'Não deve aparecer.', professional: 'Colega' },
            ],
        }).find('[data-testid="profile-diary"]');

        expect(block.text()).toContain('4 sessões registadas: 2 realizadas, 1 parcialmente realizada e 1 não realizada.');
        expect(block.text()).toContain('presente em 1, presença parcial em 1, ausente em 1');
        expect(block.text()).toContain('Leu sem ajuda.');
        expect(block.text()).toContain('Precisou de pausas.');
        expect(block.text()).not.toContain('Não deve aparecer.');
    });

    it('warns about overlaps and links to the student schedule with a 44 px target', () => {
        const wrapper = mountCard({ profile: profile({ schedule: { week_starts_on: '2026-10-12', lessons: 3, supports: 2, conflicts: 2, hidden_classes: 1 } }) });
        const block = wrapper.find('[data-testid="profile-schedule"]');
        const link = block.find('[data-testid="open-schedule"]');

        expect(block.find('[data-testid="profile-schedule-conflicts"]').text()).toContain('2 sobreposições a rever');
        expect(block.text()).toContain('Sem o horário de 1 turma que já não é atual para o aluno.');
        expect(link.attributes('href')).toBe('/acompanhamento/alunos/stu-1/horario');
        expect(link.classes()).toContain('min-h-11');
    });

    it('counts the external activities of the week next to lessons and supports', () => {
        const block = mountCard({ profile: profile({ schedule: { week_starts_on: '2026-10-12', lessons: 3, supports: 1, external: 2, conflicts: 0, hidden_classes: 0 } }) }).find(
            '[data-testid="profile-schedule"]',
        );

        expect(block.text()).toContain('2 atividades externas');
    });

    it('shows the pedagogical profile next to the characterisation of the classes, with its edit action', () => {
        const wrapper = mountCard({
            pedagogicalProfile: {
                student_ulid: 'stu-1',
                exists: true,
                interests: 'Gosta de música.',
                strengths: null,
                activities: [],
                changes: { interests: { by: 'Docente Fictício', on: '2026-10-14' }, strengths: null, activities: null },
                lock_version: 1,
                edit_href: '/acompanhamento/alunos/stu-1/perfil',
            },
        });
        const block = wrapper.find('[data-testid="profile-pedagogical"]');

        expect(block.text()).toContain('Gosta de música.');
        expect(block.find('[data-testid="edit-pedagogical-profile"]').attributes('href')).toBe('/acompanhamento/alunos/stu-1/perfil');
        expect(wrapper.find('[data-testid="profile-characterisation"]').text()).toContain('caracterização das turmas');
    });

    it('shows no warning when nothing overlaps', () => {
        expect(mountCard().find('[data-testid="profile-schedule-conflicts"]').exists()).toBe(false);
    });

    it('opens a collapsed section before following its anchor', async () => {
        const details = document.createElement('details');
        details.id = 'seccao-intervencoes';
        document.body.appendChild(details);

        await mountCard().find('a[href="#seccao-intervencoes"]').trigger('click');

        expect(details.open).toBe(true);
        details.remove();
    });
});
