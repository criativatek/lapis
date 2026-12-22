import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    usePage: () => ({ url: '/subjects', props: {} }),
    useForm: (data: Record<string, unknown>) => ({ ...data, errors: {}, processing: false, reset: vi.fn(), clearErrors: vi.fn(), defaults: vi.fn(), post: vi.fn(), put: vi.fn() }),
}));

const subject = { ulid: 's1', name: 'Português', code: 'PORT', in_use: false };

function mountPage(props: Record<string, unknown> = {}) {
    return mount(Index, { props: { subjects: [], canManage: true, ...props } });
}

describe('subjects/Index — primeiro contacto', () => {
    it('o estado vazio tem uma ação: «Adicionar a primeira disciplina»', () => {
        const wrapper = mountPage();

        expect(wrapper.text()).toContain('Ainda não há disciplinas.');
        expect(wrapper.get('[data-test="add-first-subject"]').text()).toContain('Adicionar a primeira disciplina');
    });

    it('quem não gere o catálogo não vê a ação e lê quem o gere', () => {
        const wrapper = mountPage({ canManage: false });

        expect(wrapper.find('[data-test="add-first-subject"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('criadas pelo responsável');
    });

    it('mostra a ajuda contextual do artigo existente', () => {
        const wrapper = mountPage({ helpArticles: [{ id: 'subjects.manage', title: 'Gerir disciplinas', summary: 'Criar e editar disciplinas.' }] });

        expect(wrapper.text()).toContain('Gerir disciplinas');
    });

    it('depois da primeira disciplina e sem turmas, oferece «Criar a primeira turma →»', () => {
        const wrapper = mountPage({ subjects: [subject], canCreateClass: true, hasClasses: false });
        const link = wrapper.get('[data-test="next-step-class"] a');

        expect(link.text()).toBe('Criar a primeira turma →');
        expect(link.attributes('href')).toBe('/classes/create');
    });

    it('a linha apaga-se sozinha com turmas, sem disciplinas ou sem permissão', () => {
        expect(mountPage({ subjects: [subject], canCreateClass: true, hasClasses: true }).find('[data-test="next-step-class"]').exists()).toBe(false);
        expect(mountPage({ subjects: [], canCreateClass: true, hasClasses: false }).find('[data-test="next-step-class"]').exists()).toBe(false);
        expect(mountPage({ subjects: [subject], canCreateClass: false, hasClasses: false }).find('[data-test="next-step-class"]').exists()).toBe(false);
    });
});
