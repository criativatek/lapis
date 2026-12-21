import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { ConsultationFilters, Panorama, PanoramaRow } from '@/lib/recordFollowup';
import ClassPanoramaTab from './ClassPanoramaTab.vue';

const { routerGet } = vi.hoisted(() => ({ routerGet: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { get: routerGet },
}));

function filters(overrides: Partial<ConsultationFilters> = {}): ConsultationFilters {
    return {
        year: 'Y1', subject: null, class: 'C1', student: null, kind: null,
        mode: 'period', period: 'P1', from: null, to: null, searched: false, view: null, tab: 'panorama',
        ...overrides,
    };
}

function row(overrides: Partial<PanoramaRow> & { ulid: string; name: string }): PanoramaRow {
    return {
        number: null,
        enrolled_on: '2026-09-01',
        left_on: null,
        partial: false,
        counts: { homework_not_done: 0, missing_material: 0, lateness: 0, incidents: 0, absences: 0 },
        missing: {},
        homework: { done: 2, partially_done: 0, not_done: 0, verified: 2 },
        absence_days: 0,
        attendance_recorded: 4,
        statuses: { homework_not_done: null, missing_material: null, lateness: null },
        has_occurrences: false,
        ...overrides,
    };
}

function panorama(): Panorama {
    return {
        rows: [
            row({ ulid: 'E1', number: 1, name: 'Ana Sofia Costa', counts: { homework_not_done: 3, missing_material: 0, lateness: 1, incidents: 2, absences: 2 }, absence_days: 1, statuses: { homework_not_done: 'pending', missing_material: null, lateness: null }, has_occurrences: true }),
            row({ ulid: 'E2', number: 2, name: 'Bruno Ângelo Lopes', counts: { homework_not_done: null, missing_material: 4, lateness: 0, incidents: 0, absences: null }, missing: { homework_not_done: 'no_data', absences: 'no_data' }, homework: { done: 0, partially_done: 0, not_done: 0, verified: 0 }, attendance_recorded: 0, statuses: { homework_not_done: null, missing_material: 'registered', lateness: null }, has_occurrences: true }),
            row({ ulid: 'E3', number: 3, name: 'Carla Dias', partial: true, enrolled_on: '2026-10-05' }),
        ],
        totals: { homework_not_done: 3, missing_material: 4, lateness: 1, incidents: 2, absences: 2 },
        indicators: {
            homework_not_done: { occurrences: 3, students: 1, state: 'ok' },
            missing_material: { occurrences: 4, students: 1, state: 'ok' },
            lateness: { occurrences: 1, students: 1, state: 'ok' },
            incidents: { occurrences: 2, students: 1, state: 'ok' },
            absences: { occurrences: 2, students: 1, state: 'ok' },
        },
        meta: { is_period: true, attendance_applicable: true, homework_days: 5, lessons_counted: 12, lessons_not_recorded: 2 },
    };
}

const wrappers: VueWrapper[] = [];

function mountTab(overrides: Record<string, unknown> = {}) {
    const wrapper = mount(ClassPanoramaTab, {
        props: {
            panorama: panorama(),
            filters: filters(),
            years: [{ ulid: 'Y1', label: '2026/2027' }],
            options: {
                classes: [
                    { ulid: 'C1', label: '7.º A', subject: 'Matemática', subject_ulid: 'S1', archived: false },
                    { ulid: 'C2', label: '8.º B', subject: 'Português', subject_ulid: 'S2', archived: false },
                ],
                periods: [{ ulid: 'P1', label: '1.º Período', starts_on: '2026-09-14', ends_on: '2026-12-16', is_current: true }],
            },
            context: { window_label: '1.º Período (14/09/2026 a 16/12/2026)', period_is_current: true, needs_window: false, window_problem: null, periods_notice: null, overlaps: [] },
            ...overrides,
        },
    });
    wrappers.push(wrapper);

    return wrapper;
}

function names(wrapper: VueWrapper): string[] {
    return wrapper.findAll('tbody tr th').map((cell) => cell.find('span').text());
}

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    routerGet.mockReset();
});

describe('ClassPanoramaTab — o panorama da turma', () => {
    it('shows every student, those without occurrences included, in one table with the five indicators', () => {
        const wrapper = mountTab();

        expect(names(wrapper)).toEqual(['Ana Sofia Costa', 'Bruno Ângelo Lopes', 'Carla Dias']);
        expect(wrapper.findAll('thead th').map((cell) => cell.text())).toEqual(expect.arrayContaining(['TPC não realizados', 'Faltas de material', 'Atrasos', 'Ocorrências disciplinares', 'Faltas de presença']));
        expect(wrapper.find('[data-test="total-missing_material"]').text()).toBe('4');
        expect(wrapper.find('[data-test="panorama-row-E3"]').text()).toContain('entrou a 05/10/2026');
    });

    it('says zero, no data and not applicable apart', () => {
        const wrapper = mountTab();
        const bruno = wrapper.find('[data-test="panorama-row-E2"]');
        const carla = wrapper.find('[data-test="panorama-row-E3"]');

        expect(bruno.find('[data-test="cell-homework_not_done"]').text()).toBe('—');
        expect(bruno.find('[data-test="cell-absences"]').text()).toBe('—');
        expect(carla.find('[data-test="cell-lateness"]').text()).toBe('0');
        expect(wrapper.find('[data-test="panorama-notes"]').text()).toContain('não prova cumprimento');

        const noAttendance = mountTab({
            panorama: { ...panorama(), rows: [row({ ulid: 'E9', name: 'Zé', counts: { homework_not_done: 0, missing_material: 0, lateness: 0, incidents: 0, absences: null }, missing: { absences: 'not_applicable' } })], meta: { ...panorama().meta, attendance_applicable: false } },
        });
        expect(noAttendance.find('[data-test="cell-absences"]').text()).toBe('n.a.');
        expect(noAttendance.find('[data-test="total-absences"]').text()).toBe('n.a.');
    });

    it('keeps the class order and offers no sorting by count anywhere', async () => {
        const wrapper = mountTab();

        // Only the number and the name are sortable; the indicator columns are plain headers.
        expect(wrapper.findAll('thead button').map((button) => button.attributes('data-test'))).toEqual(['sort-number', 'sort-name']);
        expect(wrapper.find('[data-test="sort-homework_not_done"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="sort-incidents"]').exists()).toBe(false);
        expect(wrapper.findAll('thead th').filter((cell) => cell.attributes('aria-sort') !== undefined)).toHaveLength(2);

        await wrapper.find('[data-test="sort-name"]').trigger('click');
        expect(names(wrapper)).toEqual(['Ana Sofia Costa', 'Bruno Ângelo Lopes', 'Carla Dias']);
        await wrapper.find('[data-test="sort-name"]').trigger('click');
        expect(names(wrapper)).toEqual(['Carla Dias', 'Bruno Ângelo Lopes', 'Ana Sofia Costa']);

        await wrapper.find('[data-test="sort-number"]').trigger('click');
        expect(names(wrapper)).toEqual(['Ana Sofia Costa', 'Bruno Ângelo Lopes', 'Carla Dias']);
    });

    it('says each indicator as a plain fact, in the right singular and plural', () => {
        const wrapper = mountTab();

        expect(wrapper.find('[data-test="indicator-figures-homework_not_done"]').text()).toBe('3 ocorrências · 1 aluno');
        expect(wrapper.find('[data-test="indicator-figures-lateness"]').text()).toBe('1 ocorrência · 1 aluno');
        expect(wrapper.find('[data-test="indicator-figures-incidents"]').text()).toBe('2 ocorrências · 1 aluno');
        expect(wrapper.find('[data-test="indicator-figures-absences"]').text()).toBe('2 faltas · 1 aluno');
        expect(wrapper.find('[data-test="panorama-indicators"]').text()).not.toMatch(/pior|ranking|grave/i);
    });

    it('says «sem informação» and «não aplicável» instead of zero, and offers nothing to filter', () => {
        const base = panorama();
        const wrapper = mountTab({
            panorama: {
                ...base,
                indicators: {
                    ...base.indicators,
                    homework_not_done: { occurrences: 0, students: 0, state: 'no_data' },
                    absences: { occurrences: 0, students: 0, state: 'not_applicable' },
                    lateness: { occurrences: 0, students: 0, state: 'ok' },
                },
            },
        });

        expect(wrapper.find('[data-test="indicator-figures-homework_not_done"]').text()).toBe('sem informação');
        expect(wrapper.find('[data-test="indicator-figures-absences"]').text()).toBe('não aplicável');
        expect(wrapper.find('[data-test="indicator-figures-lateness"]').text()).toBe('0 ocorrências · 0 alunos');
        expect(wrapper.find('[data-test="indicator-homework_not_done"]').attributes('disabled')).toBeDefined();
        expect(wrapper.find('[data-test="indicator-lateness"]').attributes('disabled')).toBeDefined();
        expect(wrapper.find('[data-test="indicator-records-homework_not_done"]').exists()).toBe(false);
    });

    it('filters the table to the students with that indicator, without reordering, and clears on a second click', async () => {
        const wrapper = mountTab();

        await wrapper.find('[data-test="indicator-missing_material"]').trigger('click');
        expect(names(wrapper)).toEqual(['Bruno Ângelo Lopes']);
        expect(wrapper.find('[data-test="indicator-missing_material"]').attributes('aria-pressed')).toBe('true');
        expect(wrapper.find('[data-test="panorama-indicator-filter"]').exists()).toBe(true);

        await wrapper.find('[data-test="indicator-incidents"]').trigger('click');
        expect(names(wrapper)).toEqual(['Ana Sofia Costa']);

        await wrapper.find('[data-test="indicator-incidents"]').trigger('click');
        expect(names(wrapper)).toEqual(['Ana Sofia Costa', 'Bruno Ângelo Lopes', 'Carla Dias']);
        expect(wrapper.find('[data-test="panorama-indicator-filter"]').exists()).toBe(false);
        // No new search was made: the rows were already loaded.
        expect(routerGet).not.toHaveBeenCalled();
    });

    it('links each record indicator to the search already filtered by class, kind and the same window', () => {
        const wrapper = mountTab();

        const lateness = new URL(wrapper.find('[data-test="indicator-records-lateness"]').attributes('href') ?? '', 'http://x');
        expect(lateness.pathname).toBe('/records');
        expect(Object.fromEntries(lateness.searchParams)).toEqual({ year: 'Y1', class: 'C1', kind: 'lateness', period: 'P1', tab: 'search', searched: '1' });

        const incidents = new URL(wrapper.find('[data-test="indicator-records-incidents"]').attributes('href') ?? '', 'http://x');
        expect(incidents.searchParams.get('kind')).toBe('incident');

        const homework = new URL(wrapper.find('[data-test="indicator-records-homework_not_done"]').attributes('href') ?? '', 'http://x');
        expect(homework.searchParams.get('kind')).toBe('homework');

        // Absences have no list of records: only the dialog of each student.
        expect(wrapper.find('[data-test="indicator-records-absences"]').exists()).toBe(false);

        const range = mountTab({ filters: filters({ mode: 'range', period: null, from: '2026-10-01', to: '2026-10-31' }) });
        const rangeHref = new URL(range.find('[data-test="indicator-records-lateness"]').attributes('href') ?? '', 'http://x');
        expect(Object.fromEntries(rangeHref.searchParams)).toMatchObject({ mode: 'range', from: '2026-10-01', to: '2026-10-31', kind: 'lateness' });

        const year = mountTab({ filters: filters({ mode: 'year', period: null }) });
        const yearHref = new URL(year.find('[data-test="indicator-records-lateness"]').attributes('href') ?? '', 'http://x');
        expect(yearHref.searchParams.get('mode')).toBe('year');
    });

    it('opens the incidents detail from its cell', async () => {
        const wrapper = mountTab();

        await wrapper.find('[data-test="panorama-row-E1"] [data-test="cell-incidents"] button').trigger('click');
        expect(wrapper.emitted('open-case')?.[0]).toEqual(['C1', 'E1', 'incidents']);
    });

    it('explains «—» for a student who was out of the class for the whole window', () => {
        const wrapper = mountTab({
            panorama: { ...panorama(), rows: [row({ ulid: 'E8', name: 'Rui', counts: { homework_not_done: 0, missing_material: null, lateness: null, incidents: 1, absences: 0 }, missing: { missing_material: 'outside', lateness: 'outside' }, has_occurrences: true })] },
        });

        const cell = wrapper.find('[data-test="cell-lateness"] span');
        expect(cell.text()).toBe('—');
        expect(cell.attributes('title')).toContain('não estava na turma');
    });

    it('offers period, whole year and interval, and applies the year at once', async () => {
        const wrapper = mountTab();

        expect(wrapper.findAll('[role="radio"]').map((button) => button.text())).toEqual(['Período', 'Ano letivo', 'Intervalo']);

        await wrapper.find('[data-test="panorama-mode-year"]').trigger('click');
        expect(routerGet).toHaveBeenCalledWith('/records', { tab: 'panorama', year: 'Y1', class: 'C1', mode: 'year' }, expect.any(Object));
    });

    it('filters to the students with occurrences and finds a student by name, accents or not, or number', async () => {
        const wrapper = mountTab();

        await wrapper.find('[data-test="panorama-only-occurrences"]').setValue(true);
        expect(names(wrapper)).toEqual(['Ana Sofia Costa', 'Bruno Ângelo Lopes']);

        await wrapper.find('[data-test="panorama-only-occurrences"]').setValue(false);
        await wrapper.find('[data-test="panorama-search"]').setValue('angelo');
        expect(names(wrapper)).toEqual(['Bruno Ângelo Lopes']);

        await wrapper.find('[data-test="panorama-search"]').setValue('3');
        expect(names(wrapper)).toEqual(['Carla Dias']);
    });

    it('opens the detail of a number above zero, with the case marks in the cell', async () => {
        const wrapper = mountTab();
        const ana = wrapper.find('[data-test="panorama-row-E1"]');

        expect(ana.find('[data-test="cell-homework_not_done"] [data-test="status-pending"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="panorama-row-E2"] [data-test="cell-missing_material"] [data-test="status-registered"]').exists()).toBe(true);
        expect(ana.find('[data-test="cell-absences"]').text()).toContain('1 dia');

        await ana.find('[data-test="cell-absences"] button').trigger('click');
        expect(wrapper.emitted('open-case')?.[0]).toEqual(['C1', 'E1', 'absences']);

        // Zero is not a door.
        expect(wrapper.find('[data-test="panorama-row-E3"] [data-test="cell-lateness"] button').exists()).toBe(false);
    });

    it('asks for the class when there is none, and loads the panorama as soon as one is chosen', async () => {
        const wrapper = mountTab({ panorama: null, filters: filters({ class: null }) });

        expect(wrapper.find('[data-test="class-picker"]').exists()).toBe(true);
        await wrapper.find('[data-test="pick-class-C2"]').trigger('click');

        expect(routerGet).toHaveBeenCalledWith('/records', { tab: 'panorama', year: 'Y1', class: 'C2', period: 'P1' }, expect.objectContaining({ only: ['panorama', 'context', 'filters', 'openCase'] }));
    });

    it('says plainly when no period applies, and loads another period or a date range on demand', async () => {
        const needs = mountTab({ panorama: null, filters: filters({ period: null }), context: { window_label: null, period_is_current: false, needs_window: true, window_problem: null, periods_notice: null, overlaps: [] } });
        expect(needs.find('[data-test="panorama-needs-window"]').text()).toContain('Escolha um período');

        const wrapper = mountTab();
        await wrapper.find('[data-test="panorama-mode-range"]').trigger('click');
        await wrapper.find('[data-test="panorama-from"]').setValue('2026-10-01');
        await wrapper.find('[data-test="panorama-to"]').setValue('2026-10-31');
        await wrapper.find('[data-test="panorama-apply"]').trigger('click');

        expect(routerGet).toHaveBeenCalledWith('/records', { tab: 'panorama', year: 'Y1', class: 'C1', mode: 'range', from: '2026-10-01', to: '2026-10-31' }, expect.any(Object));
    });

    it('explains the coverage behind the numbers', () => {
        const notes = mountTab().find('[data-test="panorama-notes"]').text();

        expect(notes).toContain('TPC marcado em 5 dias');
        expect(notes).toContain('assiduidade lançada em 12 aulas');
        expect(notes).toContain('2 aulas dadas ainda sem assiduidade lançada');
        expect(notes).toContain('não distingue faltas justificadas de injustificadas');
    });
});
