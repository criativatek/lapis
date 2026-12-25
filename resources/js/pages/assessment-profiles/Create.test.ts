import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Create from './Create.vue';

// A ajuda contextual não interessa aqui e depende de rotas geradas (Wayfinder).
vi.mock('@/components/ContextualHelp.vue', () => ({ default: { render: () => null } }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    usePage: () => ({ props: {} }),
    useForm: (data: Record<string, unknown>) =>
        reactive({ ...data, errors: {}, processing: false, submit: vi.fn(), post: vi.fn(), reset: vi.fn(), clearErrors: vi.fn() }),
}));

const subjects = [
    { id: 1, label: 'Matemática' },
    { id: 2, label: 'Português' },
];

function mountPage(classContext: { class_label: string; subject_id: number } | null) {
    return mount(Create, {
        props: { academicYears: [], subjects: subjects as never, scales: [], classContext },
    });
}

function subjectSelect(wrapper: ReturnType<typeof mountPage>): HTMLSelectElement {
    return wrapper.get('#subject_id').element as HTMLSelectElement;
}

describe('assessment-profiles/Create — a disciplina da turma de origem', () => {
    it('vem pré-preenchida, visível e editável', async () => {
        const wrapper = mountPage({ class_label: '7.º B', subject_id: 2 });

        expect(subjectSelect(wrapper).selectedOptions[0].textContent?.trim()).toBe('Português');
        expect(subjectSelect(wrapper).disabled).toBe(false);
        expect(wrapper.get('[data-test="subject-hint"]').text()).toBe('Preenchida a partir da turma 7.º B. Pode ser alterada.');

        await wrapper.get('#subject_id').setValue(1);

        expect(subjectSelect(wrapper).selectedOptions[0].textContent?.trim()).toBe('Matemática');
        expect(wrapper.find('[data-test="subject-hint"]').exists()).toBe(false);
    });

    it('sem turma de origem, com várias disciplinas, não escolhe nenhuma', () => {
        const wrapper = mountPage(null);

        expect(subjectSelect(wrapper).selectedOptions[0].textContent?.trim()).toBe('Escolher…');
        expect(wrapper.find('[data-test="subject-hint"]').exists()).toBe(false);
    });

    it('uma disciplina que não está nas opções não se escolhe', () => {
        const wrapper = mountPage({ class_label: '7.º B', subject_id: 99 });

        expect(subjectSelect(wrapper).selectedOptions[0].textContent?.trim()).toBe('Escolher…');
        expect(wrapper.find('[data-test="subject-hint"]').exists()).toBe(false);
    });
});
