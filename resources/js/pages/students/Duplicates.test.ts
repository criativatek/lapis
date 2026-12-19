import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Duplicates from './Duplicates.vue';
import type { DuplicatePair, StudentCard } from './Duplicates.vue';

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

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
    router: { get: mocks.get, post: mocks.post },
}));

const card = (
    ulid: string,
    name: string | null,
    classes: string[] = [],
): StudentCard => ({ ulid, pseudonym: `AL-${ulid}`, name, classes });

const pair: DuplicatePair = {
    likeness: 'same',
    a: card('a1', 'Aluno Fictício', ['7.º A']),
    b: card('b1', 'Aluno Fictício', []),
    keep: 'a1',
};

describe('students/Duplicates', () => {
    beforeEach(() => {
        mocks.get.mockClear();
        mocks.post.mockClear();
    });

    it('waits for the deferred pairs without blocking the page', () => {
        const wrapper = mount(Duplicates, { props: { q: '', results: [] } });

        expect(
            wrapper.find('[data-testid="duplicates-loading"]').exists(),
        ).toBe(true);
    });

    it('shows only identification, pseudonym and turmas, and suggests the richer record to keep', () => {
        const wrapper = mount(Duplicates, {
            props: {
                q: '',
                results: [],
                duplicates: { pairs: [pair], truncated: false },
            },
        });
        const text = wrapper.get('[data-testid="duplicate-pair"]').text();

        expect(text).toContain('Aluno Fictício');
        expect(text).toContain('Código AL-a1');
        expect(text).toContain('7.º A');
        expect(text).toContain('Sem turmas');
        expect(
            wrapper.get('[data-testid="duplicate-review"]').attributes('href'),
        ).toBe('/alunos-duplicados/rever?keep=a1&absorb=b1');
    });

    it('never merges from the list: «são alunos diferentes» only records the decision', async () => {
        const wrapper = mount(Duplicates, {
            props: {
                q: '',
                results: [],
                duplicates: { pairs: [pair], truncated: false },
            },
        });

        await wrapper
            .get('[data-testid="duplicate-distinct"]')
            .trigger('click');

        expect(mocks.post).toHaveBeenCalledWith(
            '/alunos-duplicados/diferentes',
            { keep: 'a1', absorb: 'b1' },
            expect.anything(),
        );
        expect(mocks.post).not.toHaveBeenCalledWith(
            '/alunos-duplicados/unir',
            expect.anything(),
            expect.anything(),
        );
    });

    it('groups connected suggestions without repeating records or inventing a comparison', () => {
        const third: StudentCard = { ...card('c1', 'Outro nome fictício', ['7.º C (Concluído)']), enrollment_state: 'historical' };
        const wrapper = mount(Duplicates, {
            props: {
                q: '',
                results: [],
                duplicates: {
                    pairs: [pair, { a: pair.b, b: third, keep: 'b1', likeness: 'similar' }],
                    truncated: false,
                },
            },
        });

        expect(wrapper.findAll('[data-testid="duplicate-pair"]')).toHaveLength(1);
        expect(wrapper.findAll('[data-testid="duplicate-card"]')).toHaveLength(3);
        expect(wrapper.findAll('[data-testid="duplicate-comparison"]')).toHaveLength(2);
        expect(wrapper.findAll('[data-testid="duplicate-review"]').map((link) => link.attributes('href'))).toEqual([
            '/alunos-duplicados/rever?keep=a1&absorb=b1',
            '/alunos-duplicados/rever?keep=b1&absorb=c1',
        ]);
        expect(wrapper.text()).toContain('Sem inscrição ativa · histórico: 7.º C (Concluído)');
        expect(mocks.post).not.toHaveBeenCalled();
    });

    it('says when the list is incomplete', () => {
        const wrapper = mount(Duplicates, {
            props: {
                q: '',
                results: [],
                duplicates: { pairs: [pair], truncated: true },
            },
        });

        expect(
            wrapper.find('[data-testid="duplicates-truncated"]').exists(),
        ).toBe(true);
    });

    it('chooses exactly two records by hand', async () => {
        const wrapper = mount(Duplicates, {
            props: {
                q: 'ana',
                results: [
                    card('x1', 'Ana A'),
                    card('x2', 'Ana B'),
                    card('x3', 'Ana C'),
                ],
            },
        });
        const review = wrapper.get('[data-testid="duplicates-review-chosen"]');

        expect(review.attributes('disabled')).toBeDefined();

        await wrapper
            .get('[data-testid="duplicates-choose-x1"]')
            .setValue(true);
        await wrapper
            .get('[data-testid="duplicates-choose-x2"]')
            .setValue(true);

        expect(
            wrapper
                .get('[data-testid="duplicates-choose-x3"]')
                .attributes('disabled'),
        ).toBeDefined();
        expect(review.attributes('disabled')).toBeUndefined();

        await review.trigger('click');
        expect(mocks.get).toHaveBeenCalledWith('/alunos-duplicados/rever', {
            keep: 'x1',
            absorb: 'x2',
        });
    });

    it('keeps the chosen record across searches', async () => {
        const wrapper = mount(Duplicates, {
            props: { q: 'ana', results: [card('x1', 'Ana A')] },
        });

        await wrapper
            .get('[data-testid="duplicates-choose-x1"]')
            .setValue(true);
        await wrapper.setProps({ q: 'al-', results: [card('x9', null)] });
        await wrapper
            .get('[data-testid="duplicates-choose-x9"]')
            .setValue(true);

        expect(
            wrapper.get('[data-testid="duplicates-chosen"]').text(),
        ).toContain('Ana A');

        await wrapper
            .get('[data-testid="duplicates-review-chosen"]')
            .trigger('click');
        expect(mocks.get).toHaveBeenLastCalledWith('/alunos-duplicados/rever', {
            keep: 'x1',
            absorb: 'x9',
        });
    });
});
