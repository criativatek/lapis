import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

const { replaceProp } = vi.hoisted(() => ({ replaceProp: vi.fn() }));

vi.mock('@inertiajs/vue3', async () => {
    const { reactive } = await import('vue');

    return {
        useForm: (data: Record<string, unknown>) => {
            const form: Record<string, unknown> = reactive({
                ...data,
                processing: false,
                errors: {},
                post: vi.fn(),
                reset: vi.fn(),
            });
            form.transform = vi.fn(() => form);

            return form;
        },
        usePage: () => ({ props: { errors: {} } }),
        Head: { render: () => null },
        router: { replaceProp },
        Link: defineComponent({
            setup:
                (_, { slots }) =>
                () =>
                    h('a', slots.default?.()),
        }),
    };
});

vi.mock('@/components/Heading.vue', () => ({
    default: defineComponent({
        props: { title: String },
        setup: (props) => () => h('h1', props.title),
    }),
}));

const wrappers: ReturnType<typeof mount>[] = [];

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

function mountIndex(omitted: boolean) {
    const wrapper = mount(Index, {
        props: {
            organizationName: 'Org fictícia',
            keepsHistory: true,
            exports: [
                {
                    ulid: 'e1',
                    created_at: '2026-12-04 10:00:00',
                    expires_at: '2026-12-05 10:00:00',
                    ready: true,
                    evaluation_sheets_omitted: omitted,
                },
                {
                    ulid: 'e2',
                    created_at: '2026-12-03 10:00:00',
                    expires_at: '2026-12-04 10:00:00',
                    ready: true,
                    evaluation_sheets_omitted: false,
                },
            ],
        },
    });
    wrappers.push(wrapper);

    return wrapper;
}

describe('Exportar os meus dados', () => {
    it('diz, junto do ficheiro em causa, que NÃO inclui o histórico das pautas guardadas', () => {
        const notes = mountIndex(true).findAll('[data-test="sheets-omitted"]');

        expect(notes).toHaveLength(1);
        expect(notes[0].text()).toContain(
            'NÃO inclui o histórico das pautas guardadas nem dos momentos de consolidação',
        );
        expect(notes[0].text()).toContain('continuam na sua conta');
        expect(notes[0].text()).toContain('Não o guarde como cópia integral');
    });

    it('sem omissão não há aviso nenhum', () => {
        expect(
            mountIndex(false).find('[data-test="sheets-omitted"]').exists(),
        ).toBe(false);
    });

    it('protege a cópia por omissão e avisa quando se desmarca', async () => {
        const wrapper = mountIndex(false);

        expect(wrapper.find('#backup-password').exists()).toBe(true);
        expect(wrapper.text()).toContain('Pedir exportação protegida');
        expect(wrapper.text()).toContain('sem acentos nem «ç»');
    });

    it('mostra a chave de recuperação uma vez e tira-a das props da página', async () => {
        const wrapper = mount(Index, {
            attachTo: document.body,
            props: {
                organizationName: 'Org fictícia',
                keepsHistory: false,
                exports: [],
                sealed: {
                    recovery_key:
                        'ABCDE-FGHJK-MNPQR-STVWX-YZ012-34567-89ABC-DEFGH',
                    reused: false,
                    evaluation_sheets_omitted: false,
                },
            },
        });
        wrappers.push(wrapper);

        expect(wrapper.find('[data-test="recovery-key-value"]').text()).toBe(
            'ABCDE-FGHJK-MNPQR-STVWX-YZ012-34567-89ABC-DEFGH',
        );
        // Only on the next task (see Index.vue): called during the page swap of the POST, the
        // history write would wait in Inertia's queue. The mock only proves it is scheduled.
        expect(replaceProp).not.toHaveBeenCalled();
        await new Promise((resolve) => setTimeout(resolve));
        expect(replaceProp).toHaveBeenCalledWith('sealed', null);
    });

    it('tira o painel da cópia protegida quando a exportação seguinte é sem proteção', async () => {
        const wrapper = mount(Index, {
            props: {
                organizationName: 'Org fictícia',
                keepsHistory: false,
                exports: [],
                sealed: {
                    recovery_key:
                        'ABCDE-FGHJK-MNPQR-STVWX-YZ012-34567-89ABC-DEFGH',
                    reused: false,
                    evaluation_sheets_omitted: false,
                },
            },
        });
        wrappers.push(wrapper);

        await wrapper.find('[data-test="protect"]').trigger('click');
        const button = wrapper
            .findAll('button')
            .find((candidate) => candidate.text() === 'Pedir exportação')!;
        await button.trigger('click');

        const form = (
            wrapper.vm as unknown as {
                $: { setupState: { form: { post: ReturnType<typeof vi.fn> } } };
            }
        ).$.setupState.form;
        const options = form.post.mock.calls[0][1] as { onSuccess: () => void };
        options.onSuccess();
        await wrapper.vm.$nextTick();

        expect(wrapper.find('[data-test="recovery-key"]').exists()).toBe(false);
    });

    it('deixa as fotografias de fora por omissão e avisa quando se incluem', async () => {
        const wrapper = mountIndex(false);

        expect(wrapper.find('[data-test="images-warning"]').exists()).toBe(
            false,
        );
        await wrapper.find('[data-test="include-images"]').trigger('click');

        const warning = wrapper.find('[data-test="images-warning"]').text();
        expect(warning).toContain('muitos deles menores');
        expect(warning).toContain('Vão protegidas com a mesma palavra-passe');
    });
});
