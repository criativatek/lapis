import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import ClassReadingEmptyState from './ClassReadingEmptyState.vue';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
    usePage: () => page,
}));

function mountState(
    props: { hasPeriods: boolean; attendingOnly?: boolean },
    classAccess: Record<string, boolean> | null = null,
) {
    page.props = { classAccess };

    return mount(ClassReadingEmptyState, {
        props: { classUlid: 'cls-1', ...props },
    });
}

describe('ClassReadingEmptyState', () => {
    it('sem períodos, encaminha para os anos letivos', () => {
        const wrapper = mountState({ hasPeriods: false });

        expect(wrapper.text()).toContain('ainda não tem períodos');
        expect(wrapper.get('a').attributes('href')).toBe('/academic-years');
    });

    it('sem alunos, encaminha para a turma', () => {
        const wrapper = mountState({ hasPeriods: true });

        expect(wrapper.text()).toContain('Esta turma ainda não tem alunos.');
        expect(wrapper.get('a').attributes('href')).toBe('/classes/cls-1');
        expect(wrapper.get('a').text()).toBe('Adicionar alunos');
    });

    it('não oferece «Adicionar alunos» a quem não gere a lista', () => {
        const wrapper = mountState(
            { hasPeriods: true },
            { canManageRoster: false },
        );

        expect(wrapper.get('a').text()).toBe('Ver a turma');
    });

    it('nas classificações, não afirma que a turma está vazia', () => {
        const wrapper = mountState({ hasPeriods: true, attendingOnly: true });

        expect(wrapper.text()).toContain('ou nenhum frequenta a disciplina');
        expect(wrapper.get('a').attributes('href')).toBe('/classes/cls-1');
    });
});
