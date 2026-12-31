import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Grid from './Grid.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
    router: { on: () => () => {}, post: vi.fn() },
    useForm: () => ({
        reason: '',
        errors: {},
        processing: false,
        reset: vi.fn(),
        clearErrors: vi.fn(),
        post: vi.fn(),
    }),
    usePage: () => ({
        props: {
            auth: {
                user: { id: 17 },
                organization: { ulid: 'organization-a' },
            },
        },
    }),
}));

/** The percentage by points comes from the server's counted points and effective denominator. */
const items = [
    {
        id: 1,
        group_index: 0,
        code: 'Q1',
        label: null,
        points_possible: 10,
        is_bonus: false,
        domains: [],
    },
    {
        id: 2,
        group_index: 0,
        code: 'Q2',
        label: null,
        points_possible: 10,
        is_bonus: false,
        domains: [],
    },
    {
        id: 3,
        group_index: 0,
        code: 'B',
        label: null,
        points_possible: 5,
        is_bonus: true,
        domains: [],
    },
];
const score = (item: number, state: string, points: number | null) => ({
    enrollment_id: 1,
    instrument_item_id: item,
    result_state: state,
    points_earned: points,
    state_reason: null,
    lock_version: 1,
});

function build(
    points: {
        counted: number | null;
        possible: number;
        percent_exact?: string | null;
        applies?: boolean;
        absent?: boolean;
        not_attending?: boolean;
        not_applicable_reason?: string;
    } | null,
    scores = [score(1, 'assessed', 8), score(2, 'absent', null)],
) {
    return mount(Grid, {
        props: {
            instrument: {
                ulid: 'i',
                title: 'Teste',
                applied_on: '2026-10-20',
                status_label: 'Em correção',
                is_completed: false,
                can_complete: false,
                pending_count: 0,
                applicable_count: 1,
                completed_count: 0,
                completed_at: null,
                pending_students: [],
                status: 'applied',
                cancellation_reason: null,
                total_points: 20,
                class_label: '7.º A',
                class_ulid: 'c',
                period: '1.º Semestre',
            },
            groups: [{ ulid: 'g0', label: '' }],
            items:
                scores.length === 0
                    ? items
                    : items.filter((item) =>
                          scores.some(
                              (cell) => cell.instrument_item_id === item.id,
                          ),
                      ),
            students: [
                {
                    enrollment_id: 1,
                    name: 'Aluno Um',
                    photo_url: null,
                    class_number: 1,
                    enrolled_on: '2026-01-01',
                    is_late_entry: false,
                    joined_after_instrument: false,
                },
            ],
            scores,
            states: [
                {
                    value: 'pending',
                    label: 'Por avaliar',
                    carries_value: false,
                    resolves: false,
                },
                {
                    value: 'assessed',
                    label: 'Classificado',
                    carries_value: true,
                    resolves: true,
                },
                {
                    value: 'absent',
                    label: 'Ausente',
                    carries_value: false,
                    resolves: true,
                },
            ],
            scaleBands: [],
            official: {
                status: 'provisional',
                label: 'Desempenho por domínio',
                threshold: null,
                domains: [],
                students: {},
            },
            points:
                points === null
                    ? {}
                    : { '1': { ...points, groups: { '0': points } } },
        },
    });
}

const mention = (wrapper: ReturnType<typeof build>) =>
    wrapper.get('[data-testid="total-mention"]').text();
const withBonus = [
    score(1, 'assessed', 8),
    score(2, 'absent', null),
    score(3, 'assessed', 5),
];

describe('instruments/Grid — percentage by points', () => {
    // DEC-RESP-20261227-S: the classification of the element is the server's exact DECIMAL value.
    it('reads the classification of the element from the server, never re-dividing in floating point', () => {
        // 29/100*100 in JavaScript is 28.999999999999996, which the display cuts to «28,9 %»; the server says 29.000000.
        const wrapper = build({ counted: 29, possible: 100, percent_exact: '29.000000' }, [score(1, 'assessed', 14), score(2, 'assessed', 15)]);

        expect(mention(wrapper)).toContain('29,0 %');
        expect(mention(wrapper)).not.toContain('28,9');
    });

    it('a server value of exactly 49,5 % stays 49,5 %', () => {
        // Even if the client figures disagreed, the server value wins.
        const wrapper = build({ counted: 9.9, possible: 20, percent_exact: '49.500000' }, [score(1, 'assessed', 4.9), score(2, 'assessed', 5)]);

        expect(mention(wrapper)).toContain('49,5 %');
    });

    it('shows 65 % (not 130 %) for an absence counted as zero with a bonus', () => {
        const wrapper = build({ counted: 13, possible: 20 }, withBonus);

        expect(mention(wrapper)).toContain('65,0 %');
        expect(wrapper.get('[data-testid="total-cell"]').text()).not.toContain(
            '130',
        );
    });

    it('shows 40 % for an absence counted as zero without a bonus', () => {
        expect(mention(build({ counted: 8, possible: 20 }))).toContain(
            '40,0 %',
        );
    });

    it('shows 80 % when the server leaves the absence out of the denominator', () => {
        expect(mention(build({ counted: 8, possible: 10 }))).toContain(
            '80,0 %',
        );
    });

    it('says there is no denominator instead of inventing a percentage', () => {
        const wrapper = build({ counted: 5, possible: 0 });

        expect(wrapper.find('[data-testid="total-mention"]').exists()).toBe(
            false,
        );
        expect(wrapper.get('[data-testid="total-percent-note"]').text()).toBe(
            '· — sem cotação avaliável',
        );
    });

    it('waits for the save before showing a percentage for an edited row', async () => {
        const wrapper = build({ counted: 8, possible: 20 });

        await wrapper.get('input[data-cell="0-0"]').setValue('9');

        expect(wrapper.find('[data-testid="total-mention"]').exists()).toBe(
            false,
        );
        expect(wrapper.get('[data-testid="total-percent-note"]').text()).toBe(
            '· — por guardar',
        );
    });

    it("says «não aplicável» and shows no percentage when the element is not the student's", () => {
        const wrapper = build({ applies: false, counted: null, possible: 0 });

        expect(wrapper.find('[data-testid="total-mention"]').exists()).toBe(
            false,
        );
        expect(wrapper.get('[data-testid="total-percent-note"]').text()).toBe(
            '· não aplicável',
        );
    });

    it.each([
        ['late_entry', 'Não aplicável — entrou depois'],
        ['left', 'Não aplicável — já tinha saído'],
        ['not_attending', 'Não aplicável — não frequentava a disciplina'],
    ])('names the reason the element does not apply (%s) beside the name and in the cells', (reason, label) => {
        const wrapper = build({ applies: false, counted: null, possible: 0, not_applicable_reason: reason }, [score(1, 'pending', null), score(2, 'pending', null)]);

        expect(wrapper.get('[data-testid="not-applicable-badge"]').text()).toBe(label);
        const cellSelects = wrapper.findAll('tbody tr select[aria-label^="Estado de"]').filter((select) => !select.attributes('aria-label')?.endsWith('toda a avaliação'));
        expect(cellSelects.length).toBeGreaterThan(0);
        cellSelects.forEach((select) => expect(select.attributes('title')).toBe(`${label}: este elemento não conta para este aluno.`));
    });

    it('does not total a bonus alone when the server has no denominator', () => {
        const wrapper = build({ counted: null, possible: 0 }, [
            score(1, 'absent', null),
            score(2, 'absent', null),
            score(3, 'assessed', 5),
        ]);

        expect(wrapper.get('[data-testid="total-cell"]').text().trim()).toBe(
            '—',
        );
    });

    it("keeps the engine's 0 % when absences count as zero and only the bonus is marked", () => {
        const wrapper = build({ counted: 0, possible: 20 }, [
            score(1, 'absent', null),
            score(2, 'absent', null),
            score(3, 'assessed', 5),
        ]);

        expect(mention(wrapper)).toContain('0,0 %');
    });

    // Ensaio de 31/12/2026 (ADR-0022): a pontuação mostra-se sobre a cotação aplicável — «8/10 · 80,0 %» —,
    // como em Resultados («8/10 pts»), e não «8/20 · 80,0 % sobre 10 pts avaliados». A cotação do elemento
    // fica no título. Nenhum número muda.
    it('shows the score over the applicable points when they differ from the element total, as Results does', () => {
        const differs = build({ counted: 8, possible: 10 });
        const points = differs.get('[data-testid="total-points"]');

        expect(points.text().replace(/\s+/g, '')).toBe('8/10');
        expect(points.attributes('title')).toContain('cotação do elemento: 20 pts');
        expect(mention(differs)).toContain('80,0 %');
        expect(mention(differs)).not.toContain('sobre');
        expect(differs.find('[data-testid="total-percent-note"]').exists()).toBe(false);

        const same = build({ counted: 8, possible: 20 });
        expect(same.get('[data-testid="total-points"]').text().replace(/\s+/g, '')).toBe('8/20');
        expect(same.get('[data-testid="total-points"]').attributes('title')).toBeUndefined();
    });

    it('shows nothing at all when every question is still to be marked', () => {
        const wrapper = build(null, []);

        expect(wrapper.get('[data-testid="total-cell"]').text().trim()).toBe(
            '—',
        );
    });

    const absent = [score(1, 'absent', null), score(2, 'absent', null)];
    const absentWithBonus = [...absent, score(3, 'assessed', 5)];
    const totalText = (wrapper: ReturnType<typeof build>) =>
        wrapper
            .get('[data-testid="total-cell"]')
            .text()
            .replace(/\s+/g, ' ')
            .trim();

    it.each([
        ['without a bonus', absent],
        ['with a bonus', absentWithBonus],
    ])(
        'says «Faltou and zero» when absences count as zero, %s',
        (_, scores) => {
            expect(
                totalText(
                    build({ counted: 0, possible: 20, absent: true }, scores),
                ),
            ).toContain('Faltou · 0,0 %');
        },
    );

    it.each([
        ['without a bonus', absent],
        ['with a bonus', absentWithBonus],
    ])('says only «Faltou» when the absences do not count, %s', (_, scores) => {
        const wrapper = build(
            { counted: null, possible: 0, absent: true },
            scores,
        );

        expect(totalText(wrapper)).toBe('Faltou');
        expect(wrapper.find('[data-testid="total-mention"]').exists()).toBe(
            false,
        );
    });

    it('keeps the normal percentage for a partial absence', () => {
        const wrapper = build({ counted: 8, possible: 20, absent: false });

        expect(wrapper.find('[data-testid="total-absent"]').exists()).toBe(
            false,
        );
        expect(mention(wrapper)).toContain('40,0 %');
    });

    it.each([
        ['with marks', [score(1, 'assessed', 8), score(2, 'assessed', 0)]],
        ['with marks above the maximum', [score(1, 'assessed', 10), score(2, 'assessed', 10), score(3, 'assessed', 5)]],
    ])('shows no total at all for a student the element does not cover, %s', (_, scores) => {
        const wrapper = build({ applies: false, counted: null, possible: 0, not_applicable_reason: 'late_entry' }, scores);

        expect(totalText(wrapper)).toBe('— · não aplicável');
        // The cells stay in sight — and say they do not count (Q1, pending decision): the value is kept.
        expect((wrapper.get('input[data-cell="0-0"]').element as HTMLInputElement).value).not.toBe('');
        const marker = wrapper.get('[data-testid="not-counted-marker"]');
        expect(marker.text()).toContain('não conta');
        expect(marker.attributes('title')).toBe('Este valor não conta: o elemento não se aplica a este aluno nesta data (entrou depois).');
        expect(wrapper.get('input[data-cell="0-0"]').attributes('aria-describedby')).toBe(marker.attributes('id'));
    });

    it('never marks «não conta» on a row the element covers', () => {
        const wrapper = build({ counted: 8, possible: 20 }, [score(1, 'assessed', 8), score(2, 'assessed', 0)]);

        expect(wrapper.find('[data-testid="not-counted-marker"]').exists()).toBe(false);
    });

    it('never says «Faltou» on a row still to be marked', () => {
        const wrapper = build({ counted: null, possible: 0, absent: false }, [score(1, 'pending', null), score(2, 'pending', null)]);

        expect(wrapper.get('tbody tr').text()).not.toContain('Faltou');
    });

    it('counts the 0 % of a full absence in the class mean of the total (D-6)', () => {
        // 60 %, 80 % and the 0 % of the absence: the mean is 46,7, so 60 % is above it. Without the 0 % the
        // mean would be 70 and 60 % would not be (as before D-6). Only the colour reference changes.
        const props = build({ counted: 12, possible: 20 }, [score(1, 'assessed', 6), score(2, 'assessed', 6)]).props() as any;
        const row = (id: number, name: string) => ({ ...props.students[0], enrollment_id: id, name });
        const figure = (counted: number, absent = false) => ({ counted, possible: 20, absent, groups: {} });
        const wrapper = mount(Grid, {
            props: {
                ...props,
                students: [row(1, 'Aluno Um'), row(2, 'Aluno Dois'), row(3, 'Aluno Três')],
                scores: [
                    score(1, 'assessed', 6),
                    score(2, 'assessed', 6),
                    { ...score(1, 'assessed', 8), enrollment_id: 2 },
                    { ...score(2, 'assessed', 8), enrollment_id: 2 },
                    { ...score(1, 'absent', null), enrollment_id: 3 },
                    { ...score(2, 'absent', null), enrollment_id: 3 },
                ],
                points: { '1': figure(12), '2': figure(16), '3': figure(0, true) },
            },
        });
        const mentions = wrapper.findAll('[data-testid="total-mention"]');

        expect(mentions[0].classes()).toContain('text-green-700');
        expect(mentions[1].classes()).toContain('text-green-700');
    });

    it('asks for no assessment in the blank cells of a row the element does not cover', () => {
        const wrapper = build({ applies: false, counted: null, possible: 0 }, [score(1, 'pending', null), score(2, 'pending', null)]);
        const row = wrapper.get('tbody tr');

        expect(row.findAll('.border-amber-400')).toHaveLength(0);
        expect(row.findAll('span[aria-hidden="true"]').map((span) => span.text())).not.toContain('Por avaliar');
    });

    it.each([
        ['not attending', { not_attending: true }, false, 'nenhum aluno da turma frequentava a disciplina nessa data'],
        ['enrolled later', { not_attending: false }, true, 'nenhum aluno da turma estava inscrito nessa data'],
    ])('says why the element applies to nobody: %s', (_, reason, joinedAfter, expected) => {
        const props = build({ applies: false, counted: null, possible: 0 }, []).props() as any;
        const wrapper = mount(Grid, {
            props: {
                ...props,
                instrument: { ...props.instrument, applicable_count: 0 },
                students: [{ ...props.students[0], joined_after_instrument: joinedAfter }],
                points: { '1': { applies: false, counted: null, possible: 0, groups: {}, ...reason } },
            },
        });

        expect(wrapper.text()).toContain(expected);
    });

    it('names every cause when nobody is covered, including who had already left', () => {
        const props = build({ applies: false, counted: null, possible: 0 }, []).props() as any;
        const row = (id: number, joinedAfter: boolean) => ({ ...props.students[0], enrollment_id: id, name: `Aluno ${id}`, joined_after_instrument: joinedAfter });
        const figure = (notAttending: boolean) => ({ applies: false, not_attending: notAttending, counted: null, possible: 0, groups: {} });
        const wrapper = mount(Grid, {
            props: {
                ...props,
                instrument: { ...props.instrument, applicable_count: 0 },
                students: [row(1, false), row(2, true), row(3, false)],
                points: { '1': figure(true), '2': figure(false), '3': figure(false) },
            },
        });

        expect(wrapper.text()).toContain('não frequentavam a disciplina, ainda não estavam inscritos ou já tinham saído da turma');
    });
});
