import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Grid from './Grid.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { on: () => () => {}, post: vi.fn(), put: vi.fn() },
    useForm: () => ({ reason: '', errors: {}, processing: false, reset: vi.fn(), clearErrors: vi.fn(), post: vi.fn() }),
    usePage: () => ({ props: { auth: { user: { id: 17 }, organization: { ulid: 'organization-a' } } } }),
}));

const items = [
    { id: 100, group_index: 0, code: 'Item 1', label: 'Item 1', points_possible: 10, is_bonus: false, domains: [] },
];

const student = (id: number, name: string, extra: Record<string, unknown> = {}) => ({
    enrollment_id: id,
    name,
    photo_url: null,
    class_number: id,
    enrolled_on: '2026-01-01',
    is_late_entry: false,
    joined_after_instrument: false,
    ...extra,
});

function build(students?: ReturnType<typeof student>[], extra: Record<string, unknown> = {}, instrumentExtra: Record<string, unknown> = {}) {
    return mount(Grid, {
        props: {
            instrument: {
                ulid: 'i', title: 'Ficha', applied_on: '2026-10-20', status_label: 'Em correção', is_completed: false, can_complete: false,
                pending_count: 0, applicable_count: 1, completed_count: 0, completed_at: null, pending_students: [], status: 'applied',
                cancellation_reason: null, total_points: 10, class_label: '7.º A', class_ulid: 'c', period: '1.º Semestre',
                ...instrumentExtra,
            },
            ...extra,
            can_edit: true,
            groups: [{ ulid: 'g0', label: 'GRUPO I' }],
            items,
            students: students ?? [
                student(1, 'Aluno Ativo', { accepts_scores: true, status_label: null }),
                student(2, 'Aluno Saído', {
                    accepts_scores: false,
                    status_label: 'Mudou de turma',
                    score_lock_reason: 'Sem data de saída registada: indique-a na página da turma, ou dê uma autorização excecional, para lançar avaliações a este aluno.',
                }),
            ],
            scores: [
                { enrollment_id: 2, instrument_item_id: 100, result_state: 'assessed', points_earned: 7, state_reason: null, lock_version: 1 },
            ],
            states: [
                { value: 'pending', label: 'Por avaliar', carries_value: false, resolves: false },
                { value: 'assessed', label: 'Classificado', carries_value: true, resolves: true },
            ],
            scaleBands: [],
            official: { status: 'provisional', label: 'Desempenho por domínio', threshold: null, domains: [], students: {} },
        },
    });
}

describe('instruments/Grid — aluno que já não frequenta (E09)', () => {
    it('marks the row, keeps the value visible and makes the inputs read-only', () => {
        const wrapper = build();
        const inputs = wrapper.findAll<HTMLInputElement>('input[data-cell]');

        expect(wrapper.findAll('[data-testid="no-longer-attending"]')).toHaveLength(1);
        // A9: «Saiu da turma» (não se confunde com «não frequentava a disciplina»), e o selo também na impressão.
        expect(wrapper.get('[data-testid="no-longer-attending"]').text()).toBe('Saiu da turma');
        expect(wrapper.get('[data-testid="no-longer-attending-print"]').text()).toBe('Saiu da turma');
        expect(wrapper.get('[data-testid="no-longer-attending-print"]').classes()).toContain('print:inline');
        expect(wrapper.get('[data-testid="no-longer-attending"]').attributes('title')).toContain('Sem data de saída registada');

        const [active, former] = inputs;
        expect(active.element.disabled).toBe(false);
        expect(former.element.disabled).toBe(true);
        expect(former.element.readOnly).toBe(true);
        expect(former.element.value).not.toBe('');
    });

    it('does not offer the whole-row state selector for that row', () => {
        const wrapper = build();

        // Only one question: the row selector only exists with several. Guard
        // the two cell selects instead — the former student's is disabled.
        const stateSelects = wrapper.findAll<HTMLSelectElement>('select');
        expect(stateSelects.some((select) => select.element.disabled)).toBe(true);
    });

    it('says in the tooltip which case applies: no exit date, or applied after the exit', () => {
        const noDate = build();
        expect(noDate.get('[data-testid="no-longer-attending"]').attributes('title')).toBe(
            'Sem data de saída registada: indique-a na página da turma, ou dê uma autorização excecional, para lançar avaliações a este aluno.',
        );

        const after = build([
            student(2, 'Aluno Saído', {
                accepts_scores: false,
                status_label: 'Saiu',
                score_lock_reason: 'Este elemento foi aplicado depois da saída do aluno (02/11/2026): exige uma autorização excecional.',
                left_on_label: '02/11/2026',
            }),
        ]);
        expect(after.get('[data-testid="no-longer-attending"]').attributes('title')).toContain('aplicado depois da saída do aluno (02/11/2026)');
        // A locked row never shows the editable-former badge.
        expect(after.find('[data-testid="left-on-badge"]').exists()).toBe(false);
    });

    it('keeps the row of a former student editable when the instrument predates the exit, with a discreet «Saiu a» badge', () => {
        const wrapper = build([
            student(2, 'Aluno Saído', {
                accepts_scores: true,
                score_lock_reason: null,
                status_label: 'Saiu',
                left_on_label: '20/11/2026',
            }),
        ]);

        expect(wrapper.find('[data-testid="no-longer-attending"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="left-on-badge"]').text()).toBe('Saiu a 20/11/2026');

        const [input] = wrapper.findAll<HTMLInputElement>('input[data-cell]');
        expect(input.element.disabled).toBe(false);
        expect(input.element.readOnly).toBe(false);
    });

    it('shows no badge for a student who attends', () => {
        const wrapper = build([student(1, 'Aluno Ativo', { accepts_scores: true, status_label: null, left_on_label: null })]);

        expect(wrapper.find('[data-testid="left-on-badge"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="no-longer-attending"]').exists()).toBe(false);
    });

    it('does not owe a decision for a locked former student, but still does for one whose row is editable', () => {
        const locked = build([
            student(3, 'Aluno Saído', { accepts_scores: false, status_label: 'Saiu', score_lock_reason: 'x' }),
        ]);
        expect(locked.find('span[title^="Ainda sem classificação"]').exists()).toBe(false);

        const editable = build([
            student(3, 'Aluno Saído', { accepts_scores: true, status_label: 'Saiu', left_on_label: '20/11/2026' }),
        ]);
        expect(editable.find('span[title^="Ainda sem classificação"]').exists()).toBe(true);
    });
    it('shows the lock reason as visible text, opened by touch or keyboard, not only in the title', async () => {
        const wrapper = build();
        const badge = wrapper.get('button[data-testid="no-longer-attending"]');

        expect(wrapper.find('[data-testid="no-longer-attending-reason"]').exists()).toBe(false);
        expect(badge.attributes('aria-expanded')).toBe('false');

        await badge.trigger('click');

        const reason = wrapper.get('[data-testid="no-longer-attending-reason"]');
        expect(reason.text()).toContain('Sem data de saída registada');
        expect(badge.attributes('aria-expanded')).toBe('true');
        expect(badge.attributes('aria-controls')).toBe(reason.attributes('id'));

        await badge.trigger('click');
        expect(wrapper.find('[data-testid="no-longer-attending-reason"]').exists()).toBe(false);
    });

    describe('every student locked', () => {
        const allLocked = () => [
            student(1, 'Aluno A', { accepts_scores: false, status_label: 'Saiu', score_lock_reason: 'x' }),
            student(2, 'Aluno B', { accepts_scores: false, status_label: 'Saiu', score_lock_reason: 'x' }),
        ];
        const zero = { applicable_count: 0 };

        it('says all students left and scores are blocked, with the way out for whoever can grant', () => {
            const wrapper = build(allLocked(), { enrollmentExceptions: { can_grant: true, granted_by_owner: false, url: '/classes/c' } }, zero);
            const text = wrapper.text();

            expect(text).toContain('Todos os alunos deste elemento de avaliação já saíram da turma, por isso as pontuações estão bloqueadas');
            expect(text).not.toContain('nenhum aluno da turma estava inscrito');
            expect(wrapper.get('[data-testid="all-locked-path"]').text()).toContain('Indique a data de saída');
            expect(wrapper.get('[data-testid="all-locked-link"]').attributes('href')).toBe('/classes/c');
        });

        it('tells a member of an institution that the head of the organization grants it', () => {
            const wrapper = build(allLocked(), { enrollmentExceptions: { can_grant: false, granted_by_owner: true, url: '/classes/c' } }, zero);

            expect(wrapper.get('[data-testid="all-locked-path"]').text()).toContain('responsável da organização');
            expect(wrapper.find('[data-testid="all-locked-link"]').exists()).toBe(false);
        });

        it('keeps the old sentence when nobody was enrolled by the applied date', () => {
            const wrapper = build([student(1, 'Aluno A', { accepts_scores: true, joined_after_instrument: true })], {}, zero);

            expect(wrapper.text()).toContain('nenhum aluno da turma estava inscrito nessa data');
            expect(wrapper.find('[data-testid="all-locked-path"]').exists()).toBe(false);
        });

        it('keeps the old sentence when the element predates every enrollment, former students included', () => {
            const wrapper = build(
                [
                    student(1, 'Aluno A', { accepts_scores: true, joined_after_instrument: true }),
                    student(2, 'Aluno B', { accepts_scores: false, status_label: 'Saiu', score_lock_reason: 'x', joined_after_instrument: true }),
                ],
                { enrollmentExceptions: { can_grant: true, granted_by_owner: false, url: '/classes/c' } },
                zero,
            );

            expect(wrapper.text()).toContain('nenhum aluno da turma estava inscrito nessa data');
            expect(wrapper.text()).not.toContain('já saíram da turma');
            expect(wrapper.find('[data-testid="all-locked-path"]').exists()).toBe(false);
        });

        it('names the page of the head of the organization, and gives an observer no instruction it cannot follow', () => {
            const owner = build(allLocked(), { enrollmentExceptions: { can_grant: true, granted_by_owner: false, url: '/classes/c/enrollment-exceptions' } }, zero);
            expect(owner.get('[data-testid="all-locked-link"]').text()).toContain('Autorizações excecionais');

            const observer = build(allLocked(), { enrollmentExceptions: { can_grant: false, granted_by_owner: false, url: '/classes/c' } }, zero);
            expect(observer.get('[data-testid="all-locked-path"]').text()).toContain('quem leciona a turma');
            expect(observer.find('[data-testid="all-locked-link"]').exists()).toBe(false);
        });
    });
});
