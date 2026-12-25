import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { NotebookEntry } from '@/lib/studentNotebook';
import StudentNotebook from './StudentNotebook.vue';
import type { Props } from './StudentNotebook.vue';

const mocks = vi.hoisted(() => ({ get: vi.fn(), destroy: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { get: mocks.get, delete: mocks.destroy },
    useForm: (data: Record<string, unknown>) => reactive({ ...data, errors: {}, processing: false, post: vi.fn(), put: vi.fn(), reset: vi.fn() }),
}));

function entry(overrides: Partial<NotebookEntry> = {}): NotebookEntry {
    return {
        ulid: 'ent-1',
        kind: 'achievement',
        kind_label: 'Conquista',
        body: 'Leu sem ajuda.',
        occurred_on: '2026-10-14',
        context: 'class',
        context_label: '7.º A · Português',
        scope: 'student_teachers',
        scope_label: 'Professores do aluno',
        author: 'Professora Fictícia',
        is_own: false,
        edited: false,
        can_edit: false,
        can_narrow: false,
        can_delete: false,
        ...overrides,
    };
}

function props(overrides: Partial<Props> = {}): Props {
    return {
        student: { ulid: 'stu-1', identification: 'Aluno Fictício Um' },
        entries: { data: [entry()], links: [], total: 1 },
        filters: { tipo: '', autor: '', contexto: '' },
        filterOptions: {
            kinds: [{ value: 'achievement', label: 'Conquista' }],
            authors: [{ value: 'abc', label: 'Professora Fictícia' }],
            contexts: [{ value: 'turma-1', label: '7.º A · Português' }],
        },
        totalEntries: 1,
        form: {
            kinds: [{ value: 'achievement', label: 'Conquista' }],
            scopes: [{ value: 'private', label: 'Só eu', description: 'Só fica visível para si.' }],
            contexts: [{ value: 'general', label: 'Geral' }],
            default_scope: 'private',
            today: '2026-10-15',
            max_length: 1000,
        },
        can: { write: true, change: true },
        backHref: '/acompanhamento/alunos/stu-1',
        ...overrides,
    };
}

describe('accompaniment/StudentNotebook', () => {
    beforeEach(() => {
        mocks.get.mockReset();
        mocks.destroy.mockReset();
    });

    it('never puts the student in the page title and shows author, date, context and scope of each entry', () => {
        const wrapper = mount(StudentNotebook, { props: props() });

        expect(wrapper.find('[data-head]').attributes('data-head')).toBe('Caderneta pedagógica');
        const row = wrapper.find('[data-testid="notebook-entry"]');
        expect(row.text()).toContain('Conquista');
        expect(row.text()).toContain('14/10/2026');
        expect(row.find('[data-testid="notebook-entry-scope"]').text()).toBe('Professores do aluno');
        expect(row.find('[data-testid="notebook-entry-meta"]').text()).toContain('Professora Fictícia · 7.º A · Português');
        // O registo de outra pessoa não tem ações.
        expect(row.find('[data-testid="notebook-entry-edit"]').exists()).toBe(false);
        expect(row.find('[data-testid="notebook-entry-delete"]').exists()).toBe(false);
        expect(wrapper.find('#novo-registo').exists()).toBe(true);
    });

    it('filters by kind, author and context through the server', async () => {
        const wrapper = mount(StudentNotebook, { props: props() });

        await wrapper.find('#filter-author').setValue('abc');

        expect(mocks.get).toHaveBeenCalledWith(
            '/acompanhamento/alunos/stu-1/caderneta',
            { tipo: undefined, autor: 'abc', contexto: undefined },
            expect.objectContaining({ preserveState: true }),
        );
    });

    it('lets an author who no longer works with the student only narrow or delete their own entries', () => {
        const wrapper = mount(StudentNotebook, {
            props: props({
                can: { write: false, change: true },
                entries: { data: [entry({ is_own: true, author: 'Docente Fictício', can_narrow: true, can_delete: true, scope: 'accompaniment', context_token: 'general', lock_version: 0 })], links: [], total: 1 },
            }),
        });

        expect(wrapper.find('#novo-registo').exists()).toBe(false);
        expect(wrapper.find('[data-testid="notebook-read-only"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="notebook-entry-edit"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="notebook-entry-narrow"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="notebook-entry-delete"]').exists()).toBe(true);
    });

    it('tells an empty notebook from a filter with no results', () => {
        expect(mount(StudentNotebook, { props: props({ entries: { data: [], links: [], total: 0 }, totalEntries: 0 }) }).find('[data-testid="notebook-empty"]').exists()).toBe(true);
        expect(
            mount(StudentNotebook, { props: props({ entries: { data: [], links: [], total: 0 }, filters: { tipo: 'difficulty', autor: '', contexto: '' } }) })
                .find('[data-testid="notebook-no-results"]')
                .exists(),
        ).toBe(true);
    });
});
