import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Grid from './Grid.vue';

const { post } = vi.hoisted(() => ({ post: vi.fn() }));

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
    router: { post, put: vi.fn() },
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

const items = [
    {
        id: 100,
        group_index: 0,
        code: 'Q1',
        label: 'Q1',
        points_possible: 10,
        is_bonus: false,
        domains: [],
    },
    {
        id: 101,
        group_index: 0,
        code: 'B',
        label: 'Criatividade',
        points_possible: 2,
        is_bonus: true,
        domains: [],
    },
];

const student = (id: number, name: string) => ({
    enrollment_id: id,
    name,
    photo_url: null,
    class_number: id,
    enrolled_on: '2026-01-01',
    is_late_entry: false,
    joined_after_instrument: false,
    accepts_scores: true,
});

function serverPoints() {
    const figure = (absent: boolean, counted: number) => ({
        applies: true,
        absent,
        absence_justified: false,
        counted,
        possible: 10,
        groups: {},
    });

    return { '1': figure(true, 0), '2': figure(false, 9) };
}

type Completion = {
    state: 'blocked' | 'bonus_only' | 'ready';
    mandatory_pending_students: number;
    bonus_pending_students: number;
    bonus_pending_cells: number;
    bonus_pending: {
        item_ulid: string;
        code: string;
        label: string | null;
        students: number;
        cells: number;
    }[];
    bonus_fingerprint: string | null;
};

type ScoreRow = {
    enrollment_id: number;
    instrument_item_id: number;
    result_state: string;
    points_earned: number | null;
    state_reason: string | null;
    lock_version: number;
};

const bonusOnly: Completion = {
    state: 'bonus_only',
    mandatory_pending_students: 0,
    bonus_pending_students: 2,
    bonus_pending_cells: 2,
    bonus_pending: [
        {
            item_ulid: 'b-ulid',
            code: 'B',
            label: 'Criatividade',
            students: 2,
            cells: 2,
        },
    ],
    bonus_fingerprint: 'f'.repeat(64),
};

type Extra = { points?: ReturnType<typeof serverPoints>; states?: { value: string; label: string; carries_value: boolean; resolves: boolean }[] };

function build(
    completion: Completion,
    instrumentExtra: Record<string, unknown> = {},
    scores: ScoreRow[] = [],
    extra: Extra = {},
) {
    return mount(Grid, {
        attachTo: document.body,
        props: {
            instrument: {
                ulid: 'i',
                title: 'Ficha',
                applied_on: '2026-10-20',
                status_label: 'Em correção',
                is_completed: false,
                can_complete: completion.state !== 'blocked',
                pending_count: 0,
                applicable_count: 2,
                completed_count: 0,
                completed_at: null,
                pending_students: [],
                status: 'applied',
                cancellation_reason: null,
                total_points: 10,
                class_label: '7.º A',
                class_ulid: 'c',
                period: '1.º Semestre',
                completion,
                ...instrumentExtra,
            },
            can_edit: true,
            groups: [{ ulid: 'g0', label: 'GRUPO I' }],
            items,
            students: [student(1, 'Aluno Um'), student(2, 'Aluno Dois')],
            scores:
                scores.length > 0
                    ? scores
                    : [
                          {
                              enrollment_id: 1,
                              instrument_item_id: 100,
                              result_state: 'assessed',
                              points_earned: 7,
                              state_reason: null,
                              lock_version: 1,
                          },
                          {
                              enrollment_id: 2,
                              instrument_item_id: 100,
                              result_state: 'assessed',
                              points_earned: 9,
                              state_reason: null,
                              lock_version: 1,
                          },
                      ],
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
            ...extra,
        },
    });
}

function completeButton(wrapper: ReturnType<typeof build>) {
    return wrapper
        .findAll('button')
        .find((button) => button.text().includes('Concluir correção'))!;
}

afterEach(() => {
    document.body.innerHTML = '';
    post.mockReset();
});

/** O aluno 1 faltou a tudo (faltas a zero); o aluno 2 só tem o bónus por preencher. */
const absentAndBonusOnly: ScoreRow[] = [
    {
        enrollment_id: 1,
        instrument_item_id: 100,
        result_state: 'absent',
        points_earned: null,
        state_reason: null,
        lock_version: 1,
    },
    {
        enrollment_id: 2,
        instrument_item_id: 100,
        result_state: 'assessed',
        points_earned: 9,
        state_reason: null,
        lock_version: 1,
    },
];

describe('instruments/Grid — ausência integral e só o bónus por preencher', () => {
    it('com tudo corrigido menos o bónus diz que só falta o bónus, e não «1 questão por corrigir» nem «Por avaliar»', () => {
        const wrapper = build(bonusOnly, {}, absentAndBonusOnly, {
            points: serverPoints(),
        });
        const row = wrapper.findAll('tbody tr')[1];

        expect(row.get('[data-testid="total-partial"]').text()).toBe(
            '9 pontos obtidos · falta só o bónus',
        );
        expect(row.text()).toContain('Falta o bónus');
        expect(row.text()).not.toContain('1 questão por corrigir');
        wrapper.unmount();
    });

    it('a ausência mantém o sinal «▼» quando fica abaixo do limiar', () => {
        const wrapper = build(bonusOnly, {}, absentAndBonusOnly, {
            points: serverPoints(),
        });
        const total = wrapper
            .findAll('tbody tr')[0]
            .get('[data-testid="total-absent"]')
            .text();

        expect(total).toContain('Faltou');
        expect(total).toContain('▼');
        wrapper.unmount();
    });

    it('«Voltar à correção» e Ctrl+↓ não param na célula de bónus de quem faltou a tudo', async () => {
        vi.useFakeTimers();
        const wrapper = build(bonusOnly, {}, absentAndBonusOnly, {
            points: serverPoints(),
        });
        await completeButton(wrapper).trigger('click');
        await flushPromises();

        const back = [...document.body.querySelectorAll('button')].find(
            (button) => button.textContent?.includes('Voltar à correção'),
        )!;
        back.click();
        await flushPromises();
        vi.advanceTimersByTime(100);

        expect(
            (document.activeElement as HTMLElement | null)?.getAttribute(
                'data-cell',
            ),
        ).toBe('1-1');

        await wrapper
            .get('input[data-cell="1-1"]')
            .trigger('keydown', { key: 'ArrowUp', ctrlKey: true });
        expect(
            (document.activeElement as HTMLElement | null)?.getAttribute(
                'data-cell',
            ),
        ).toBe('1-1');
        vi.useRealTimers();
        wrapper.unmount();
    });

    it('o diálogo diz que as células de quem faltou a tudo ou não está abrangido ficam vazias', async () => {
        const wrapper = build(bonusOnly);
        await completeButton(wrapper).trigger('click');
        await flushPromises();

        const text = document.body
            .querySelector('[data-testid="bonus-completion-dialog"]')!
            .textContent!.replace(/\s+/g, ' ');
        expect(text).toContain(
            'as de quem faltou a tudo ou não está abrangido por este elemento ficam vazias',
        );
        wrapper.unmount();
    });
});

// DEC-G.4 (A10): sem nenhuma questão normal com pontos possíveis, o bónus em branco não se aplica — a
// linha não diz «Falta o bónus» nem «Por avaliar», como a conclusão da correção já não o pede.
describe('instruments/Grid — bónus de quem não tem questões normais com pontos', () => {
    it('um dispensado com o bónus em branco não fica «por avaliar»', () => {
        const rows: ScoreRow[] = [
            absentAndBonusOnly[0],
            { ...absentAndBonusOnly[1], result_state: 'exempt', points_earned: null },
        ];
        const states = [
            { value: 'pending', label: 'Por avaliar', carries_value: false, resolves: false },
            { value: 'assessed', label: 'Classificado', carries_value: true, resolves: true },
            { value: 'absent', label: 'Ausente', carries_value: false, resolves: true },
            { value: 'exempt', label: 'Dispensado', carries_value: false, resolves: true },
        ];
        const wrapper = build(bonusOnly, {}, rows, { points: serverPoints(), states } as Extra);
        const row = wrapper.findAll('tbody tr')[1];

        expect(row.text()).not.toContain('Falta o bónus');
        expect(row.findAll('span.rounded').map((badge) => badge.text())).not.toContain('Por avaliar');
        wrapper.unmount();
    });
});
