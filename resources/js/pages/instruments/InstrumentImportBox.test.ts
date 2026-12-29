import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import InstrumentImportBox from './InstrumentImportBox.vue';

const own = {
    ulid: 'own-1',
    title: 'O meu teste',
    class_label: '7.º B',
    applied_on: '2026-10-01',
};
const shared = {
    share_ulid: 'share-1',
    title: 'Teste da colega',
    shared_by_name: 'Colega Fictícia',
    subject_label: 'Português',
};

describe('InstrumentImportBox', () => {
    it('o seletor tem nome acessível: a etiqueta está associada a ele', () => {
        const wrapper = mount(InstrumentImportBox, {
            props: { instruments: [] },
        });

        const select = wrapper.get('[data-testid="import-select"]');
        const label = wrapper.get('label');

        expect(select.attributes('id')).toBeTruthy();
        expect(label.attributes('for')).toBe(select.attributes('id'));
        expect(label.text()).toBe('Importar de outro elemento de avaliação');
    });

    it('sem partilhas fica como era: sem grupos nem aviso', () => {
        const wrapper = mount(InstrumentImportBox, {
            props: { instruments: [own] },
        });

        expect(wrapper.findAll('optgroup')).toHaveLength(0);
        expect(wrapper.get('[data-testid="import-apply"]').text()).toBe(
            'Importar questões',
        );
    });

    it('com partilhas, mostra-as numa secção própria, sem a turma do colega', () => {
        const wrapper = mount(InstrumentImportBox, {
            props: { instruments: [own], shared: [shared] },
        });

        const group = wrapper.get('[data-testid="import-shared-group"]');
        expect(group.attributes('label')).toBe('Partilhados comigo');
        expect(group.get('option').attributes('value')).toBe(
            'partilha:share-1',
        );
        expect(group.text()).toBe(
            'Teste da colega · Português · partilhado por Colega Fictícia',
        );
    });

    it('escolher um partilhado muda o botão para «Copiar para esta turma» e diz o que é copiado', async () => {
        const wrapper = mount(InstrumentImportBox, {
            props: { instruments: [own], shared: [shared], modelValue: null },
        });

        await wrapper
            .get('[data-testid="import-select"]')
            .setValue('partilha:share-1');
        await wrapper.setProps({ modelValue: 'partilha:share-1' });

        expect(wrapper.get('[data-testid="import-apply"]').text()).toBe(
            'Copiar para esta turma',
        );
        expect(
            wrapper.get('[data-testid="import-shared-help"]').text(),
        ).toContain('nenhum dado de alunos');
        await wrapper.get('[data-testid="import-apply"]').trigger('click');
        expect(wrapper.emitted('import')).toHaveLength(1);
    });
    it('junto ao rótulo diz quantos elementos foram partilhados, sem repetir a lista', async () => {
        const none = mount(InstrumentImportBox, {
            props: { instruments: [own] },
        });
        expect(none.find('[data-testid="import-shared-count"]').exists()).toBe(
            false,
        );
        expect(
            none
                .get('[data-testid="import-select"]')
                .attributes('aria-describedby'),
        ).toBeUndefined();

        const one = mount(InstrumentImportBox, {
            props: { instruments: [own], shared: [shared] },
        });
        expect(one.get('[data-testid="import-shared-count"]').text()).toBe(
            '1 elemento partilhado consigo',
        );
        expect(one.get('label').text()).toBe(
            'Importar de outro elemento de avaliação',
        );
        // A indicação é a descrição acessível do seletor.
        const count = one.get('[data-testid="import-shared-count"]');
        expect(count.attributes('id')).toBeTruthy();
        expect(
            one
                .get('[data-testid="import-select"]')
                .attributes('aria-describedby'),
        ).toBe(count.attributes('id'));

        const two = mount(InstrumentImportBox, {
            props: {
                instruments: [],
                shared: [shared, { ...shared, share_ulid: 'share-2' }],
            },
        });
        expect(two.get('[data-testid="import-shared-count"]').text()).toBe(
            '2 elementos partilhados consigo',
        );
    });
});
