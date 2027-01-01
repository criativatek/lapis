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

function mountWith(
    replacement: Record<string, unknown> | null,
    canConfirm = false,
) {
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
            replacement: replacement as never,
        },
    });

    wrappers.push(wrapper);

    return wrapper;
}

const REPLACEMENT = {
    total: 2,
    fingerprint: 'abc',
    domains: [
        {
            domain: 'student_item_scores',
            label: 'Pontuações por questão',
            count: 1,
            fingerprint: 'fp-scores',
            examples: [
                {
                    label: '«Ficha», questão Q1, 7.º A, aluno n.º 1',
                    current: '2 pontos',
                    backup: '8 pontos',
                },
            ],
            refused: [],
        },
        {
            domain: 'evidence_records',
            label: 'Texto de registos',
            count: 1,
            fingerprint: 'fp-records',
            examples: [
                {
                    label: 'Observação de 21/10/2025, 7.º A, aluno n.º 1',
                    current: '',
                    backup: '',
                },
            ],
            refused: [{ reason: 'Turma arquivada.', count: 2 }],
        },
    ],
};

describe('restore with replacement', () => {
    it('is hidden when there is nothing to replace', () => {
        const wrapper = mountWith({ total: 0, fingerprint: 'x', domains: [] });

        expect(wrapper.find('[data-test="restore-replace"]').exists()).toBe(
            false,
        );
    });

    it('shows the counts, the neutral examples and the refusals, off by default', () => {
        const wrapper = mountWith(REPLACEMENT);
        const section = wrapper.find('[data-test="restore-replace"]');

        expect(section.text()).toContain(
            'Repor 1 pontuação da cópia (Pontuações por questão)',
        );
        expect(section.text()).toContain('hoje 2 pontos; na cópia 8 pontos');
        expect(section.text()).toMatch(
            /aluno n\.º 1\s+— o texto de hoje é diferente do da cópia/,
        );
        expect(section.text()).toContain(
            'Ficam como estão: 2 — Turma arquivada.',
        );
        expect(wrapper.find('[data-test="replace-warning"]').exists()).toBe(
            false,
        );
        // Nothing new and the option off: nothing to confirm.
        expect(wrapper.find('button[disabled]').text()).toContain(
            'Nada novo para importar',
        );
    });

    it('needs the explicit box, then warns and sends the fingerprint with the confirmation', async () => {
        const wrapper = mountWith(REPLACEMENT);

        await wrapper
            .find('[data-test="replace-opt-in-student_item_scores"]')
            .trigger('click');
        await nextTick();

        expect(wrapper.find('[data-test="replace-warning"]').text()).toContain(
            'nada é gravado',
        );
        expect(wrapper.text()).toContain('Importar dados');

        const form = forms.find(
            (candidate) => 'plan_fingerprint' in candidate,
        )!;
        const trigger = wrapper
            .findAll('button')
            .find((button) => button.text() === 'Importar dados')!;
        await trigger.trigger('click');
        await nextTick();

        const confirm = Array.from(
            document.body.querySelectorAll('button'),
        ).find(
            (button) => button.textContent?.trim() === 'Confirmar e substituir',
        );
        expect(confirm).toBeDefined();
        expect(document.body.textContent).toContain(
            'Serão repostos os valores da cópia em 1 item que escolheu',
        );
        confirm!.click();

        expect(form.post).toHaveBeenCalledOnce();
        expect(
            form.transformer({ plan_fingerprint: 'base', recover: {} }),
        ).toEqual({
            plan_fingerprint: 'base',
            recover: {},
            replace: { student_item_scores: 'fp-scores' },
            replace_confirmed: true,
        });
    });

    it('without the box, the confirmation carries no replacement', () => {
        mountWith(REPLACEMENT, true);
        const form = forms.find(
            (candidate) => 'plan_fingerprint' in candidate,
        )!;

        expect(form.replace).toBeUndefined();
        expect(form.replace_confirmed).toBeUndefined();
    });
});
