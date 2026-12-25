import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { resolveLayout } from '@/inertia';
import {
    projectionForTests,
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

    it('não monta menu, faixas nem «Reportar problema»', () => {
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

    it('não liga o modo de projeção (é o palco que o liga); os avisos só existem fora dele', async () => {
        const { active } = useProjectionMode();
        const wrapper = mount(ClassroomLayout, { attachTo: document.body });

        expect(active.value).toBe(false);
        expect(document.querySelector('[data-sonner-toaster]')).not.toBeNull();

        // Com o palco à vista, os avisos esperam: o Toaster sai.
        projectionForTests.enter();
        await wrapper.vm.$nextTick();
        expect(document.querySelector('[data-sonner-toaster]')).toBeNull();

        projectionForTests.leave();
        await wrapper.vm.$nextTick();
        wrapper.unmount();
    });

    it('mostra a linha neutra quando a ligação falha, e deixa fechá-la', async () => {
        const wrapper = mount(ClassroomLayout, { attachTo: document.body });

        // A linha só existe com o palco à vista (modo de projeção ligado).
        projectionForTests.enter();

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

describe('ClassroomLayout — saída segura (D-7)', () => {
    it('o ecrã neutro tapa tudo, só com a marca e a pergunta; «Ficar» volta à Sala', async () => {
        const { requestExit, resetSafeExitForTests } =
            await import('@/classroom/safeExit');
        const { nextTick } = await import('vue');
        const wrapper = mount(ClassroomLayout, {
            slots: { default: '<p data-test="page">Página da Sala</p>' },
            attachTo: document.body,
        });

        requestExit({ kind: 'visit', href: '/lessons/01X' });
        await nextTick();

        const overlay = document.querySelector(
            '[data-test="classroom-safe-exit"]',
        ) as HTMLElement;

        expect(overlay).not.toBeNull();
        expect(overlay.textContent).toContain(
            'Confirme que o projetor já não mostra este ecrã.',
        );
        expect(overlay.textContent).toContain('Continuar');
        expect(overlay.textContent).not.toContain(teacher.name);
        expect(overlay.textContent).not.toContain(teacher.email);
        // O foco fica na pergunta: um Enter sem querer não sai.
        await nextTick();
        expect(document.activeElement?.id).toBe('classroom-exit-title');

        (
            document.querySelector(
                '[data-test="classroom-exit-stay"]',
            ) as HTMLButtonElement
        ).click();
        await nextTick();
        expect(
            document.querySelector('[data-test="classroom-safe-exit"]'),
        ).toBeNull();

        wrapper.unmount();
        resetSafeExitForTests();
    });
});

describe('ClassroomLayout — «Ficar» devolve o foco', () => {
    it('o foco volta ao elemento onde estava antes do ecrã neutro', async () => {
        const { requestExit, stayInClassroom, resetSafeExitForTests } =
            await import('@/classroom/safeExit');
        const { nextTick } = await import('vue');
        const wrapper = mount(ClassroomLayout, {
            slots: {
                default: '<button data-test="before">Voltar à aula</button>',
            },
            attachTo: document.body,
        });
        const before = document.querySelector(
            '[data-test="before"]',
        ) as HTMLButtonElement;

        before.focus();
        requestExit({ kind: 'visit', href: '/lessons/01X' });
        await nextTick();
        await nextTick();
        expect(document.activeElement?.id).toBe('classroom-exit-title');

        stayInClassroom();
        await nextTick();
        await nextTick();
        expect(document.activeElement).toBe(before);

        wrapper.unmount();
        resetSafeExitForTests();
    });
});
