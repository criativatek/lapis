import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import Index from './Index.vue';
import type { SchoolClass } from './Index.vue';

const routerMock = vi.hoisted(() => ({ delete: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: routerMock,
}));

function mountIndex(classes: SchoolClass[] = [], viewingArchived = false, extra: Record<string, unknown> = {}) {
    return mount(Index, { props: { classes, viewingArchived, canConfigureSchedules: true, ...extra } });
}

/**
 * The "Importar horário" button was replaced by "Configurar horários",
 * pointing at the new picker (classes.schedule-setup) instead of jumping
 * straight into the PDF importer — see routes/web.php and
 * ClassController::scheduleSetup(). "Nova turma" stays the primary action.
 */
describe('classes/Index header actions', () => {
    it('offers "Configurar horários", linking to the schedule-setup picker', () => {
        const wrapper = mountIndex();

        const link = wrapper.findAll('a').find((a) => a.text().includes('Configurar horários'));

        expect(link).toBeTruthy();
        expect(link!.attributes('href')).toBe('/classes/schedule-setup');
    });

    it('no longer offers "Importar horário" as a label', () => {
        const wrapper = mountIndex();

        expect(wrapper.text()).not.toContain('Importar horário');
    });

    it('never links directly to the raw import route from the header', () => {
        const wrapper = mountIndex();

        const directImportLink = wrapper.findAll('a').find((a) => a.attributes('href') === '/timetable-imports/create');

        expect(directImportLink).toBeUndefined();
    });

    it('still offers "Nova turma" as the primary action', () => {
        const wrapper = mountIndex();

        const link = wrapper.findAll('a').find((a) => a.text().includes('Nova turma'));

        expect(link).toBeTruthy();
        expect(link!.attributes('href')).toBe('/classes/create');
    });
});

describe('classes/Index — turma em substituição', () => {
    const row = (substitution: SchoolClass['substitution']): SchoolClass => ({
        ulid: 'c1',
        label: '7.º B',
        subject: 'Matemática',
        academic_year: '2026/2027',
        grade_level: '7',
        status_label: 'Ativa',
        status: 'active',
        students_count: 20,
        substitution,
    });

    it.each([
        [{ expected_end_on: '2027-01-25', ends_on: '2027-01-30' }, 'Substituto(a) até 30/01/2027'],
        [{ expected_end_on: '2027-01-25', ends_on: null }, 'Substituto(a) · fim previsto a 25/01/2027'],
        [{ expected_end_on: null, ends_on: null }, 'Substituto(a)'],
    ])('diz-o no cartão, com a data que houver', (substitution, text) => {
        expect(mountIndex([row(substitution)]).get('[data-test="class-substitution"]').text()).toBe(text);
    });

    it('não diz nada nas turmas próprias', () => {
        expect(mountIndex([row(null)]).text()).not.toContain('Substituto');
    });
});

describe('classes/Index — ativas e arquivadas', () => {
    it('offers «Ver turmas arquivadas» as a button, never a heading over active classes', () => {
        const wrapper = mountIndex();

        const link = wrapper.findAll('a').find((a) => a.text().includes('Ver turmas arquivadas'));

        expect(link!.attributes('href')).toBe('/classes/archived');
        expect(wrapper.find('h1, h2').text()).toBe('Turmas');
    });

    it('offers «Voltar às turmas» at the top of the archived list, and again at the end of a long one', () => {
        const archived = (index: number): SchoolClass => ({
            ulid: `c${index}`,
            label: `7.º ${index}`,
            subject: 'Matemática',
            academic_year: '2024/2025',
            grade_level: null,
            status_label: 'Arquivada',
            status: 'archived',
            students_count: 0,
        });

        const short = mountIndex([archived(1)], true);
        const shortBack = short.findAll('a').filter((a) => a.text().includes('Voltar às turmas'));

        expect(shortBack).toHaveLength(1);
        expect(shortBack[0].attributes('href')).toBe('/classes');
        expect(short.text()).not.toContain('Nova turma');
        expect(short.text()).not.toContain('Ver turmas arquivadas');

        const long = mountIndex(Array.from({ length: 7 }, (_, index) => archived(index)), true);

        expect(long.findAll('a').filter((a) => a.text().includes('Voltar às turmas'))).toHaveLength(2);
    });
});

describe('classes/Index — ano letivo e horários (E11)', () => {
    const filtered = { label: '2026/2027', showingAll: false, otherYearsCount: 2 };

    it('diz que mostra o ano escolhido e oferece «todos os anos»', () => {
        const wrapper = mountIndex([], false, { yearFilter: filtered });

        expect(wrapper.text()).toContain('As turmas que leciona em 2026/2027.');
        expect(wrapper.find('[data-test="show-all-years"]').attributes('href')).toBe('/classes?ano=todos');
        expect(wrapper.text()).toContain('Ainda não tem turmas em 2026/2027.');
    });

    it('com todos os anos diz-o e oferece voltar ao ano escolhido', () => {
        const wrapper = mountIndex([], false, { yearFilter: { label: '2026/2027', showingAll: true, otherYearsCount: 0 } });

        expect(wrapper.text()).toContain('de todos os anos letivos');
        expect(wrapper.find('[data-test="show-all-years"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="show-selected-year"]').attributes('href')).toBe('/classes');
    });

    it('não oferece «todos os anos» quando não há turmas fora do ano', () => {
        const wrapper = mountIndex([], false, { yearFilter: { ...filtered, otherYearsCount: 0 } });

        expect(wrapper.find('[data-test="show-all-years"]').exists()).toBe(false);
    });

    it('só oferece «Configurar horários» com o módulo das aulas', () => {
        expect(mountIndex([], false, { canConfigureSchedules: false }).text()).not.toContain('Configurar horários');
        expect(mountIndex([], false, { canConfigureSchedules: true }).text()).toContain('Configurar horários');
    });
});

describe('classes/Index — restaurar sem lugar no plano', () => {
    it('diz no cartão porque é que a turma continua arquivada', async () => {
        const archived: SchoolClass = {
            ulid: 'c9',
            label: '7.º R',
            subject: 'Matemática',
            academic_year: '2026/2027',
            grade_level: '7',
            status_label: 'Ativa',
            status: 'active',
            students_count: 20,
            can_update: true,
        };
        const message = 'Não é possível restaurar a turma «7.º R»: o plano permite 8 turmas.';

        routerMock.delete.mockImplementation((_url: string, options?: { onError?: (errors: Record<string, string>) => void }) => {
            options?.onError?.({ limit: message });
        });

        const wrapper = mountIndex([archived], true);

        expect(wrapper.find('[data-test="restore-refusal"]').exists()).toBe(false);

        await wrapper.get('button[aria-label="Restaurar turma 7.º R"]').trigger('click');
        await nextTick();

        expect(wrapper.get('[data-test="restore-refusal"]').text()).toBe(message);
    });
});
