import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { ReadingStudent, StudentReading } from '@/lib/studentReading';
import StudentSelectionSection from './StudentSelectionSection.vue';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    usePage: () => page,
}));

/**
 * «SELECIONAR ALUNOS» — o que estes testes defendem: que nasce recolhida; que o denominador está
 * sempre à vista; que um aluno sem valor é «sem dados» e nunca zero; que um critério que não se
 * aplica diz porquê; que sem linha entre positivo e negativo não se fala em positivo nem negativo; e
 * que o que segue para o formulário são só chaves.
 */

function student(ulid: string, over: Partial<ReadingStudent> = {}): ReadingStudent {
    return {
        enrollment_ulid: ulid, name: `Aluno ${ulid}`, class_number: 1, has_value: true, value: '70.0', band_code: '4', band_label: 'Bom',
        is_negative: false, persistent_below_positive: false, in_class: true, ...over,
    };
}

function criteria(lineKnown = true, persistence = true): StudentReading['criteria'] {
    const noLine = 'A escala deste momento não permite dizer onde passa a linha.';
    const make = (code: keyof StudentReading['criteria'], label: string, eligible: boolean, reason: string | null = null) => ({ code, label, eligible, reason, count: null, of: 2 });

    return {
        below_positive: make('below_positive', 'Abaixo do nível positivo', lineKnown, lineKnown ? null : noLine),
        persistent_below_positive: make('persistent_below_positive', 'Abaixo do nível positivo em momentos seguidos', lineKnown && persistence, !lineKnown ? noLine : persistence ? null : 'Não há momentos comparáveis suficientes.'),
        at_or_above_positive: make('at_or_above_positive', 'No nível positivo ou acima', lineKnown, lineKnown ? null : noLine),
        free_selection: make('free_selection', 'Escolha livre', true),
    };
}

function reading(over: Partial<StudentReading> = {}): StudentReading {
    return {
        state: 'ready', reason: null,
        point: { key: 'period:p1', kind: 'period', label: '1.º Semestre' },
        domain: { ulid: 'dom1', name: 'Leitura' },
        negative_line: { known: true, reason: null, text: null },
        denominator: 3, with_value: 2,
        students: [
            student('a', { value: '40.0', band_label: 'Insuficiente', is_negative: true }),
            student('b'),
            student('c', { has_value: false, value: null, band_label: null, band_code: null, is_negative: null, persistent_below_positive: null }),
        ],
        criteria: criteria(),
        ...over,
    };
}

const POINTS = [
    { key: 'period:p1', kind: 'period' as const, label: '1.º Semestre', ordinal: 1, basis: { kind: 'live' as const, label: 'hoje', as_of: null }, students_total: 3, students_with_result: 2, partial_coverage: 0, few_students: true },
];

async function mountOpen(data: StudentReading = reading()) {
    const wrapper = mount(StudentSelectionSection, { props: { classUlid: 'c1', reading: data, points: POINTS, domains: [] } });
    await wrapper.find('[data-test="student-selection-toggle"]').trigger('click');

    return wrapper;
}

beforeEach(() => {
    page.props = { modules: ['interventions'] };
});

describe('StudentSelectionSection', () => {
    it('starts closed', () => {
        const wrapper = mount(StudentSelectionSection, { props: { classUlid: 'c1', reading: reading(), points: POINTS, domains: [] } });

        expect(wrapper.find('[data-test="selection-student"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="student-selection-toggle"]').attributes('aria-expanded')).toBe('false');
    });

    it('lists a student without a value as «sem dados», never as zero, and always says the denominator', async () => {
        const wrapper = await mountOpen();
        const rows = wrapper.findAll('[data-test="selection-student"]');

        expect(rows).toHaveLength(3);
        expect(rows[2].text()).toContain('sem dados');
        expect(rows[2].text()).not.toContain('0,0%');
        expect(wrapper.find('[data-test="selection-count"]').text()).toContain('0 de 3 alunos');
    });

    it('marks the students of a criterion, lets the teacher edit and sends only keys', async () => {
        const wrapper = await mountOpen();

        expect(wrapper.find('[data-test="selection-create"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="selection-create-disabled"]').exists()).toBe(true);

        await wrapper.find('[data-test="criterion-below_positive"] input').trigger('change');
        expect(wrapper.find('[data-test="selection-count"]').text()).toContain('1 de 3 alunos');

        await wrapper.findAll('[data-test="selection-student"] input')[2].setValue(true);

        const href = wrapper.find('[data-test="selection-create"]').attributes('href') as string;
        const url = new URL(href, 'http://local');

        expect(url.pathname).toBe('/classes/c1/interventions');
        expect(url.searchParams.getAll('alunos[]')).toEqual(['a', 'c']);
        expect(url.searchParams.get('leitura')).toBe('period:p1');
        expect(url.searchParams.get('criterio')).toBe('below_positive');
        expect(url.searchParams.get('dominio_leitura')).toBe('dom1');
    });

    it('shows why a criterion does not apply', async () => {
        const wrapper = await mountOpen(reading({ criteria: criteria(true, false) }));
        const item = wrapper.find('[data-test="criterion-persistent_below_positive"]');

        expect(item.find('input').attributes('disabled')).toBeDefined();
        expect(item.text()).toContain('Não há momentos comparáveis suficientes.');
    });

    it('without a line between positive and negative offers only the free choice, and says why once', async () => {
        const wrapper = await mountOpen(reading({ negative_line: { known: false, reason: 'no_scale', text: 'x' }, criteria: criteria(false) }));

        expect(wrapper.findAll('input[type="radio"]')).toHaveLength(1);
        expect(wrapper.find('[data-test="selection-no-line"]').text()).toContain('não permite dizer');
        expect(wrapper.text()).not.toContain('Abaixo do nível positivo');
    });

    it('never picks or sends somebody who has left the class', async () => {
        const data = reading();
        data.students[0] = { ...data.students[0], in_class: false };
        const wrapper = await mountOpen(data);

        await wrapper.find('[data-test="criterion-below_positive"] input').trigger('change');

        expect(wrapper.find('[data-test="selection-count"]').text()).toContain('0 de 2 alunos');
        expect(wrapper.findAll('[data-test="selection-student"] input')[0].attributes('disabled')).toBeDefined();
    });

    it('rebuilds the criterion list when the domain changes', async () => {
        const wrapper = await mountOpen();
        await wrapper.find('[data-test="criterion-below_positive"] input').trigger('change');

        const next = reading({ domain: null });
        next.students[1] = { ...next.students[1], is_negative: true };
        await wrapper.setProps({ reading: next });

        expect(wrapper.find('[data-test="selection-count"]').text()).toContain('2 de 3 alunos');
    });

    it('asks for another domain or the overall result', async () => {
        const wrapper = await mountOpen();

        await wrapper.find('[data-test="selection-domain"]').setValue('');

        expect(wrapper.emitted('selectDomain')).toEqual([[null]]);
    });

    it('offers no creation without the module', async () => {
        page.props = { modules: [] };
        const wrapper = await mountOpen();

        expect(wrapper.text()).not.toContain('Criar estratégia para estes alunos');
    });
});
