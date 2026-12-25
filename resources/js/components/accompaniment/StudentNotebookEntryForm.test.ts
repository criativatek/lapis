import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import type { NotebookEntry, NotebookFormOptions } from '@/lib/studentNotebook';
import StudentNotebookEntryForm from './StudentNotebookEntryForm.vue';

const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[] }));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        const initial = { ...data };
        const form: Record<string, unknown> = reactive({ ...data, errors: {}, processing: false });
        form.post = vi.fn((_url: string, options: { onSuccess?: () => void }) => options.onSuccess?.());
        form.put = vi.fn();
        form.reset = vi.fn((...fields: string[]) => {
            for (const field of fields) {
                form[field] = initial[field];
            }
        });
        mocks.forms.push(form);

        return form;
    },
}));

function options(overrides: Partial<NotebookFormOptions> = {}): NotebookFormOptions {
    return {
        kinds: [
            { value: 'achievement', label: 'Conquista' },
            { value: 'difficulty', label: 'Dificuldade' },
        ],
        scopes: [
            { value: 'private', label: 'Só eu', description: 'Só fica visível para si.' },
            { value: 'accompaniment', label: 'Equipa de acompanhamento', description: 'Para si e para quem acompanha hoje o aluno.' },
            { value: 'student_teachers', label: 'Professores do aluno', description: 'Para si, para os professores das turmas atuais do aluno e para quem o acompanha hoje.' },
        ],
        contexts: [
            { value: 'class:turma-1', label: '7.º A · Português' },
            { value: 'general', label: 'Geral' },
        ],
        default_scope: 'student_teachers',
        today: '2026-10-15',
        max_length: 1000,
        ...overrides,
    };
}

function entry(overrides: Partial<NotebookEntry> = {}): NotebookEntry {
    return {
        ulid: 'ent-1',
        kind: 'difficulty',
        kind_label: 'Dificuldade',
        body: 'Teve dificuldade em organizar o caderno.',
        occurred_on: '2026-10-01',
        context: 'accompaniment',
        context_label: 'Acompanhamento · Apoio direto',
        scope: 'accompaniment',
        scope_label: 'Equipa de acompanhamento',
        author: 'Docente Fictício',
        is_own: true,
        edited: false,
        can_edit: false,
        can_narrow: true,
        can_delete: true,
        context_token: 'accompaniment:acc-1',
        lock_version: 2,
        ...overrides,
    };
}

describe('StudentNotebookEntryForm', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('starts from today, the first context and the author’s last scope, with one tap per kind and scope', async () => {
        const wrapper = mount(StudentNotebookEntryForm, { props: { options: options(), action: '/acompanhamento/alunos/stu-1/caderneta', method: 'post' } });
        const form = mocks.forms[0];

        expect(form.occurred_on).toBe('2026-10-15');
        expect(form.context).toBe('class:turma-1');
        expect(form.scope).toBe('student_teachers');
        expect(wrapper.find('[data-testid="notebook-scope-description"]').text()).toContain('professores das turmas atuais');

        await wrapper.find('[data-testid="notebook-kind-difficulty"] input').setValue(true);
        await wrapper.find('[data-testid="notebook-scope-private"] input').setValue(true);
        await wrapper.find('[data-testid="notebook-body"]').setValue('Resolveu sozinho o problema.');

        expect(form.kind).toBe('difficulty');
        expect(form.scope).toBe('private');
        expect(wrapper.find('[data-testid="notebook-date"]').attributes('max')).toBe('2026-10-15');
        // Os alvos de toque têm pelo menos 44 px.
        expect(wrapper.find('[data-testid="notebook-kind-difficulty"] span').classes()).toContain('min-h-11');
        expect(wrapper.find('[data-testid="notebook-scope-private"] span').classes()).toContain('min-h-11');
    });

    it('says when nobody accompanies the student today and the team scope stays with the author for now', async () => {
        const wrapper = mount(StudentNotebookEntryForm, { props: { options: options({ accompanied: false }), action: '/x', method: 'post' } });

        await wrapper.find('[data-testid="notebook-scope-accompaniment"] input').setValue(true);

        expect(wrapper.find('[data-testid="notebook-scope-description"]').text()).toContain('Ninguém acompanha hoje este aluno');
    });

    it('keeps the scope after saving and clears only the text, the kind and the date', async () => {
        const wrapper = mount(StudentNotebookEntryForm, { props: { options: options(), action: '/x', method: 'post' } });
        const form = mocks.forms[0];
        form.scope = 'accompaniment';
        form.body = 'Texto';
        form.kind = 'achievement';

        await wrapper.find('form').trigger('submit');

        expect(form.post).toHaveBeenCalledWith('/x', expect.anything());
        expect(form.body).toBe('');
        expect(form.kind).toBe('');
        expect(form.scope).toBe('accompaniment');
        expect(wrapper.emitted('saved')).toHaveLength(1);
    });

    it('in narrow mode offers only the current scope and the narrower ones, and keeps the old context available', () => {
        const wrapper = mount(StudentNotebookEntryForm, {
            props: { options: options({ contexts: [] }), action: '/x/ent-1', method: 'put', entry: entry(), mode: 'narrow' },
        });

        expect(wrapper.find('[data-testid="notebook-scope-private"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="notebook-scope-accompaniment"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="notebook-scope-student_teachers"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="notebook-body"]').exists()).toBe(false);
        expect(mocks.forms[0].context).toBe('accompaniment:acc-1');
        expect(mocks.forms[0].lock_version).toBe(2);
    });

    it('in full edit mode lists the entry’s own context even if it is no longer one of today’s', () => {
        const wrapper = mount(StudentNotebookEntryForm, {
            props: { options: options(), action: '/x/ent-1', method: 'put', entry: entry({ can_edit: true }), mode: 'full' },
        });

        const labels = wrapper.findAll('[data-testid="notebook-context"] option').map((option) => option.text());
        expect(labels[0]).toBe('Acompanhamento · Apoio direto (atual)');
        expect(labels).toContain('Geral');
    });
});
