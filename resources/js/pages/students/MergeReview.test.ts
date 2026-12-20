import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import MergeReview from './MergeReview.vue';
import type { MergePlan, ReviewCard } from './MergeReview.vue';

const mocks = vi.hoisted(() => ({
    forms: [] as Record<string, unknown>[],
    errors: {} as Record<string, string>,
}));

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
    usePage: () => ({ props: { errors: mocks.errors } }),
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            post: vi.fn(),
        });
        mocks.forms.push(form);

        return form;
    },
}));

const card = (
    ulid: string,
    name: string | null,
    overrides: Partial<ReviewCard> = {},
): ReviewCard => ({
    ulid,
    pseudonym: `AL-${ulid}`,
    name,
    process_number: null,
    birth_date: null,
    has_photo: false,
    classes: [],
    counts: { classes: 0, accompaniments: 2, measures: 1 },
    has_profile: false,
    ...overrides,
});

const plan = (overrides: Partial<MergePlan> = {}): MergePlan => ({
    kept: card('keep1', 'Aluno Fictício Completo', {
        classes: [
            { label: '7.º A', status: 'active', enrolled_on: '2026-09-14' },
        ],
    }),
    absorbed: card('gone1', 'Aluno Fictício'),
    identity: {
        name_choice: true,
        process_number: 'none',
        birth_date: 'none',
        photo: 'none',
    },
    blockers: [],
    attention: [],
    notes: [],
    suggestedName: 'kept',
    signature: 'a'.repeat(64),
    ...overrides,
});

describe('students/MergeReview', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
        mocks.errors = {};
    });

    it('shows each record side by side with counts and no content', () => {
        const wrapper = mount(MergeReview, { props: { plan: plan() } });

        expect(wrapper.get('[data-testid="merge-card-kept"]').text()).toContain(
            'Registo que se mantém',
        );
        expect(
            wrapper.get('[data-testid="merge-card-absorbed"]').text(),
        ).toContain('Registo que se absorve');
        expect(
            wrapper
                .get('[data-testid="merge-count-kept-accompaniments"]')
                .text(),
        ).toBe('2');
        expect(wrapper.get('[data-testid="merge-card-kept"]').text()).toContain(
            '7.º A',
        );
    });

    it('offers the name choice only when both have a name, with the fuller one suggested', () => {
        const wrapper = mount(MergeReview, { props: { plan: plan() } });

        expect(
            (
                wrapper.get('[data-testid="merge-name-kept"]')
                    .element as HTMLInputElement
            ).checked,
        ).toBe(true);
        expect(wrapper.get('[data-testid="merge-identity"]').text()).toContain(
            'o mais completo',
        );

        const single = mount(MergeReview, {
            props: {
                plan: plan({
                    identity: {
                        name_choice: false,
                        process_number: 'none',
                        birth_date: 'none',
                        photo: 'none',
                    },
                }),
            },
        });

        expect(single.find('[data-testid="merge-name-kept"]').exists()).toBe(
            false,
        );
    });

    it('says which code stays and what a conflict does', () => {
        const wrapper = mount(MergeReview, {
            props: {
                plan: plan({
                    identity: {
                        name_choice: true,
                        process_number: 'conflict',
                        birth_date: 'filled',
                        photo: 'both',
                    },
                }),
            },
        });
        const text = wrapper.get('[data-testid="merge-identity"]').text();

        expect(text).toContain('O código do aluno que fica é AL-keep1');
        expect(text).toContain('A data de nascimento preenche-se');
        expect(text).toContain('Os dois têm fotografia. Qual fica?');
        expect(text).toContain(
            'Os n.os de processo são diferentes. Qual fica?',
        );
    });

    it('explains that the pedagogical information is gathered in the student that stays', () => {
        const wrapper = mount(MergeReview, { props: { plan: plan() } });
        const text = wrapper.get('[data-testid="merge-explainer"]').text();

        expect(text).toContain('identidade que permanece');
        expect(text).toContain('reunida no aluno que fica');
    });

    it('does not submit while a divergence has no choice, then sends the choices', async () => {
        const wrapper = mount(MergeReview, {
            props: {
                plan: plan({
                    identity: {
                        name_choice: false,
                        process_number: 'conflict',
                        birth_date: 'none',
                        photo: 'both',
                    },
                }),
            },
        });
        const form = mocks.forms.at(-1)!;

        expect(
            wrapper.get('[data-testid="merge-submit"]').attributes('disabled'),
        ).toBeDefined();
        await wrapper.get('form').trigger('submit');
        expect(form.post).not.toHaveBeenCalled();

        await wrapper
            .get('[data-testid="merge-choice-process_number_from-absorbed"]')
            .setValue(true);
        await wrapper
            .get('[data-testid="merge-choice-photo_from-kept"]')
            .setValue(true);
        await wrapper.get('form').trigger('submit');

        expect(form.process_number_from).toBe('absorbed');
        expect(form.photo_from).toBe('kept');
        expect(form.post).toHaveBeenCalledWith('/alunos-duplicados/unir');
    });

    it('asks for an explicit action and says it cannot be undone here', async () => {
        const wrapper = mount(MergeReview, { props: { plan: plan() } });

        expect(
            wrapper.get('[data-testid="merge-irreversible"]').text(),
        ).toContain('não pode ser desfeito neste ecrã');
        expect(wrapper.get('[data-testid="merge-submit"]').text()).toBe(
            'Unir os dois registos',
        );

        await wrapper.get('form').trigger('submit');

        const form = mocks.forms.at(-1)!;
        expect(form.post).toHaveBeenCalledWith('/alunos-duplicados/unir');
        expect(form.signature).toBe('a'.repeat(64));
    });

    it('blocks the merge while something prevents it, and lists what', async () => {
        const wrapper = mount(MergeReview, {
            props: {
                plan: plan({
                    blockers: [
                        'Na turma «7.º A» os dois registos têm história.',
                    ],
                }),
            },
        });

        expect(wrapper.get('[data-testid="merge-blockers"]').text()).toContain(
            '7.º A',
        );
        expect(
            wrapper.get('[data-testid="merge-submit"]').attributes('disabled'),
        ).toBeDefined();

        await wrapper.get('form').trigger('submit');
        expect(mocks.forms.at(-1)!.post).not.toHaveBeenCalled();
    });

    it('shows what needs attention and the server refusal', () => {
        mocks.errors = { merge: 'Os dados destes alunos mudaram.' };
        const wrapper = mount(MergeReview, {
            props: {
                plan: plan({ attention: ['Os dois têm perfil pedagógico.'] }),
            },
        });

        expect(wrapper.get('[data-testid="merge-attention"]').text()).toContain(
            'perfil pedagógico',
        );
        expect(wrapper.get('[data-testid="merge-error"]').text()).toContain(
            'mudaram',
        );
    });

    it('confirms with the recalculated signature after a refusal', async () => {
        const wrapper = mount(MergeReview, { props: { plan: plan() } });

        await wrapper.setProps({ plan: plan({ signature: 'nova' }) });

        expect(mocks.forms.at(-1)!.signature).toBe('nova');
    });

    it('lets the user keep the other record instead', () => {
        const wrapper = mount(MergeReview, { props: { plan: plan() } });

        expect(
            wrapper.get('[data-testid="merge-swap"]').attributes('href'),
        ).toBe('/alunos-duplicados/rever?keep=gone1&absorb=keep1');
    });
});

describe('students/MergeReview — o que passa e que nada se perde', () => {
    it('lists, by kind of data, what passes to the kept record', () => {
        const wrapper = mount(MergeReview, {
            props: {
                plan: plan({
                    moved: {
                        enrollments: 1,
                        accompaniments: 2,
                        interventions: 3,
                        reports: 0,
                    },
                }),
            },
        });
        const text = wrapper.get('[data-testid="merge-moved"]').text();

        expect(text).toContain('Inscrições em turmas');
        expect(
            wrapper.get('[data-testid="merge-moved-accompaniments"]').text(),
        ).toBe('2');
        expect(
            wrapper.get('[data-testid="merge-moved-interventions"]').text(),
        ).toBe('3');
        expect(
            wrapper.find('[data-testid="merge-moved-reports"]').exists(),
        ).toBe(false);
        expect(text).toContain('Nada se perde');
    });

    it('says there is nothing to transfer when the absorbed record is empty', () => {
        const wrapper = mount(MergeReview, {
            props: { plan: plan({ moved: {} }) },
        });

        expect(wrapper.get('[data-testid="merge-moved"]').text()).toContain(
            'não há nada a transferir',
        );
    });
});
