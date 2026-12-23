import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, reactive } from 'vue';
import Show from './Show.vue';

// Revisão da #414 (P3): a chave de submissão renova-se EXPLICITAMENTE — sem depender do que o
// reset() do Inertia repõe. O mock do reset() não repõe nada, de propósito.
const forms: Array<Record<string, any>> = [];

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { post: vi.fn(), put: vi.fn(), delete: vi.fn(), get: vi.fn(), on: vi.fn(() => () => {}), visit: vi.fn(), reload: vi.fn() },
    usePage: () => ({ props: {} }),
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({ ...data, errors: {}, processing: false, post: vi.fn(), put: vi.fn(), reset: vi.fn(), clearErrors: vi.fn() });
        forms.push(form);

        return form;
    },
}));

function mountShow() {
    return mount(Show, {
        props: {
            schoolClass: { ulid: 'class-1', label: '7.º A', subject: 'Português' },
            enrollments: [{ id: 1, name: 'Maria Silva' }],
            activeEnrollmentIds: [1],
            domains: [],
            kinds: [{ value: 'note', label: 'Observação', group: 'other', group_label: 'Outros' }],
            severities: [],
            records: [],
            consultation: { year: 'year-1', class: 'class-1' },
            ai: { available: false, reason: null },
            incidentRewrite: null,
            incidentRewriteError: null,
        },
    });
}

describe('records/Show — chave de submissão', () => {
    it('renova a chave depois de guardar, mesmo que o reset() não reponha nada', async () => {
        const wrapper = mountShow();
        const form = forms[forms.length - 1];
        const first = form.submission_key;
        expect(typeof first).toBe('string');
        expect(first.length).toBeGreaterThan(8);

        await wrapper.find('form').trigger('submit');
        const options = form.post.mock.calls[0][1];
        options.onSuccess();
        await nextTick();

        expect(form.submission_key).not.toBe(first);
        wrapper.unmount();
    });

    it('mantém a mesma chave num reenvio do mesmo formulário (duplo toque, falha de ligação)', async () => {
        const wrapper = mountShow();
        const form = forms[forms.length - 1];
        const first = form.submission_key;

        await wrapper.find('form').trigger('submit');
        await wrapper.find('form').trigger('submit');

        expect(form.post.mock.calls).toHaveLength(2);
        expect(form.submission_key).toBe(first);
        wrapper.unmount();
    });
});
