import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import StudentCommentDialog from './StudentCommentDialog.vue';

vi.mock('@inertiajs/vue3', () => ({
    router: { put: vi.fn() },
    usePage: () => ({ props: { auth: { user: { id: 17 }, organization: { ulid: 'organization-a' } }, impersonating: false } }),
}));

describe('StudentCommentDialog — foco', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        window.localStorage.clear();
    });

    it('um diálogo que já nasce aberto põe o foco na caixa de texto, nunca no «×»', async () => {
        const wrapper = mount(StudentCommentDialog, {
            props: { open: true, url: '/instruments/i/students/e/comment', studentName: 'Aluno Um', body: null, lockVersion: 0 },
            attachTo: document.body,
        });
        await flushPromises();
        await new Promise((resolve) => setTimeout(resolve, 0));
        await flushPromises();

        const textarea = document.body.querySelector('[data-testid="student-comment-input"]');
        expect(textarea).not.toBeNull();
        expect(document.activeElement).toBe(textarea);
        expect(document.activeElement).not.toBe(document.body.querySelector('[data-testid="student-comment-close"]'));
        wrapper.unmount();
    });

    it('abrir depois de montado também foca a caixa de texto', async () => {
        const wrapper = mount(StudentCommentDialog, {
            props: { open: false, url: '/instruments/i/students/e/comment', studentName: 'Aluno Um', body: 'Texto', lockVersion: 1 },
            attachTo: document.body,
        });
        await wrapper.setProps({ open: true });
        await flushPromises();
        await new Promise((resolve) => setTimeout(resolve, 0));
        await flushPromises();

        expect(document.activeElement).toBe(document.body.querySelector('[data-testid="student-comment-input"]'));
        wrapper.unmount();
    });
});
