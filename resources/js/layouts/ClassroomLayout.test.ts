import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { resolveLayout } from '@/inertia';
import {
    reportProjectionNotice,
    resetProjectionForTests,
    useProjectionMode,
} from '@/lib/projection';
import AppLayout from './AppLayout.vue';
import ClassroomLayout from './ClassroomLayout.vue';

const { teacher } = vi.hoisted(() => ({
    teacher: {
        name: 'Docente Fictício',
        email: 'docente.ficticio@example.test',
    },
}));

vi.mock('@inertiajs/vue3', async (original) => ({
    ...((await original()) as Record<string, unknown>),
    // Sessão iniciada: o nome e o email estão nas props, e não podem aparecer.
    usePage: () => ({ props: { auth: { user: teacher } } }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
}));

afterEach(() => {
    resetProjectionForTests();
    document.body.innerHTML = '';
});

describe('ClassroomLayout — a projeção sem nada do que é só do professor', () => {
    it('a Sala de Aula, e só ela, recebe este layout', () => {
        expect(resolveLayout('classroom/Index')).toBe(ClassroomLayout);
        expect(resolveLayout('lessons/Show')).toBe(AppLayout);
        expect(resolveLayout('dashboard/Index')).toBe(AppLayout);
    });

    it('não monta menu, faixas, toasts nem «Reportar problema»', () => {
        const wrapper = mount(ClassroomLayout, {
            slots: { default: '<p data-test="page">Página</p>' },
            attachTo: document.body,
        });
        const html = wrapper.html();

        expect(wrapper.find('[data-test="page"]').exists()).toBe(true);
        expect(
            wrapper.find('[data-test="classroom-layout-exit"]').exists(),
        ).toBe(true);

        for (const absent of [
            '[data-sidebar]',
            '[data-support-reply-banner]',
            '[data-sonner-toaster]',
            '[data-issue-reporter-clearance]',
            'nav',
        ]) {
            expect(document.querySelector(absent), absent).toBeNull();
        }

        expect(html).not.toContain('Reportar');
        expect(html).not.toContain('Acesso técnico');
        wrapper.unmount();
    });

    it('com sessão iniciada, não mostra o nome nem o email do docente', () => {
        const wrapper = mount(ClassroomLayout, { attachTo: document.body });

        expect(document.body.innerHTML).not.toContain(teacher.name);
        expect(document.body.innerHTML).not.toContain(teacher.email);
        wrapper.unmount();
    });

    it('liga o modo de projeção enquanto está montado, e desliga ao sair', () => {
        const { active } = useProjectionMode();

        expect(active.value).toBe(false);
        const wrapper = mount(ClassroomLayout, { attachTo: document.body });

        expect(active.value).toBe(true);
        wrapper.unmount();
        expect(active.value).toBe(false);
    });

    it('mostra a linha neutra quando a ligação falha, e deixa fechá-la', async () => {
        const wrapper = mount(ClassroomLayout, { attachTo: document.body });

        reportProjectionNotice('Não foi possível falar com a aplicação.');
        await wrapper.vm.$nextTick();
        expect(
            wrapper.find('[data-test="classroom-layout-notice"]').text(),
        ).toContain('Não foi possível falar com a aplicação.');
        await wrapper
            .find('[data-test="classroom-layout-notice"] button')
            .trigger('click');
        expect(
            wrapper.find('[data-test="classroom-layout-notice"]').exists(),
        ).toBe(false);
        wrapper.unmount();
    });
});
