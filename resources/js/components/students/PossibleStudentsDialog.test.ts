import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import PossibleStudentsDialog from './PossibleStudentsDialog.vue';

// O diálogo real teleporta para fora da árvore; aqui renderiza-se inline, e só enquanto está aberto.
vi.mock('@/components/ui/dialog', () => {
    const passthrough = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });

    return {
        Dialog: defineComponent({
            props: { open: { type: Boolean, default: false } },
            setup: (props, { slots }) => () => (props.open ? h('div', slots.default?.()) : null),
        }),
        DialogContent: passthrough,
        DialogDescription: passthrough,
        DialogFooter: passthrough,
        DialogHeader: passthrough,
        DialogTitle: passthrough,
    };
});

const wrappers: VueWrapper[] = [];

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

const student = {
    ulid: '01ARZ3NDEKTSV4RRFFQ69G5FAV',
    name: 'Maria João Silva',
    pseudonym: 'ALU-AB12',
    process_number: '4512',
    origins: [{ label: '8.º A', class_number: 3 }],
    accompanied: true,
    already_in_class: false,
    likeness: 'similar' as const,
};

function mountDialog(candidates = [student], extra: { canUse?: boolean } = {}) {
    const wrapper = mount(PossibleStudentsDialog, { props: { open: true, candidates, ...extra } });
    wrappers.push(wrapper);

    return wrapper;
}

describe('PossibleStudentsDialog', () => {
    it('says that a similar student already exists and shows what identifies each candidate', () => {
        const text = mountDialog().text();

        expect(text).toContain('Já existe um aluno parecido');
        expect(text).toContain('Maria João Silva');
        expect(text).toContain('ALU-AB12');
        expect(text).toContain('8.º A — n.º 3');
        expect(text).toContain('Acompanha-o em EE/Inclusão');
    });

    it('lets the teacher use the existing student or say it is another one', async () => {
        const wrapper = mountDialog();
        const buttons = wrapper.findAll('button');

        await buttons.find((button) => button.text().includes('Usar este aluno'))!.trigger('click');
        await buttons.find((button) => button.text().includes('É outro aluno: criar novo'))!.trigger('click');

        expect(wrapper.emitted('use')![0]).toEqual([student]);
        expect(wrapper.emitted('create-new')).toHaveLength(1);
    });

    it('does not offer to use a student who is already in the class', () => {
        const wrapper = mountDialog([{ ...student, already_in_class: true }]);

        expect(wrapper.text()).toContain('Este aluno já está nesta turma.');
        expect(wrapper.text()).not.toContain('Usar este aluno');
        expect(wrapper.text()).toContain('É outro aluno: criar novo');
    });

    it('does not offer to use the student during a support session, but still lets one create a new one', () => {
        const wrapper = mountDialog([student], { canUse: false });

        expect(wrapper.text()).toContain('Maria João Silva');
        expect(wrapper.text()).not.toContain('Usar este aluno');
        expect(wrapper.text()).toContain('É outro aluno: criar novo');
        // O texto não manda usar o aluno que o ecrã já não oferece.
        expect(wrapper.text()).not.toContain('use o aluno que já existe');
        expect(wrapper.text()).toContain('Numa sessão de suporte técnico não é possível usar o aluno que já existe');
    });

    it('during a support session, does not say the teacher must add a student who is already in the class', () => {
        const wrapper = mountDialog([{ ...student, already_in_class: true }], { canUse: false });
        const description = wrapper.get('[data-test="possible-students-cannot-use"]').text();

        expect(description).toContain('Se for o mesmo, já está nesta turma: não crie outro.');
        expect(description).not.toContain('acrescentar');
        expect(description).toContain('Se é outro aluno, crie um novo.');
    });

    it('during a support session, with a student not yet in the class, says only the teacher can add them', () => {
        const wrapper = mountDialog([student, { ...student, ulid: 'other', already_in_class: true }], { canUse: false });
        const description = wrapper.get('[data-test="possible-students-cannot-use"]').text();

        expect(description).toContain('se ainda não estiver nesta turma, só o professor o pode acrescentar');
        expect(description).not.toContain('use o aluno que já existe');
    });

    it('outside a support session, the text still says to use the existing student', () => {
        const wrapper = mountDialog([student]);

        expect(wrapper.text()).toContain('use o aluno que já existe');
        expect(wrapper.text()).not.toContain('sessão de suporte técnico');
    });
});
