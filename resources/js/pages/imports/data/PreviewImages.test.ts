import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, reactive } from 'vue';
import Preview from './Preview.vue';

const { forms } = vi.hoisted(() => ({ forms: [] as Record<string, any>[] }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { 'data-href': props.href }, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => {
        const form: Record<string, any> = reactive({
            ...data,
            processing: false,
            errors: {},
            post: vi.fn(),
            delete: vi.fn(),
            transform: vi.fn((callback: (data: unknown) => unknown) => {
                form.transformer = callback;
            }),
        });

        forms.push(form);

        return form;
    },
}));

const wrappers: VueWrapper[] = [];

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    forms.splice(0);
});

function mountWith(images: Record<string, unknown> | null, canConfirm = false) {
    const wrapper = mount(Preview, {
        attachTo: document.body,
        props: {
            dataImport: {
                ulid: '01J0000000000000000000000C',
                status: 'validated',
                status_label: 'Por confirmar',
                original_filename: 'backup.zip',
                source_schema_version: 62,
                source_app_version: '0.335.23',
                source_generated_at: null,
                source_organization: null,
                summary: null,
                failure_reason: null,
            },
            destination: { name: 'Org fictícia', type: 'personal' },
            plan: {
                rows: {},
                counts: {},
                can_confirm: canConfirm,
                fingerprint: 'base',
            },
            images: images as never,
        },
    });

    wrappers.push(wrapper);

    return wrapper;
}

describe('photos and logo in the restore', () => {
    it('says how many photos go in, why the others stay out, and the logo', () => {
        const wrapper = mountWith({
            photos: 1,
            kept: [
                {
                    reason: 'O aluno já tem fotografia: fica a de hoje.',
                    count: 2,
                },
            ],
            logo: false,
            logo_in_file: true,
            refused: 1,
        });
        const panel = wrapper.find('[data-test="restore-images"]').text();

        expect(panel).toContain(
            'Entra 1 fotografia de um aluno que ainda não tem fotografia',
        );
        expect(panel).toContain('O logótipo da cópia não entra');
        expect(panel).toContain('Ficam de fora: 2 — O aluno já tem fotografia');
        expect(panel).toContain('Ficam de fora: 1 — não eram imagens válidas');
    });

    it('a restore that only brings photos can be confirmed and the dialog says so', async () => {
        const wrapper = mountWith(
            { photos: 2, kept: [], logo: true, logo_in_file: true, refused: 0 },
            true,
        );

        await wrapper
            .findAll('button')
            .find((button) => button.text() === 'Importar dados')!
            .trigger('click');
        await nextTick();

        const dialog = document.body.textContent ?? '';
        expect(dialog).toContain('Entram 2 fotografias de alunos.');
        expect(dialog).toContain('Entra o logótipo da escola.');
        expect(dialog).not.toContain('Serão criados');
        // Sentences side by side keep their space.
        expect(dialog).toContain('alunos. Entra o logótipo da escola. ');
    });
});
