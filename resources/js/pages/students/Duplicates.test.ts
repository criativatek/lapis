import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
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

describe('students/Duplicates — registos repetidos sem turma nem dados', () => {
    const item = (n: number) => ({
        absorbed: card(`e${n}`, 'Aluno Fictício', []),
        kept: card(`k${n}`, 'Aluno Fictício', ['7.º A']),
    });

    function mountRedundant(count = 2) {
        return mount(Duplicates, {
            props: {
                q: '',
                results: [],
                redundant: {
                    items: Array.from({ length: count }, (_, i) => item(i + 1)),
                    truncated: false,
                    limit: 200,
                },
            },
            attachTo: document.body,
        });
    }

    beforeEach(() => {
        mocks.post.mockClear();
    });

    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('shows nothing when there is no such record', () => {
        const wrapper = mount(Duplicates, {
            props: {
                q: '',
                results: [],
                redundant: { items: [], truncated: false, limit: 200 },
            },
        });

        expect(wrapper.find('[data-testid="redundant-section"]').exists()).toBe(
            false,
        );
    });

    it('lists each record with what is erased and what stays, all checked, after the pairs to review one by one', () => {
        const wrapper = mountRedundant();
        const text = wrapper.get('[data-testid="redundant-section"]').text();

        expect(text).toContain('registos repetidos sem turma nem dados');
        expect(text).toContain('Apaga-se por união o código AL-e1');
        expect(text).toContain('fica o código AL-k1');
        expect(text).toContain('7.º A');
        expect(text).toContain('Nada a transferir');
        expect(wrapper.get('[data-testid="redundant-merge"]').text()).toBe(
            'Unir os selecionados (2)',
        );
        expect(
            (
                wrapper.get('[data-testid="redundant-check-e1"]')
                    .element as HTMLInputElement
            ).checked,
        ).toBe(true);
        expect(
            wrapper
                .get('[aria-labelledby="duplicates-suggested"]')
                .element.compareDocumentPosition(
                    wrapper.get('[data-testid="redundant-section"]').element,
                ) & Node.DOCUMENT_POSITION_FOLLOWING,
        ).toBeTruthy();
    });

    it('asks for an explicit confirmation and sends nothing while it asks', async () => {
        const wrapper = mountRedundant();

        await wrapper.get('[data-testid="redundant-merge"]').trigger('click');
        await nextTick();

        expect(document.body.textContent).toContain('não se desfaz neste ecrã');
        expect(mocks.post).not.toHaveBeenCalled();

        document.body
            .querySelector<HTMLButtonElement>('[data-testid="redundant-cancel"]')
            ?.click();
        await nextTick();

        expect(mocks.post).not.toHaveBeenCalled();
    });

    it('posts only the checked records, with the confirmation, after the dialog is confirmed', async () => {
        const wrapper = mountRedundant(3);

        await wrapper.get('[data-testid="redundant-check-e2"]').setValue(false);
        expect(wrapper.get('[data-testid="redundant-merge"]').text()).toBe(
            'Unir os selecionados (2)',
        );

        await wrapper.get('[data-testid="redundant-merge"]').trigger('click');
        await nextTick();
        document.body
            .querySelector<HTMLButtonElement>('[data-testid="redundant-confirm"]')
            ?.click();
        await nextTick();

        expect(mocks.post).toHaveBeenCalledWith(
            '/alunos-duplicados/regularizar',
            { students: ['e1', 'e3'], confirmed: true },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('disables the action when nothing is checked', async () => {
        const wrapper = mountRedundant(1);

        await wrapper.get('[data-testid="redundant-check-e1"]').setValue(false);

        expect(
            wrapper
                .get('[data-testid="redundant-merge"]')
                .attributes('disabled'),
        ).toBeDefined();
    });
    it('explains what does not enter, by reason, with the recommended sequence, even when none is eligible', () => {
        const wrapper = mount(Duplicates, {
            props: {
                q: '',
                results: [],
                redundant: {
                    items: [],
                    truncated: false,
                    limit: 200,
                    excluded: {
                        waiting_pairs: 4,
                        own_attributes: 2,
                        marked: 0,
                        no_twin: 0,
                    },
                },
            },
        });
        const text = wrapper.get('[data-testid="redundant-section"]').text();

        expect(text).toContain('6 ficha(s) sem turma nem dados não entram');
        expect(
            wrapper.get('[data-testid="redundant-excluded-waiting"]').text(),
        ).toContain('4 aguardam que una primeiro');
        expect(
            wrapper.get('[data-testid="redundant-excluded-own"]').text(),
        ).toContain('2 têm fotografia');
        // O par com n.º de processo diferente não é sugerido: o aviso leva à escolha manual.
        expect(
            wrapper
                .get('[data-testid="redundant-excluded-own-manual"]')
                .attributes('href'),
        ).toBe('#duplicates-manual');
        expect(
            wrapper.get('[data-testid="redundant-sequence"]').text(),
        ).toContain('1) una primeiro os pares da secção 1');
        expect(
            wrapper
                .get('[data-testid="redundant-sequence"] a')
                .attributes('href'),
        ).toBe('#duplicates-suggested');
        expect(wrapper.find('[data-testid="redundant-none-eligible"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="redundant-merge"]').exists()).toBe(false);
    });

    it('shows the note above the eligible list when some do and some do not enter', () => {
        const wrapper = mount(Duplicates, {
            props: {
                q: '',
                results: [],
                redundant: {
                    items: [item(1)],
                    truncated: false,
                    limit: 200,
                    excluded: {
                        waiting_pairs: 1,
                        own_attributes: 0,
                        marked: 0,
                        no_twin: 0,
                    },
                },
            },
        });

        expect(wrapper.find('[data-testid="redundant-excluded"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="redundant-merge"]').exists()).toBe(true);
    });
});

describe('students/Duplicates — ordem de resolução', () => {
    const owner = card('k1', 'Maria Fictícia', ['7.º A']);
    const empties = ['e1', 'e2', 'e3'].map((id) => card(id, 'Maria Fictícia', []));
    const second = card('k2', 'Maria Fictícia', ['7.º B']);
    const pairOf = (a: StudentCard, b: StudentCard): DuplicatePair => ({
        likeness: 'same',
        a,
        b,
        keep: a.ulid,
    });

    // Um aluno com 2 fichas com turma e 2 vazias: 6 pares, 1 a rever.
    const bigGroup: DuplicatePair[] = [
        pairOf(owner, second),
        pairOf(owner, empties[0]),
        pairOf(owner, empties[1]),
        pairOf(second, empties[0]),
        pairOf(second, empties[1]),
        pairOf(empties[0], empties[1]),
    ];
    // Um aluno com 1 ficha com turma e 1 vazia elegível: só pares do lote.
    const lone = card('k9', 'Rui Fictício', ['8.º A']);
    const loneEmpty = card('e9', 'Rui Fictício', []);
    const onlyBatch = pairOf(lone, loneEmpty);

    const redundant = (waiting: string[] = ['e2']) => ({
        items: [
            { absorbed: empties[0], kept: owner },
            { absorbed: loneEmpty, kept: lone },
        ],
        truncated: false,
        limit: 200,
        waiting,
    });

    function mountOrdered(redundantProp: ReturnType<typeof redundant> | null = redundant()) {
        return mount(Duplicates, {
            props: {
                q: '',
                results: [],
                duplicates: { pairs: [...bigGroup, onlyBatch], truncated: false },
                ...(redundantProp ? { redundant: redundantProp } : {}),
            },
        });
    }

    it('orders the sections: review one by one, then the batch, then the other pairs, then manual', () => {
        const wrapper = mountOrdered();
        const html = wrapper.html();
        const at = (needle: string) => html.indexOf(needle);

        expect(wrapper.get('#duplicates-suggested').text()).toBe('1. Rever um a um');
        expect(wrapper.get('#duplicates-redundant').text()).toContain('2. Regularizar em conjunto');
        expect(at('id="duplicates-suggested"')).toBeLessThan(at('id="duplicates-redundant"'));
        expect(at('id="duplicates-redundant"')).toBeLessThan(at('id="duplicates-others"'));
        expect(at('id="duplicates-others"')).toBeLessThan(at('id="duplicates-manual"'));
    });

    it('shows only the pair to review and keeps every record visible', () => {
        const wrapper = mountOrdered();
        const list = wrapper.get('[data-testid="duplicates-list"]');

        // Só o grupo com um par a rever está na secção 1.
        expect(list.findAll('[data-testid="duplicate-pair"]')).toHaveLength(1);
        // As 4 fichas (2 com turma, 2 vazias) continuam listadas, uma vez cada.
        const cards = list.findAll('[data-testid="duplicate-card"]');

        expect(cards).toHaveLength(4);
        expect(cards.map((c) => c.text()).join(' ')).toContain('AL-e1');
        expect(cards.map((c) => c.text()).join(' ')).toContain('AL-e2');
        expect(cards.map((c) => c.text()).join(' ')).toContain('AL-k1');
        expect(cards.map((c) => c.text()).join(' ')).toContain('AL-k2');
        expect(list.findAll('[data-testid="duplicate-comparison"]')).toHaveLength(1);
        expect(list.get('[data-testid="duplicate-review"]').attributes('href')).toBe(
            '/alunos-duplicados/rever?keep=k1&absorb=k2',
        );
        expect(list.get('[data-testid="duplicate-collapsed-note"]').text()).toContain(
            '2 ficha(s) sem turma nem dados deste aluno resolvem-se no lote',
        );
    });

    it('expands the hidden pairs: the button count equals the pairs shown, and they stay usable', async () => {
        const wrapper = mountOrdered();
        const button = wrapper.get('[data-testid="duplicate-expand"]');

        expect(button.text()).toBe('Mostrar todos os pares (6)');
        expect(button.classes()).toContain('min-h-11');

        await button.trigger('click');

        const list = wrapper.get('[data-testid="duplicates-list"]');
        const comparisons = list.findAll('[data-testid="duplicate-comparison"]');

        expect(comparisons).toHaveLength(6);
        expect(list.findAll('[data-testid="duplicate-card"]')).toHaveLength(4);
        expect(list.findAll('[data-testid="duplicate-review"]')).toHaveLength(6);
        expect(
            list.findAll('[data-testid="duplicate-review"]')[1].attributes('href'),
        ).toBe('/alunos-duplicados/rever?keep=k1&absorb=e1');

        await list.findAll('[data-testid="duplicate-distinct"]')[2].trigger('click');

        expect(mocks.post).toHaveBeenCalledWith(
            '/alunos-duplicados/diferentes',
            { keep: 'k1', absorb: 'e2' },
            expect.anything(),
        );

        await wrapper.get('[data-testid="duplicate-expand"]').trigger('click');

        expect(list.findAll('[data-testid="duplicate-comparison"]')).toHaveLength(1);
    });

    it('puts groups with only batch pairs in a collapsed final section, still reachable', async () => {
        const wrapper = mountOrdered();
        const others = wrapper.get('[data-testid="duplicates-others"]');

        expect(others.text()).toContain('Outros pares sugeridos (1)');
        expect(others.find('[data-testid="duplicate-pair"]').exists()).toBe(false);

        await others.get('[data-testid="duplicates-others-toggle"]').trigger('click');

        expect(others.findAll('[data-testid="duplicate-pair"]')).toHaveLength(1);
        expect(others.findAll('[data-testid="duplicate-card"]')).toHaveLength(2);
        expect(others.get('[data-testid="duplicate-review"]').attributes('href')).toBe(
            '/alunos-duplicados/rever?keep=k9&absorb=e9',
        );
        expect(others.find('[data-testid="duplicate-distinct"]').exists()).toBe(true);
    });

    it('hides nothing while the batch has not arrived', () => {
        const wrapper = mountOrdered(null);

        expect(wrapper.find('[data-testid="duplicates-others"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="duplicate-expand"]').exists()).toBe(false);
        expect(wrapper.findAll('[data-testid="duplicate-pair"]')).toHaveLength(2);
        expect(wrapper.findAll('[data-testid="duplicate-comparison"]')).toHaveLength(7);
        expect(wrapper.get('#duplicates-suggested').text()).toBe('Sugestões');
    });

    it('treats the waiting records as empty too, even though they are not in the batch', () => {
        const wrapper = mountOrdered(redundant([]));

        // Sem e2 em «waiting», os pares com e2 (e sem e1) passam a rever: k1/k2, k1/e2, k2/e2.
        expect(
            wrapper.get('[data-testid="duplicates-list"]').findAll('[data-testid="duplicate-comparison"]'),
        ).toHaveLength(3);
    });
});
