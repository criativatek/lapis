import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import NotebookEntryForm from './NotebookEntryForm.vue';

/**
 * O caderno da turma é sobre a turma como grupo. O que se escreve sobre UM aluno
 * tem lugar próprio — os Registos ou o Caderno do aluno —, e o formulário diz-o
 * de forma discreta, sem mudar onde nem como se guarda (decisão do responsável).
 */
describe('classes/partials/NotebookEntryForm — orientação para observações individuais', () => {
    function form() {
        return mount(NotebookEntryForm, {
            props: { idPrefix: 'novo', saving: false, title: '', body: '' },
            attachTo: document.body,
        });
    }

    it('orienta para os Registos ou o Caderno do aluno', () => {
        const hint = form().get('[data-testid="notebook-individual-hint"]');

        expect(hint.text()).toBe(
            'Utilize este espaço para registos gerais da turma. Para observações individuais sobre um aluno, utilize os Registos ou o Caderno do aluno.',
        );
    });

    it('a orientação é lida com o campo do registo', () => {
        const wrapper = form();

        expect(wrapper.get('textarea').attributes('aria-describedby')).toBe('novo-body-hint');
        expect(wrapper.find('#novo-body-hint').exists()).toBe(true);
    });
});
