import { mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import AccompanimentBlock from './AccompanimentBlock.vue';
import type { AccompanimentNoticeRow } from './AccompanimentBlock.vue';

function row(overrides: Partial<AccompanimentNoticeRow> = {}): AccompanimentNoticeRow {
    return {
        professional: 'Profissional Fictícia',
        responsibility_label: 'Apoio direto',
        starts_on: '2026-09-14',
        shared_note: null,
        ...overrides,
    };
}

describe('AccompanimentBlock', () => {
    it('says that the student is accompanied, by whom, with which responsibility and since when', () => {
        const wrapper = mount(AccompanimentBlock, { props: { accompaniments: [row()] } });

        expect(wrapper.text()).toContain('Acompanhamento');
        expect(wrapper.text()).toContain('Profissional Fictícia');
        expect(wrapper.text()).toContain('Apoio direto');
        expect(wrapper.text()).toContain('desde 14/09/2026');
    });

    it('shows the shared note when the professional wrote one, labelled as shared with the class teachers', () => {
        const wrapper = mount(AccompanimentBlock, {
            props: { accompaniments: [row({ shared_note: 'Funciona melhor com instruções curtas.' })] },
        });

        expect(wrapper.text()).toContain('Informação partilhada com os professores da turma');
        expect(wrapper.text()).toContain('Funciona melhor com instruções curtas.');
    });

    it('shows no note block at all when nothing was shared', () => {
        const wrapper = mount(AccompanimentBlock, { props: { accompaniments: [row()] } });

        expect(wrapper.text()).not.toContain('Informação partilhada');
    });

    it('renders nothing when nobody accompanies the student', () => {
        const wrapper = mount(AccompanimentBlock, { props: { accompaniments: [] } });

        expect(wrapper.find('[data-testid="accompaniment-block"]').exists()).toBe(false);
    });

    it('lists several accompanying professionals', () => {
        const wrapper = mount(AccompanimentBlock, {
            props: { accompaniments: [row(), row({ professional: 'Outra Profissional', responsibility_label: 'Tutoria' })] },
        });

        expect(wrapper.findAll('li')).toHaveLength(2);
        expect(wrapper.text()).toContain('Tutoria');
    });
});
