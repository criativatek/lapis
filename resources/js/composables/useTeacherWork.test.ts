import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref } from 'vue';
import UnsavedFormsGuard from '@/components/UnsavedFormsGuard.vue';
import { installPopstateGate } from '@/lib/popstateGate';
import type { InertiaFake } from '@/testing/inertiaFake';
import { installWriteOrdering, queueWrite, resetTeacherWritesForTests } from './teacherWrites';
import { useTeacherWork } from './useTeacherWork';
import { resetUnsavedFormsForTests, useUnsavedForm } from './useUnsavedForms';

/** O CONTRATO da proteção do trabalho do professor: sair, sair durante o envio, escrever durante o envio. */
const inertia = vi.hoisted(() => ({ fake: null as unknown }));

vi.mock('@inertiajs/vue3', async () => {
    const { createInertiaFake } = await import('@/testing/inertiaFake');
    const fake = createInertiaFake();

    inertia.fake = fake;

    return { router: fake.router, useForm: fake.useForm };
});

const fake = (): InertiaFake => inertia.fake as InertiaFake;

/** Um texto gravado com `router.put`, como as secções dos relatórios. */
const TextPage = defineComponent({
    setup(_, { expose }) {
        const saved = ref('');
        const draft = ref('');

        const work = useTeacherWork({
            label: 'Secção',
            isDirty: () => draft.value !== saved.value,
            discard: () => (draft.value = saved.value),
            save: () => save(),
        });

        function save(): Promise<boolean> {
            const sent = draft.value;

            return work.write((track) =>
                fake().router.put(
                    '/texto',
                    { body: sent },
                    track({ onSuccess: () => (saved.value = sent) }),
                ),
            );
        }

        expose({ saved, draft, save, work });

        return () => h('p', work.status.value);
    },
});

const FormPage = defineComponent({
    setup(_, { expose }) {
        const form = fake().useForm({ note: '' });

        useUnsavedForm(form, { label: 'Formulário' });
        expose({ form, submit: () => form.put('/formulario') });

        return () => h('p');
    },
});

let wrapper: VueWrapper | null = null;

function mountWith(component: ReturnType<typeof defineComponent>) {
    wrapper = mount(
        defineComponent({
            render: () =>
                h('div', [h(component, { ref: 'page' }), h(UnsavedFormsGuard)]),
        }),
        { attachTo: document.body },
    );

    return (wrapper.vm as unknown as { $refs: { page: Record<string, any> } })
        .$refs.page;
}

const dialog = () =>
    document.body.querySelector('[data-testid="unsaved-changes-dialog"]');
const gets = () => fake().visits.filter((visit) => visit.method === 'get');

/** O servidor responde a uma visita do `router`. */
function respond(index: number, accepted = true): void {
    const options = fake().visits[index].options as {
        onSuccess?: () => void;
        onFinish?: () => void;
    };

    if (accepted) {
        options.onSuccess?.();
    }

    options.onFinish?.();
}

beforeEach(() => installPopstateGate());

afterEach(() => {
    wrapper?.unmount();
    wrapper = null;
    fake().reset();
    resetUnsavedFormsForTests();
    resetTeacherWritesForTests();
    document.body.innerHTML = '';
});

describe('useTeacherWork', () => {
    it('sair com texto por guardar pergunta; sem texto, sai', async () => {
        const page = mountWith(TextPage);

        fake().router.visit('/outra');
        expect(gets()).toHaveLength(1);

        page.draft = 'texto';
        await flushPromises();
        fake().router.visit('/outra');
        await flushPromises();

        expect(gets()).toHaveLength(1);
        expect(dialog()).not.toBeNull();
    });

    it('sair durante a gravação espera por ela e só depois segue', async () => {
        const page = mountWith(TextPage);
        page.draft = 'texto';
        void page.save();
        await flushPromises();
        expect(wrapper!.text()).toContain('saving');

        fake().router.visit('/outra');
        await flushPromises();
        expect(gets()).toHaveLength(0);
        expect(dialog()).toBeNull();

        respond(0);
        await flushPromises();
        expect(gets()).toHaveLength(1);
    });

    it('o que se escreve durante a gravação continua por guardar, e quem ia sair é perguntado', async () => {
        const page = mountWith(TextPage);
        page.draft = 'texto';
        void page.save();
        page.draft = 'texto e mais';
        fake().router.visit('/outra');
        respond(0);
        await flushPromises();

        expect(page.draft).toBe('texto e mais');
        expect(wrapper!.text()).toContain('unsaved');
        expect(gets()).toHaveLength(0);
        expect(dialog()).not.toBeNull();
    });

    it('uma gravação recusada não é dada como guardada', async () => {
        const page = mountWith(TextPage);
        page.draft = 'texto';
        const result = page.save() as Promise<boolean>;
        respond(0, false);

        await expect(result).resolves.toBe(false);
        expect(wrapper!.text()).toContain('unsaved');
    });

    it('o «voltar» do browser com texto por guardar pergunta', async () => {
        const page = mountWith(TextPage);
        const go = vi.spyOn(window.history, 'go').mockImplementation(() => {});
        page.draft = 'texto';

        window.dispatchEvent(new PopStateEvent('popstate'));
        window.dispatchEvent(new PopStateEvent('popstate'));
        await flushPromises();

        expect(go).toHaveBeenNthCalledWith(1, 1);
        expect(dialog()).not.toBeNull();
        go.mockRestore();
    });

    it('terminar sessão durante a gravação espera por ela', async () => {
        const page = mountWith(TextPage);
        page.draft = 'texto';
        void page.save();

        fake().router.post('/logout');
        await flushPromises();
        expect(fake().visits.map((visit) => visit.url)).toEqual(['/texto']);

        respond(0);
        await flushPromises();
        expect(fake().visits.at(-1)?.url).toContain('/logout');
    });

    it('outra ação da página não cancela a gravação em curso: espera por ela', async () => {
        const page = mountWith(TextPage);
        page.draft = 'texto';
        void page.save();

        fake().router.post('/outra-acao');
        await flushPromises();

        expect(fake().visits.map((visit) => visit.url)).toEqual(['/texto']);
    });

    it('um envio que não chega a partir não fica dado como guardado nem prende a fila', async () => {
        mountWith(TextPage);

        await expect(queueWrite(() => {})).resolves.toBe(false);
        void queueWrite((track) => fake().router.put('/a', {}, track({})));
        expect(
            fake().visits.filter((visit) => visit.url === '/a'),
        ).toHaveLength(1);
    });

    it('a fila envia uma escrita de cada vez', async () => {
        mountWith(TextPage);
        void queueWrite((track) => fake().router.put('/a', {}, track({})));
        void queueWrite((track) => fake().router.post('/b', {}, track({})));
        expect(fake().visits.map((visit) => visit.url)).toEqual(['/a']);

        respond(0);
        expect(fake().visits.map((visit) => visit.url)).toEqual(['/a', '/b']);
    });
});

describe('a ordem das escritas', () => {
    it('uma escrita de fora da fila espera pela que vai a caminho e parte com as suas opções', async () => {
        mountWith(TextPage);
        const sent: unknown[] = [];
        const router = { visit: (href: string, options?: object) => void sent.push([href, options]) };
        installWriteOrdering(router);
        void queueWrite((track) => fake().router.put('/a', {}, track({})));
        const options = { method: 'post', onFinish: () => {} };

        router.visit('/b', options);
        router.visit('/c', { method: 'get' });
        expect(sent).toEqual([['/c', { method: 'get' }]]);

        respond(0);
        await flushPromises();
        expect(sent.at(-1)).toEqual(['/b', options]);
    });
});

describe('useUnsavedForm', () => {
    it('sair durante o envio espera pelo fim do pedido', async () => {
        const page = mountWith(FormPage);
        page.form.note = 'texto';
        page.submit();
        fake().router.visit('/outra');
        await flushPromises();
        expect(gets()).toHaveLength(0);
        expect(dialog()).toBeNull();

        await page.form.succeed();
        await flushPromises();
        expect(gets()).toHaveLength(1);
    });

    it('um formulário não cancela a gravação em curso, e um segundo toque não duplica', async () => {
        const page = mountWith(FormPage);
        void queueWrite((track) => fake().router.put('/texto', {}, track({})));
        page.form.note = 'texto';
        page.submit();
        page.submit();
        expect(page.form.requests).toHaveLength(0);

        respond(0);
        expect(page.form.requests).toHaveLength(1);
        await page.form.succeed();
        expect(page.form.requests).toHaveLength(1);
    });

    it('um envio que esperou pela vez leva o que estava no clique, não o que veio depois', async () => {
        const page = mountWith(FormPage);
        void queueWrite((track) => fake().router.put('/texto', {}, track({})));
        page.form.note = 'registo A';
        page.submit();
        page.form.note = 'registo B';

        respond(0);

        expect(page.form.requests[0].data).toEqual({ note: 'registo A' });
        expect(page.form.note).toBe('registo B');
    });

    it('o que se escreve durante o envio continua por guardar', async () => {
        const page = mountWith(FormPage);
        page.form.note = 'texto';
        page.submit();
        page.form.note = 'texto e mais';
        await page.form.succeed();

        expect(page.form.note).toBe('texto e mais');
        expect(page.form.isDirty).toBe(true);
        fake().router.visit('/outra');
        await flushPromises();
        expect(dialog()).not.toBeNull();
    });
});
