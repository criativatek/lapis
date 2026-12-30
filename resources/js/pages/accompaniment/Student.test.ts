import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Student from './Student.vue';
import type { Props } from './Student.vue';

const page = vi.hoisted(() => ({ props: { impersonating: false } as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({
    usePage: () => page,
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => ({ ...data, errors: {}, processing: false, post: vi.fn() }),
}));

function props(overrides: Partial<Props> = {}): Props {
    return {
        student: { ulid: 'stu-1', identification: 'Aluno Fictício Um', pseudonym: 'ALU-AB12' },
        own: {
            ulid: 'acc-1',
            responsibility_label: 'Apoio direto',
            starts_on: '2026-09-14',
            ends_on: null,
            purpose: 'Apoiar a leitura.',
            shared_note: 'Instruções curtas.',
        },
        classes: [
            { label: '7.º A', subject: 'Português', academic_year: '2026/2027', status_label: 'Inscrito', teachers: ['Professora Fictícia'], evolution_href: null },
            { label: '7.º B', subject: 'Matemática', academic_year: '2026/2027', status_label: 'Inscrito', teachers: [], evolution_href: '/classes/c-2/evolucao/e-2' },
        ],
        measures: [],
        accompaniments: [
            { ulid: 'acc-1', professional: 'Docente Fictício', is_own: true, responsibility_label: 'Apoio direto', starts_on: '2026-09-14', ends_on: null, current: true, shared_note: 'Instruções curtas.' },
            { ulid: 'acc-0', professional: 'Colega Anterior', is_own: false, responsibility_label: 'Tutoria', starts_on: '2025-09-14', ends_on: '2026-06-30', current: false, shared_note: 'Pausas frequentes.' },
        ],
        area: { organization: false },
        ...overrides,
    };
}

describe('accompaniment/Student', () => {
    it('offers «Adicionar a uma turma», but not during a support session', () => {
        const enrollableClasses = [{ ulid: 'c-9', label: '8.º C', subject: 'Inglês', academic_year: '2026/2027', entry_date: '2026-12-30' }];

        expect(mount(Student, { props: props({ enrollableClasses }) }).text()).toContain('Adicionar a uma turma');

        page.props.impersonating = true;

        try {
            expect(mount(Student, { props: props({ enrollableClasses }) }).text()).not.toContain('Adicionar a uma turma');
        } finally {
            page.props.impersonating = false;
        }
    });

    it('never puts the student in the page title', () => {
        const wrapper = mount(Student, { props: props() });

        expect(wrapper.find('[data-head]').attributes('data-head')).toBe('Aluno acompanhado');
        expect(wrapper.find('[data-head]').attributes('data-head')).not.toContain('Fictício');
    });

    it('shows the identification, the own text and the classes with the teachers', () => {
        const text = mount(Student, { props: props() }).text();

        expect(text).toContain('Aluno Fictício Um');
        expect(text).toContain('Apoiar a leitura.');
        expect(text).toContain('Professora Fictícia');
        expect(text).toContain('Português');
    });

    it('links to the Evolução do aluno only of the class the viewer also teaches', () => {
        const wrapper = mount(Student, { props: props() });
        const links = wrapper.findAll('a[href^="/classes/"]');

        expect(links).toHaveLength(1);
        expect(links[0].attributes('href')).toBe('/classes/c-2/evolucao/e-2');
    });

    it('opens the first three sections and leaves the history collapsed, for a narrow screen', () => {
        const wrapper = mount(Student, { props: props() });

        for (const id of ['section-own', 'section-classes', 'section-measures']) {
            expect(wrapper.find(`[data-testid="${id}"]`).attributes('open')).toBeDefined();
        }

        expect(wrapper.find('[data-testid="section-history"]').attributes('open')).toBeUndefined();

        for (const summary of wrapper.findAll('summary')) {
            expect(summary.classes()).toContain('min-h-11');
        }
    });

    it('shows the previous accompaniment and its shared note, but never a purpose of someone else', () => {
        const text = mount(Student, { props: props() }).text();

        expect(text).toContain('Colega Anterior');
        expect(text).toContain('Pausas frequentes.');
        expect(text).not.toContain('FINALIDADE');
    });

    it('says plainly when there are no active measures and renders no placeholder sections', () => {
        const text = mount(Student, { props: props() }).text();

        expect(text).toContain('Não há medidas, estratégias ou adaptações ativas registadas no acompanhamento.');
        expect(text).toContain('Não há medidas ativas registadas nas turmas deste aluno.');

        // Sem marcadores «em breve»: as secções dos apoios e das intervenções existem, e dizem o que não há.
        expect(text).not.toContain('em breve');
        expect(text).toContain('Este aluno não participa em nenhum apoio do horário.');
        expect(text).toContain('Ainda não há sessões registadas com este aluno.');
    });

    it('shows the supports the student takes part in and only the slice of this student in the sessions', () => {
        const wrapper = mount(Student, {
            props: props({
                supports: [{ weekday_label: 'terça-feira', start_time: '10:00', end_time: '10:45', modality_label: 'Apoio em grupo', professional: 'Colega Autora', is_own: false }],
                interventions: [
                    {
                        occurs_on: '2026-10-13',
                        start_time: '10:00',
                        end_time: '10:45',
                        modality_label: 'Apoio em grupo',
                        status_label: 'Realizada',
                        professional: 'Colega Autora',
                        is_own: false,
                        presence: 'present',
                        presence_label: 'Presente',
                        observation: 'Trabalhou com apoio visual.',
                        next_steps: null,
                    },
                ],
            }),
        });

        expect(wrapper.find('[data-testid="section-supports"]').text()).toContain('terça-feira, 10:00–10:45');
        expect(wrapper.find('[data-testid="section-supports"]').text()).toContain('Colega Autora');

        const rows = wrapper.findAll('[data-testid="intervention-row"]');
        expect(rows).toHaveLength(1);
        expect(rows[0].text()).toContain('13/10/2026');
        expect(rows[0].text()).toContain('Presente');
        expect(rows[0].text()).toContain('Trabalhou com apoio visual.');
        expect(rows[0].text()).not.toContain('Próximos passos');
    });

    it('lists the active measures with designation, level and dates', () => {
        const wrapper = mount(Student, {
            props: props({
                classMeasures: [
                    {
                        ulid: 'm-1',
                        anchor: 'class',
                        can_open: false,
                        class_ulid: 'C1',
                        measures: [{ level: 'Medida seletiva', label: 'Apoio tutorial' }],
                        adaptation: null,
                        status: 'in_progress',
                        status_label: 'Em curso',
                        started_on: '2026-09-20',
                        expected_end_on: null,
                        class_label: '7.º A',
                        subject: 'Português',
                        academic_year: '2026/2027',
                    },
                ],
            }),
        });

        expect(wrapper.text()).toContain('Apoio tutorial');
        expect(wrapper.text()).toContain('Medida seletiva');
        expect(wrapper.text()).toContain('desde 20/09/2026');
        // Turma que quem lê não pode abrir: a medida vê-se, a ligação à turma não existe.
        expect(wrapper.find('a[href="/classes/C1"]').exists()).toBe(false);
    });

    it('links a class measure to its class only when the viewer may open it', () => {
        const row = {
            ulid: 'm-2',
            anchor: 'class' as const,
            can_open: true,
            class_ulid: 'C2',
            measures: [{ level: null, label: 'Apoio tutorial' }],
            adaptation: null,
            status: 'in_progress',
            status_label: 'Em curso',
            started_on: '2026-09-20',
            expected_end_on: null,
            class_label: '8.º B',
            subject: 'Matemática',
            academic_year: '2026/2027',
        };
        const wrapper = mount(Student, { props: props({ classMeasures: [row] }) });

        expect(wrapper.find('a[href="/classes/C2"]').exists()).toBe(true);
    });

    it('opens with the individual profile when the server sends it, and not before', () => {
        expect(mount(Student, { props: props() }).find('[data-testid="student-profile"]').exists()).toBe(false);

        const wrapper = mount(Student, {
            props: props({
                profile: {
                    grade_levels_label: '7.º ano',
                    characterisation: { teaches: false, rows: [] },
                    diary: { from: '2026-09-16', to: '2026-10-15', days: 30, registered: 0, done: 0, partial: 0, not_held: 0, present: 0, partial_presence: 0, absent: 0, last_on: null },
                    schedule: { week_starts_on: '2026-10-12', lessons: 0, supports: 0, conflicts: 0, hidden_classes: 0 },
                },
            }),
        });
        const profile = wrapper.get('[data-testid="student-profile"]');

        expect(profile.text()).toContain('Ficha individual');
        expect(profile.text()).toContain('7.º ano');
        // A ficha vem antes do resto, e as secções que ela aponta têm a âncora.
        expect(wrapper.html().indexOf('data-testid="student-profile"')).toBeLessThan(wrapper.html().indexOf('data-testid="section-own"'));
        expect(wrapper.find('#seccao-medidas').exists()).toBe(true);
        expect(wrapper.find('#seccao-intervencoes').exists()).toBe(true);
    });

    it('lists the syntheses of the student with the interval, the author and the state, and offers to prepare one', () => {
        const wrapper = mount(Student, {
            props: props({
                syntheses: [
                    {
                        ulid: 'syn-1',
                        title: 'Síntese de avaliação · 14/09/2026 a 15/10/2026',
                        status: 'finalized',
                        status_label: 'Finalizado',
                        scope_label: '14/09/2026 a 15/10/2026',
                        starts_on: '2026-09-14',
                        ends_on: '2026-10-15',
                        author: 'Colega Fictícia',
                        is_own: false,
                        finalized_at: '2026-10-15T10:00:00+01:00',
                        href: '/acompanhamento/sinteses/syn-1',
                    },
                ],
                synthesisPresets: [{ key: 'last_30_days', label: 'Últimos 30 dias', starts_on: '2026-09-16', ends_on: '2026-10-15' }],
            }),
        });

        const section = wrapper.get('[data-testid="section-syntheses"]');
        const row = section.get('[data-testid="synthesis-row"]');
        expect(row.attributes('href')).toBe('/acompanhamento/sinteses/syn-1');
        expect(row.text()).toContain('14/09/2026 a 15/10/2026');
        expect(row.text()).toContain('Colega Fictícia');
        expect(row.text()).toContain('Finalizado');
        expect(section.find('[data-testid="synthesis-open"]').exists()).toBe(true);
    });

    it('shows no continuity panel when the student has no previous accompaniments', () => {
        const wrapper = mount(Student, { props: props({ continuity: null }) });

        expect(wrapper.find('[data-testid="section-continuity"]').exists()).toBe(false);
    });
});
