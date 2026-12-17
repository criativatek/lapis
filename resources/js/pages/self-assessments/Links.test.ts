import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { resetHistoryRestorationForTests, startHistoryRestorationTracking } from '@/lib/historyRestoration';
import Links from './Links.vue';

const post = vi.fn();
const remove = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ setup: (_, { slots }) => () => h('a', slots.default?.()) }),
    router: { post: (...args: unknown[]) => post(...args), delete: (...args: unknown[]) => remove(...args) },
    usePage: () => ({ props: { errors: {} } }),
}));

const card = (code: string) => ({ code, url: `https://exemplo.test/auto#${code.replace('-', '')}`, qr: 'data:image/svg+xml;base64,AAAA', valid_until: '22/12/2026, 10:00' });

type Row = Record<string, unknown>;

function row(number: number, overrides: Row = {}): Row {
    return { enrollment_ulid: `e${number}`, name: `Aluno ${number}`, class_number: number, state: 'pending', access: 'active', card: card(`ABCD-${String(number).padStart(4, '2')}`), ...overrides };
}

function mountWith(rows: Row[], canManage = true) {
    return mount(Links, {
        props: {
            schoolClass: { ulid: 'c', label: '7.º A', subject: 'Português' },
            period: { ulid: 'p', label: '1.º Período' },
            canManage,
            entryAddress: 'exemplo.test/auto',
            rows: rows as never,
        },
    });
}

describe('self-assessments/Links', () => {
    beforeEach(() => {
        post.mockClear();
        window.print = vi.fn();
    });

    it('never offers to copy or print everybody’s links together', () => {
        const text = mountWith([row(1), row(2)]).text();

        expect(text).not.toContain('Copiar tudo');
        expect(text).not.toMatch(/projet|Teams/i);
        expect(text).toContain('Copiar ligação pessoal');
    });

    it('lays 28 cards out on three sheets of at most ten', () => {
        const wrapper = mountWith(Array.from({ length: 28 }, (_, index) => row(index + 1)));

        const sheets = wrapper.findAll('[data-test="card-sheet"]');
        expect(sheets.map((sheet) => sheet.findAll('[data-test="access-card"]').length)).toEqual([10, 10, 8]);
        const first = sheets[0].get('[data-test="access-card"]').text();
        expect(first).toContain('N.º 1 · Aluno 1');
        expect(first).toContain('7.º A · Português · 1.º Período');
        expect(first).toContain('exemplo.test/auto');
        expect(first).toContain('ABCD-2221');
        expect(first).toContain('Válido até 22/12/2026, 10:00');
        expect(first).toContain('Este cartão é só teu. Não o partilhes nem fotografes.');
    });

    it('prints only who has not answered, or only one student', async () => {
        const wrapper = mountWith([row(1, { state: 'answered' }), row(2), row(3, { state: 'reopened' })]);

        await wrapper.get('[data-test="print-unanswered"]').trigger('click');
        await vi.waitFor(() => expect(window.print).toHaveBeenCalled());
        expect(wrapper.findAll('[data-test="access-card"]').map((card) => card.text().slice(0, 5))).toHaveLength(2);

        window.dispatchEvent(new Event('afterprint'));
        await wrapper.vm.$nextTick();
        expect(wrapper.findAll('[data-test="access-card"]')).toHaveLength(3);
    });

    it('offers to reopen only an answered self-assessment, and to reissue only the others', () => {
        const rows = mountWith([row(1, { state: 'answered' }), row(2)]).findAll('[data-test="student-row"]');

        expect(rows[0].text()).toContain('Reabrir');
        expect(rows[0].text()).not.toContain('Anular e reemitir');
        expect(rows[1].text()).toContain('Anular e reemitir');
        expect(rows[1].text()).not.toContain('Reabrir');
    });

    it('issues the missing cards', async () => {
        const wrapper = mountWith([row(1, { card: null, access: 'none' })]);

        await wrapper.get('[data-test="issue-cards"]').trigger('click');

        expect(post).toHaveBeenCalledWith('/classes/c/self-assessments/p/cards', {}, expect.anything());
    });

    it('shows only the states to somebody who may only consult', () => {
        const wrapper = mountWith([row(1, { card: null })], false);

        expect(wrapper.find('[data-test="consultation-only"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="issue-cards"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="access-card"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Copiar ligação');
    });
});

describe('self-assessments/Links — brought back by the browser', () => {
    it('shows no code and asks the server again', () => {
        const reload = vi.fn();
        vi.stubGlobal('location', { ...window.location, reload });
        startHistoryRestorationTracking();
        window.dispatchEvent(new PopStateEvent('popstate'));

        const wrapper = mountWith([row(1)]);

        expect(reload).toHaveBeenCalledOnce();
        expect(wrapper.text()).not.toContain('ABCD-');
        expect(wrapper.find('[data-test="access-card"]').exists()).toBe(false);

        wrapper.unmount();
        resetHistoryRestorationForTests();
        vi.unstubAllGlobals();
    });
});
