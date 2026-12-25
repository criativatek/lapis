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

describe('records/Show — conflito com uma tentativa anterior', () => {
    async function withConflict(options: string) {
        const wrapper = mountShow();
        const form = forms[forms.length - 1];
        form.errors = { submission_conflict: 'Uma tentativa anterior já tinha guardado 1 registo.', submission_conflict_options: options, submission_version: 'versao-vista' };
        await nextTick();

        return { wrapper, form };
    }

    it.each(['update', 'new', 'missing'])('«%s» mantém a chave e envia a versão mostrada, só nesse envio', async (choice) => {
        const { wrapper, form } = await withConflict('update|new|missing');
        const first = form.submission_key;
        let sent: unknown = null;
        form.post.mockImplementation((_url: string, options: { onFinish: () => void }) => {
            sent = [form.conflict_resolution, form.submission_expected, form.recreate_removed];
            options.onFinish();
        });

        await wrapper.find(`[data-test="conflict-${choice}"]`).trigger('click');

        expect(sent).toEqual([choice, 'versao-vista', false]);
        expect(form.conflict_resolution).toBeNull();
        expect(form.submission_expected).toBeNull();
        expect(form.submission_key).toBe(first);
        wrapper.unmount();
    });

    it('só mostra as opções que o servidor oferece, e a recriação continua desligada', async () => {
        const { wrapper } = await withConflict('missing|recreate');

        expect(wrapper.find('[data-test="conflict-update"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="conflict-new"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="conflict-missing"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="conflict-recreate"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('em «Alunos» sem ninguém assinalado, não envia nada nem mexe na chave', async () => {
        const { wrapper, form } = await withConflict('update|new');
        const students = wrapper.findAll('button').find((button) => button.text() === 'Alunos');
        expect(students).toBeDefined();
        await students!.trigger('click');
        const first = form.submission_key;

        await wrapper.find('[data-test="conflict-new"]').trigger('click');

        expect(form.post).not.toHaveBeenCalled();
        expect(form.submission_key).toBe(first);
        expect(form.conflict_resolution).toBeNull();
        wrapper.unmount();
    });

    it('«Registos» abre noutro separador, sem deitar fora a composição', async () => {
        const { wrapper } = await withConflict('update|new');
        const link = wrapper.find('[data-test="conflict-consult"]');

        expect(link.element.tagName).toBe('A');
        expect(link.attributes('target')).toBe('_blank');
        expect(link.attributes('rel')).toBe('noopener');
        wrapper.unmount();
    });

    it('mostra o efeito de cada opção, e «Corrigir os restantes» quando há um que não se substitui', async () => {
        const { wrapper, form } = await withConflict('update|new|missing');
        form.errors = {
            ...form.errors,
            submission_conflict_effects: 'Corrigir os restantes: altera 1 registo; não cria registos.\nManter como está: não cria registos.',
            submission_conflict_uncorrectable: '1',
            submission_conflict_missing: '0',
        };
        await nextTick();

        expect(wrapper.findAll('[data-test="submission-conflict"] li')).toHaveLength(2);
        expect(wrapper.find('[data-test="conflict-update"]').text()).toBe('Corrigir os restantes');
        expect(wrapper.find('[data-test="conflict-missing"]').text()).toBe('Manter como está');
        wrapper.unmount();
    });
});
