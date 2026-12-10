import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { NotebookSummary } from '@/lib/studentNotebook';
import StudentNotebookSummary from './StudentNotebookSummary.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

function summary(overrides: Partial<NotebookSummary> = {}): NotebookSummary {
    return {
        count: 7,
        latest: [
            {
                ulid: 'ent-1',
                kind: 'achievement',
                kind_label: 'Conquista',
                body: 'Leu o texto em voz alta sem ajuda.',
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
            },
        ],
        href: '/acompanhamento/alunos/stu-1/caderneta',
        can_write: true,
        ...overrides,
    };
}

describe('StudentNotebookSummary', () => {
    it('shows the latest entries with kind, date, author and scope, and the two doors', () => {
        const wrapper = mount(StudentNotebookSummary, { props: { notebook: summary(), variant: 'section' } });

        const row = wrapper.find('[data-testid="student-notebook-latest"]');
        expect(row.text()).toContain('Conquista');
        expect(row.text()).toContain('14/10/2026');
        expect(row.text()).toContain('Professora Fictícia');
        expect(row.text()).toContain('Professores do aluno');
        expect(wrapper.find('[data-testid="student-notebook-new"]').attributes('href')).toBe('/acompanhamento/alunos/stu-1/caderneta#novo-registo');
        expect(wrapper.find('[data-testid="student-notebook-open"]').text()).toContain('(7)');
        expect(wrapper.find('[data-testid="student-notebook-new"]').classes()).toContain('min-h-11');
    });

    it('hides «Novo registo» from who no longer writes, and says when there is nothing to read', () => {
        const wrapper = mount(StudentNotebookSummary, { props: { notebook: summary({ latest: [], count: 0, can_write: false }) } });

        expect(wrapper.find('[data-testid="student-notebook-new"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="student-notebook-empty"]').exists()).toBe(true);
    });
});
