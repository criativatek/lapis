import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { SynthesisSection } from '@/lib/syntheses';
import Synthesis from './Synthesis.vue';
import type { Props } from './Synthesis.vue';

const mocks = vi.hoisted(() => ({ router: { put: vi.fn(), post: vi.fn(), delete: vi.fn() } }));

vi.mock('@inertiajs/vue3', () => ({
    router: mocks.router,
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    usePage: () => ({ props: {}, url: '/acompanhamento/sinteses/syn-1' }),
}));

function section(overrides: Partial<SynthesisSection> = {}): SynthesisSection {
    return {
        ulid: 'sec-1',
        key: 'synthesis_interventions',
        heading: 'Intervenção realizada',
        included: true,
        body: 'Foram registadas 6 sessões: 3 realizadas.\n\nNas 3 sessões realizadas, o aluno esteve presente em 3.',
        edited: false,
        can_restore: false,
        tables: [{ caption: 'Sessões no intervalo', headers: ['Sessões', 'N.º'], rows: [['Registadas', '6']] }],
        ...overrides,
    };
}

function props(overrides: Partial<Props> = {}): Props {
    return {
        synthesis: {
            ulid: 'syn-1',
            title: 'Síntese de avaliação · 14/09/2026 a 15/10/2026',
            status: 'draft',
            status_label: 'Rascunho',
            scope_label: '14/09/2026 a 15/10/2026',
            author: 'Docente Fictício',
            is_own: true,
            created_at: '2026-10-15T10:00:00+01:00',
            finalized_at: null,
            based_on: null,
        },
        student: { ulid: 'stu-1', identification: 'A. B.', href: '/acompanhamento/alunos/stu-1' },
        sections: [section()],
        can: { update: true, finalize: true, delete: true, derive: true, export: true },
        area: { organization: false },
        ...overrides,
    };
}

describe('accompaniment/Synthesis', () => {
    beforeEach(() => {
        vi.clearAllMocks();
    });

    it('shows the recorded facts beside an editable text in a draft', async () => {
        const wrapper = mount(Synthesis, { props: props() });

        expect(wrapper.get('[data-head]').attributes('data-head')).toBe('Síntese de avaliação');
        expect(wrapper.get('[data-testid="synthesis-facts"]').text()).toContain('Registadas');
        expect(wrapper.get('[data-testid="synthesis-facts"]').text()).toContain('6');
        expect(wrapper.get('[data-testid="synthesis-draft-note"]').text()).toContain('sem conclusões');

        const textarea = wrapper.get<HTMLTextAreaElement>('[data-testid="synthesis-body"]');
        expect(textarea.element.value).toContain('Foram registadas 6 sessões');

        await textarea.setValue('O meu texto.');
        await wrapper.get('[data-testid="synthesis-save"]').trigger('click');

        expect(mocks.router.put).toHaveBeenCalledWith('/acompanhamento/sinteses/syn-1/seccoes/sec-1', { body: 'O meu texto.' }, expect.anything());
    });

    it('offers finalize, export and delete to the author of a draft, and asks before finalizing', async () => {
        const confirm = vi.spyOn(window, 'confirm').mockReturnValue(true);
        const wrapper = mount(Synthesis, { props: props() });

        expect(wrapper.get('[data-testid="synthesis-pdf"]').attributes('href')).toBe('/acompanhamento/sinteses/syn-1/pdf');
        expect(wrapper.get('[data-testid="synthesis-docx"]').attributes('href')).toBe('/acompanhamento/sinteses/syn-1/word');
        expect(wrapper.find('[data-testid="synthesis-derive"]').exists()).toBe(false);

        await wrapper.get('[data-testid="synthesis-finalize"]').trigger('click');

        expect(confirm).toHaveBeenCalled();
        expect(mocks.router.post).toHaveBeenCalledWith('/acompanhamento/sinteses/syn-1/finalizar', {}, expect.anything());
        confirm.mockRestore();
    });

    it('reads a finalized synthesis as text, with no editing, and offers a new version', async () => {
        const wrapper = mount(Synthesis, {
            props: props({
                synthesis: { ...props().synthesis, status: 'finalized', status_label: 'Finalizado', finalized_at: '2026-10-15T10:00:00+01:00' },
                sections: [section({ ulid: null })],
                can: { update: false, finalize: false, delete: false, derive: true, export: true },
            }),
        });

        expect(wrapper.find('[data-testid="synthesis-body"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="synthesis-finalize"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="synthesis-draft-note"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="synthesis-text"]').findAll('p')).toHaveLength(2);

        await wrapper.get('[data-testid="synthesis-derive"]').trigger('click');
        expect(mocks.router.post).toHaveBeenCalledWith('/acompanhamento/sinteses/syn-1/derivar');
    });

    it('lets another professional who accompanies read and export a draft without editing it', () => {
        const wrapper = mount(Synthesis, {
            props: props({
                synthesis: { ...props().synthesis, author: 'Colega Fictícia', is_own: false },
                can: { update: false, finalize: false, delete: false, derive: true, export: true },
            }),
        });

        expect(wrapper.find('[data-testid="synthesis-body"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="synthesis-regenerate"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="synthesis-pdf"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Autor: Colega Fictícia');
    });

    it('opens a finalized synthesis read-only to its author after the accompaniment ended, with no way back to the student page', () => {
        const wrapper = mount(Synthesis, {
            props: props({
                synthesis: { ...props().synthesis, status: 'finalized', status_label: 'Finalizado', finalized_at: '2026-10-15T10:00:00+01:00' },
                student: { ulid: 'stu-1', identification: 'A. B.', href: null },
                readOnlyNote: 'Já não acompanha este aluno: a síntese fica para consulta, só de leitura.',
                sections: [section({ ulid: null })],
                can: { update: false, finalize: false, delete: false, derive: false, export: true },
            }),
        });

        expect(wrapper.get('[data-testid="synthesis-read-only"]').text()).toContain('Já não acompanha este aluno');
        expect(wrapper.text()).not.toContain('Voltar ao aluno');
        expect(wrapper.find('[data-testid="synthesis-derive"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="synthesis-body"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="synthesis-pdf"]').exists()).toBe(true);
    });

    it('keeps a draft of an ended accompaniment read-only, offering only to delete it', () => {
        const wrapper = mount(Synthesis, {
            props: props({
                readOnlyNote: 'O acompanhamento em que preparou este rascunho terminou: fica só de leitura.',
                can: { update: false, finalize: false, delete: true, derive: false, export: true },
            }),
        });

        expect(wrapper.get('[data-testid="synthesis-read-only"]').text()).toContain('terminou');
        expect(wrapper.find('[data-testid="synthesis-draft-note"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="synthesis-body"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="synthesis-finalize"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="synthesis-delete"]').exists()).toBe(true);
    });

    it('offers to restore the composed text of an edited section', async () => {
        const wrapper = mount(Synthesis, { props: props({ sections: [section({ edited: true, can_restore: true })] }) });

        expect(wrapper.text()).toContain('(editado por si)');
        await wrapper.get('[data-testid="synthesis-restore"]').trigger('click');

        expect(mocks.router.post).toHaveBeenCalledWith('/acompanhamento/sinteses/syn-1/seccoes/sec-1/restaurar', {}, expect.anything());
    });
});
