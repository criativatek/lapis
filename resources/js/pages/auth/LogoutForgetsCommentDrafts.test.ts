import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import { remainingStorageKeys, seedTeacherStorage } from '@/testing/teacherStorage';
import InvitationMismatch from './InvitationMismatch.vue';
import VerifyEmail from './VerifyEmail.vue';

const { passthrough } = vi.hoisted(() => ({
    passthrough: (tag: string) =>
        defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h(tag, attrs, slots.default?.({ processing: false })) }),
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: passthrough('button'),
    Form: passthrough('form'),
    router: { flushAll: vi.fn(), post: vi.fn() },
    usePage: () => ({ props: {} }),
}));

vi.mock('@/components/TextLink.vue', () => ({ default: passthrough('button') }));

const draftKey = 'lapis:comment-draft:/instruments/i/students/e/comment';

/**
 * Os rascunhos dos comentários sobre alunos ficam em claro no separador
 * (no servidor são cifrados): todas as saídas de sessão os apagam.
 */
describe('saídas de sessão fora do menu', () => {
    afterEach(() => window.sessionStorage.clear());

    it('«Convite para outra conta» apaga os rascunhos ao terminar sessão', async () => {
        window.sessionStorage.setItem(draftKey, '{"owner":"1:A","text":"x","savedAt":""}');

        const wrapper = mount(InvitationMismatch, { props: { organizationName: 'Escola', invitedEmail: 'a@exemplo.pt', currentEmail: 'b@exemplo.pt' } });
        const button = wrapper.findAll('button').find((candidate) => candidate.text().includes('sessão'))!;

        await button.trigger('click');

        expect(window.sessionStorage.getItem(draftKey)).toBeNull();
    });

    it('«Verificação de e-mail» apaga os rascunhos ao terminar sessão', async () => {
        window.sessionStorage.setItem(draftKey, '{"owner":"1:A","text":"x","savedAt":""}');

        const wrapper = mount(VerifyEmail);

        await wrapper.find('[data-test="verify-email-logout"]').trigger('click');

        expect(window.sessionStorage.getItem(draftKey)).toBeNull();
    });

    it('«Convite para outra conta» apaga todo o trabalho do separador', async () => {
        seedTeacherStorage();

        const wrapper = mount(InvitationMismatch, { props: { organizationName: 'Escola', invitedEmail: 'a@exemplo.pt', currentEmail: 'b@exemplo.pt' } });

        await wrapper.findAll('button').find((candidate) => candidate.text().includes('sessão'))!.trigger('click');

        expect(remainingStorageKeys()).toEqual(['outra-coisa']);
    });

    it('«Verificação de e-mail» apaga todo o trabalho do separador', async () => {
        seedTeacherStorage();

        await mount(VerifyEmail).find('[data-test="verify-email-logout"]').trigger('click');

        expect(remainingStorageKeys()).toEqual(['outra-coisa']);
    });
});
