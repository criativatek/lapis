import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Show from './Show.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()),
    }),
}));

const wrappers: VueWrapper[] = [];

type StudentRow = {
    enrollment_id: number;
    name: string;
    photo_url: string | null;
    class_number: number | null;
    state_key: string;
    state_label: string;
    state_detail: string | null;
    action_label: string;
    points?: { counted: number | null; possible: number; absent?: boolean } | null;
};

type NonApplicableRow = { enrollment_id: number; name: string; photo_url: string | null; class_number: number | null; not_applicable_reason?: string | null };

function mountPage(status = 'in_correction', students: StudentRow[] = [], nonApplicableStudents: NonApplicableRow[] = [], canEdit?: boolean) {
    const wrapper = mount(Show, {
        props: {
            instrument: {
                total_points: 20,
                ulid: '01INSTRUMENT',
                title: 'Teste 1',
                class_label: '7.º A',
                period: '1.º Período',
                applied_on: '2026-10-15',
                purpose_label: 'Sumativa',
                counts_toward_classification: true,
                state_label: 'Em correção',
                status,
                ...(canEdit === undefined ? {} : { can_edit: canEdit }),
            },
            summary: { applicable: students.length, completed: 0, pending: students.length, absent: 0, under_review: 0 },
            students,
            nonApplicableStudents,
            scaleBands: [],
        },
    });

    wrappers.push(wrapper);

    return wrapper;
}

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

describe('assessments/Show — ações do cabeçalho', () => {
    it('offers the grid and the edit even when there are no applicable students', () => {
        const wrapper = mountPage();

        expect(wrapper.text()).toContain('Nenhum aluno aplicável a esta avaliação.');
        expect(wrapper.find('a[href="/instruments/01INSTRUMENT?from=assessments"]').text()).toBe('Abrir grelha de correção');
        expect(wrapper.find('a[href="/instruments/01INSTRUMENT/edit"]').text()).toBe('Editar elemento de avaliação');
    });

    it('offers the same actions when there are students', () => {
        const wrapper = mountPage('prepared', [
            {
                enrollment_id: 1,
                name: 'Aluno Teste',
                photo_url: null,
                class_number: 1,
                state_key: 'pending',
                state_label: 'Por avaliar',
                state_detail: null,
                action_label: 'Corrigir',
            },
        ]);

        expect(wrapper.find('a[href="/instruments/01INSTRUMENT/edit"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/instruments/01INSTRUMENT?from=assessments"]').text()).toBe('Abrir grelha de correção');
    });

    it('hides the edit but keeps the grid when the element is annulled', () => {
        const wrapper = mountPage('cancelled');

        expect(wrapper.find('a[href="/instruments/01INSTRUMENT/edit"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Editar elemento de avaliação');
        expect(wrapper.find('a[href="/instruments/01INSTRUMENT?from=assessments"]').exists()).toBe(true);
    });
});

describe('assessments/Show — o vazio explica a causa', () => {
    const lateStudent = { enrollment_id: 9, name: 'Aluno Fictício', photo_url: null, class_number: 3 };

    it('sem alunos na turma, diz que aparecem quando houver inscrições', () => {
        const wrapper = mountPage();

        const empty = wrapper.get('[data-test="students-empty"]');
        expect(empty.text()).toContain('A turma ainda não tem alunos inscritos.');
        expect(wrapper.find('[data-test="empty-edit-element"]').exists()).toBe(false);
    });

    it('com alunos inscritos depois da data, diz a causa e oferece editar o elemento', () => {
        const wrapper = mountPage('in_correction', [], [lateStudent]);

        const empty = wrapper.get('[data-test="students-empty"]');
        expect(empty.text()).toContain('Nenhum aluno da turma estava abrangido na data da avaliação.');
        expect(empty.text()).toContain('Pode corrigir a data em «Editar elemento de avaliação».');
        expect(wrapper.get('[data-test="empty-edit-element"]').attributes('href')).toBe('/instruments/01INSTRUMENT/edit');
        expect(empty.text()).not.toContain('Abrir grelha de correção');
    });

    it('sem permissão de edição, mostra só a causa', () => {
        const wrapper = mountPage('in_correction', [], [lateStudent], false);

        const empty = wrapper.get('[data-test="students-empty"]');
        expect(empty.text()).toContain('Nenhum aluno da turma estava abrangido na data da avaliação.');
        expect(empty.text()).not.toContain('Pode corrigir');
        expect(wrapper.find('[data-test="empty-edit-element"]').exists()).toBe(false);
    });
});

describe('assessments/Show — percentage by points', () => {
    const assessed = (points: { counted: number | null; possible: number } | null) => ({
        enrollment_id: 1,
        name: 'Aluno Um',
        photo_url: null,
        class_number: 1,
        state_key: 'assessed',
        state_label: 'Corrigida',
        state_detail: null,
        action_label: 'Ver/Editar',
        points,
    });
    const cell = (points: { counted: number | null; possible: number } | null) => mountPage('in_correction', [assessed(points)]).findAll('tbody td')[2];

    it.each([
        ['absence counted as zero with a bonus', { counted: 13, possible: 20 }, '65,0%'],
        ['absence counted as zero without a bonus', { counted: 8, possible: 20 }, '40,0%'],
        ['absence left out of the denominator', { counted: 8, possible: 10 }, '80,0% 8 de 10 pts avaliados (cotação 20)'],
    ])('divides the server figures: %s', (_, points, expected) => {
        expect(cell(points).text()).toBe(expected);
    });

    // A1/N4: cortada, como a grelha e a Pauta (14,47/20 = 72,35 % lê-se 72,3 %, nunca 72,4 %), e a menção
    // sai do valor exato, como na grelha.
    it('cuts the percentage like the grid and reads the mention from the exact value', () => {
        expect(cell({ counted: 14.47, possible: 20 }).text()).toBe('72,3%');
        expect(cell({ counted: 9.99, possible: 20 }).text()).toBe('49,9%');
    });

    it('shows «—» with the reason when there is no denominator', () => {
        const result = cell({ counted: 5, possible: 0 });

        expect(result.text()).toBe('—');
        expect(result.attributes('title')).toBe('Sem cotação avaliável — não há percentagem.');
    });
});

describe('assessments/Show — full absence', () => {
    const row = (points: { counted: number | null; possible: number; absent: boolean }, stateKey = 'absent') => ({
        enrollment_id: 1,
        name: 'Aluno Um',
        photo_url: null,
        class_number: 1,
        state_key: stateKey,
        state_label: 'Faltou',
        state_detail: null,
        action_label: 'Editar',
        points,
    });
    const cell = (points: Parameters<typeof row>[0], stateKey?: string) => mountPage('in_correction', [row(points, stateKey)]).findAll('tbody td')[2];

    it('says «Faltou · 0%» when absences count as zero', () => {
        expect(cell({ counted: 0, possible: 20, absent: true }).text()).toBe('Faltou · 0,0%');
    });

    it('says «Faltou», without a percentage, when they do not count', () => {
        expect(cell({ counted: null, possible: 0, absent: true }).text()).toBe('Faltou');
    });

    it('says over how many points the percentage was computed', () => {
        const wrapper = mountPage('in_correction', [row({ counted: 8, possible: 10, absent: false }, 'assessed')]);

        expect(wrapper.get('[data-testid="result-note"]').text()).toBe('8 de 10 pts avaliados (cotação 20)');
        // D1: nunca abaixo de 12 px (era text-[11px]).
        expect(wrapper.get('[data-testid="result-note"]').classes()).toContain('text-xs');
    });
});

describe('assessments/Show — students the element does not cover', () => {
    // 13.6 (DEC-RESP-20261225-L): «Não aplicável» com o motivo — o que o distingue do estado que o
    // professor marca numa célula é o motivo, não outra palavra.
    it.each([
        ['late_entry', 'Não aplicável — entrou depois'],
        ['left', 'Não aplicável — já tinha saído'],
        ['not_attending', 'Não aplicável — não frequentava a disciplina'],
    ])('says «Não aplicável» with the reason (%s)', (reason, label) => {
        const wrapper = mountPage('in_correction', [], [{ enrollment_id: 2, name: 'Aluno Dois', photo_url: null, class_number: 2, not_applicable_reason: reason }]);

        expect(wrapper.get('[data-testid="not-applicable-reason"]').text()).toBe(label);
        expect(wrapper.text()).not.toContain('Não abrangido');
    });
});
