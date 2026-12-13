import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import CollaborationAbuseReport from './CollaborationAbuseReport.vue';

/**
 * «Denunciar utilização abusiva»: um botão discreto que abre um formulário curto; o comentário é
 * opcional, a página avisa que não se copia o conteúdo nem dados de alunos, e o envio vai para o
 * endereço que o servidor deu.
 */
const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[] }));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        const form: Record<string, unknown> = reactive({
            ...data,
            errors: {},
            processing: false,
            post: vi.fn(),
            reset: vi.fn(),
        });
        mocks.forms.push(form);

        return form;
    },
}));

describe('CollaborationAbuseReport', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('starts closed, opens a short form and posts to the given endpoint', async () => {
        const wrapper = mount(CollaborationAbuseReport, {
            props: {
                endpoint: '/colaboracao/colegas/convites/inv-1/denunciar',
                subject: 'invitation',
            },
        });

        expect(wrapper.find('[data-testid="abuse-report-form"]').exists()).toBe(
            false,
        );
        const open = wrapper.get('[data-testid="abuse-report-open"]');
        expect(open.text()).toBe('Denunciar utilização abusiva');
        expect(open.classes()).toContain('min-h-11');

        await open.trigger('click');
        const form = wrapper.get('[data-testid="abuse-report-form"]');
        expect(form.text()).toContain('nunca o seu conteúdo');
        expect(form.text()).toContain(
            'Não copie o conteúdo do convite nem dados de alunos',
        );
        expect(
            wrapper
                .get('[data-testid="abuse-report-note"]')
                .attributes('maxlength'),
        ).toBe('2000');
        expect(
            wrapper.get('[data-testid="abuse-report-submit"]').classes(),
        ).toContain('min-h-11');

        await form.trigger('submit');
        expect(mocks.forms[0].post).toHaveBeenCalledWith(
            '/colaboracao/colegas/convites/inv-1/denunciar',
            expect.anything(),
        );
    });

    it('speaks of the request on a request page', async () => {
        const wrapper = mount(CollaborationAbuseReport, {
            props: {
                endpoint: '/colaboracao/diretos/dir-1/denunciar',
                subject: 'request',
            },
        });

        await wrapper.get('[data-testid="abuse-report-open"]').trigger('click');
        expect(wrapper.text()).toContain('deste pedido');
        expect(wrapper.text()).toContain('Não copie o conteúdo do pedido');
    });
});
