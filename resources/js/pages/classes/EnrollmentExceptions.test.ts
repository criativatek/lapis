import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import EnrollmentExceptions from './EnrollmentExceptions.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { delete: vi.fn() },
    useForm: (data: Record<string, unknown>) =>
        reactive({ ...data, errors: {}, processing: false, post: vi.fn(), put: vi.fn(), reset: vi.fn(), clearErrors: vi.fn() }),
}));

const wrappers: VueWrapper[] = [];

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    document.body.innerHTML = '';
});

function mountPage(overrides: Record<string, unknown> = {}) {
    const wrapper = mount(EnrollmentExceptions, {
        props: {
            schoolClass: { ulid: 'class-1', label: '7.º A', subject: 'Matemática', academic_year: '2026/2027' },
            formerStudents: [
                { ulid: 'enrollment-9', name: 'Rui Teste', class_number: 9, state_label: 'Mudou de turma', status_label: 'Saiu', left_on: '2026-11-02', enrolled_on: '2026-09-14', late_assessment: null },
            ],
            history: [],
            ...overrides,
        },
    });
    wrappers.push(wrapper);

    return wrapper;
}

describe('classes/EnrollmentExceptions — a página do responsável da instituição', () => {
    it('offers all three actions for each former student and links back to the Retificações', () => {
        const wrapper = mountPage();

        expect(wrapper.text()).toContain('Autorizações excecionais — 7.º A');
        expect(wrapper.find('[data-testid="authorize-late-assessment"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="reactivate-enrollment"]').exists()).toBe(true);
        expect(wrapper.get('[data-testid="record-exit-date"]').text()).toBe('Corrigir data');
        expect(wrapper.findAll('a').some((link) => link.attributes('href') === '/retificacoes')).toBe(true);
    });

    it('shows the current authorization with its justification, and the history', () => {
        const wrapper = mountPage({
            formerStudents: [
                { ulid: 'enrollment-9', name: 'Rui Teste', class_number: 9, state_label: 'Saiu', left_on: null, late_assessment: { authorized_at: '2026-12-01T10:00:00+00:00', reason: 'Prova antes da saída.' } },
            ],
            history: [{ ulid: 'e1', at: '2026-12-01T10:00:00+00:00', event: 'enrollment.late_assessment_authorized', label: 'Avaliações após a saída autorizadas', student: 'Rui Teste', by: 'Direção Teste', reason: 'Prova antes da saída.' }],
        });

        expect(wrapper.get('[data-testid="late-assessment-reason"]').text()).toContain('Prova antes da saída.');
        expect(wrapper.find('[data-testid="revoke-late-assessment"]').exists()).toBe(true);
        expect(wrapper.get('[data-testid="exit-date-line"]').text()).toBe('Data de saída por indicar');
        expect(wrapper.get('[data-testid="exceptions-history"]').text()).toContain('Direção Teste');
    });

    it('after reactivating the last student says there is none now, and keeps the history', () => {
        const wrapper = mountPage({
            formerStudents: [],
            history: [{ ulid: 'e1', at: '2026-12-01T10:00:00+00:00', event: 'enrollment.late_assessment_revoked', label: 'x', student: 'Rui Teste', by: 'Direção Teste', reason: null }],
        });

        expect(wrapper.find('[data-testid="no-former-students"]').exists()).toBe(true);
        expect(wrapper.text()).not.toContain('Continuam no histórico da turma');
        // Same wording as /activity, taken from auditEventLabels.ts.
        expect(wrapper.get('[data-testid="exceptions-history"]').text()).toContain('Autorização de avaliações após a saída retirada');
    });

    it('says so when nobody left the class', () => {
        const wrapper = mountPage({ formerStudents: [], history: [] });

        expect(wrapper.text()).toContain('Nenhum aluno saiu desta turma.');
        expect(wrapper.find('[data-testid="former-student"]').exists()).toBe(false);
    });
});
