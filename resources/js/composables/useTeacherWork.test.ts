import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref } from 'vue';
import UnsavedFormsGuard from '@/components/UnsavedFormsGuard.vue';
import { installPopstateGate } from '@/lib/popstateGate';
import type { InertiaFake } from '@/testing/inertiaFake';
import { editedSinceSend, hasLaterEdits } from './keepLaterEdits';
import { installWriteOrdering, isDispatching, onStalledWrite, pendingWrites, queueWrite, resetTeacherWritesForTests, STALLED_AFTER_MS } from './teacherWrites';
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

        const unsaved = useUnsavedForm(form, { label: 'Formulário' });
        expose({ form, submit: () => form.put('/formulario'), request: unsaved.request });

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

    it('uma gravação aceite fica dada como guardada', async () => {
        const page = mountWith(TextPage);
        page.draft = 'texto';
        const result = page.save() as Promise<boolean>;
        respond(0);

        await expect(result).resolves.toBe(true);
        expect(wrapper!.text()).toContain('saved');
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
    type Options = { method: string; onStart?: (visit: unknown) => void; onFinish?: () => void; onSuccess?: () => void };

    /** O `router` real: tudo passa por `visit`, que anuncia o `before` e fica à espera do servidor. */
    function orderedRouter() {
        const sent: Array<[string, Options]> = [];
        const router = {
            visit: (href: string, options: Options) => {
                if (fake().fireBefore(options.method, href, options)) {
                    sent.push([href, options]);
                }
            },
        };
        installWriteOrdering(router);
        const answer = (index: number) => {
            sent[index][1].onSuccess?.();
            sent[index][1].onFinish?.();
        };

        return { router, sent, answer };
    }

    it('duas ações feitas durante uma gravação partem uma de cada vez, e avisam logo que esperam', async () => {
        const { router, sent, answer } = orderedRouter();
        const started = vi.fn();
        const finished = vi.fn();
        void queueWrite((track) => router.visit('/sumario', track({ method: 'put' })));

        router.visit('/aluno-1', { method: 'patch', onStart: started, onFinish: finished });
        router.visit('/aluno-2', { method: 'patch' });
        expect(sent.map(([href]) => href)).toEqual(['/sumario']);
        expect(started).toHaveBeenCalledOnce();

        answer(0);
        expect(sent.map(([href]) => href)).toEqual(['/sumario', '/aluno-1']);

        answer(1);
        expect(finished).toHaveBeenCalledOnce();
        expect(sent.map(([href]) => href)).toEqual(['/sumario', '/aluno-1', '/aluno-2']);
    });

    it.each([
        ['antes', 0],
        ['depois', STALLED_AFTER_MS],
    ])('terminar sessão com uma gravação pendurada, pedido %s do tempo-limite, sai uma só vez', async (_, waited) => {
        vi.useFakeTimers();
        const { router, sent } = orderedRouter();
        void queueWrite((track) => router.visit('/pendurada', track({ method: 'put' })));
        await vi.advanceTimersByTimeAsync(waited);

        router.visit('/logout', { method: 'post' });
        await vi.advanceTimersByTimeAsync(STALLED_AFTER_MS);

        expect(sent.map(([href]) => href)).toEqual(['/pendurada', '/logout']);
        vi.useRealTimers();
    });

    it('uma escrita adiada parte sem se dar por gravação própria: as guardas podem interrogá-la', () => {
        const { router, answer } = orderedRouter();
        const seen: boolean[] = [];
        void queueWrite((track) => router.visit('/sumario', track({ method: 'put' })));
        router.visit('/noutro-lado', { method: 'post' });
        fake().router.on('before', () => void seen.push(isDispatching()));

        answer(0);

        expect(seen).toEqual([false]);
    });

    it('uma escrita adiada que acaba travada liberta quem a pediu', async () => {
        const { router, answer } = orderedRouter();
        const finished = vi.fn();
        void queueWrite((track) => router.visit('/sumario', track({ method: 'put' })));
        router.visit('/aluno', { method: 'patch', onFinish: finished });
        fake().router.on('before', (event) => event.preventDefault());

        answer(0);
        await flushPromises();

        expect(finished).toHaveBeenCalledOnce();
    });

    it('uma navegação não espera na fila', () => {
        const { router, sent } = orderedRouter();
        void queueWrite((track) => router.visit('/sumario', track({ method: 'put' })));

        router.visit('/outra', { method: 'get' });

        expect(sent.map(([href]) => href)).toEqual(['/sumario', '/outra']);
    });

    it('terminar sessão durante uma gravação espera e só depois parte, fora da fila', async () => {
        const { router, sent, answer } = orderedRouter();
        void queueWrite((track) => router.visit('/sumario', track({ method: 'put' })));

        router.visit('/logout', { method: 'post' });
        expect(sent).toHaveLength(1);

        // Fora da fila: quando parte, a guarda tem de o poder interrogar.
        const dispatching: boolean[] = [];
        fake().router.on('before', () => void dispatching.push(isDispatching()));
        answer(0);
        await flushPromises();
        expect(sent.map(([href]) => href)).toEqual(['/sumario', '/logout']);
        expect(dispatching).toEqual([false]);
    });

    it('uma escrita pendurada deixa de reter quem quer sair, sem soltar a seguinte', async () => {
        vi.useFakeTimers();
        const { router, sent, answer } = orderedRouter();
        let released = false;
        void queueWrite((track) => router.visit('/pendurada', track({ method: 'put' })));
        void queueWrite((track) => router.visit('/seguinte', track({ method: 'put' })));
        void pendingWrites()!.then(() => (released = true));

        await vi.advanceTimersByTimeAsync(STALLED_AFTER_MS);

        expect(released).toBe(true);
        expect(pendingWrites()).toBeNull();
        expect(sent.map(([href]) => href)).toEqual(['/pendurada']);

        answer(0);
        expect(sent.map(([href]) => href)).toEqual(['/pendurada', '/seguinte']);
        // Volta a reter quem quer sair, até a seguinte acabar.
        let done = false;
        void pendingWrites()!.then(() => (done = true));
        await vi.advanceTimersByTimeAsync(0);
        expect(done).toBe(false);
        vi.useRealTimers();
    });
});

describe('useUnsavedForm', () => {
    it('«Sair sem guardar» retira da fila o envio desse formulário, sem o deixar preso', async () => {
        vi.useFakeTimers();
        const page = mountWith(FormPage);
        void queueWrite((track) => fake().router.put('/texto', {}, track({})));
        page.form.note = 'a descartar';
        page.submit();
        await vi.advanceTimersByTimeAsync(STALLED_AFTER_MS);
        fake().router.visit('/outra');
        await vi.advanceTimersByTimeAsync(0);

        document.body.querySelector<HTMLButtonElement>('[data-testid="unsaved-leave"]')!.click();
        await vi.advanceTimersByTimeAsync(0);
        respond(0);

        expect(page.form.requests).toHaveLength(0);
        expect(page.form.processing).toBe(false);
        vi.useRealTimers();
    });

    it('«Guardar e continuar» que não chega a gravar volta a mostrar o aviso', async () => {
        vi.useFakeTimers();
        const notice = vi.fn();
        onStalledWrite(notice);
        const page = mountWith(TextPage);
        void queueWrite((track) => fake().router.put('/pendurada', {}, track({})));
        await vi.advanceTimersByTimeAsync(STALLED_AFTER_MS);
        page.draft = 'texto';
        await vi.advanceTimersByTimeAsync(0);
        fake().router.visit('/outra');
        await vi.advanceTimersByTimeAsync(0);
        notice.mockClear();

        document.body.querySelector<HTMLButtonElement>('[data-testid="unsaved-save"]')!.click();
        await vi.advanceTimersByTimeAsync(0);

        expect(notice).toHaveBeenCalledOnce();
        expect(gets()).toHaveLength(0);
        vi.useRealTimers();
    });

    it('«Guardar e continuar» não fica preso quando a gravação fica pendurada', async () => {
        vi.useFakeTimers();
        const page = mountWith(TextPage);
        page.draft = 'texto';
        await vi.advanceTimersByTimeAsync(0);
        fake().router.visit('/outra');
        await vi.advanceTimersByTimeAsync(0);
        document.body.querySelector<HTMLButtonElement>('[data-testid="unsaved-save"]')!.click();

        await vi.advanceTimersByTimeAsync(STALLED_AFTER_MS);

        expect(dialog()).toBeNull();
        expect(gets()).toHaveLength(0);
        expect(page.draft).toBe('texto');
        vi.useRealTimers();
    });

    it('com o envio do formulário pendurado, sair deixa de esperar e pergunta', async () => {
        vi.useFakeTimers();
        const page = mountWith(FormPage);
        page.form.note = 'texto';
        page.submit();
        fake().router.visit('/antes');
        await vi.advanceTimersByTimeAsync(0);
        expect(dialog()).toBeNull();

        await vi.advanceTimersByTimeAsync(STALLED_AFTER_MS);
        expect(dialog()).not.toBeNull();
        expect(gets()).toHaveLength(0);

        document.body.querySelector<HTMLButtonElement>('[data-testid="unsaved-leave"]')!.click();
        await vi.advanceTimersByTimeAsync(0);
        expect(gets()).toHaveLength(1);
        vi.useRealTimers();
    });

    it('um segundo «Guardar» recusado não muda o que se compara ao fechar o editor', async () => {
        const page = mountWith(FormPage);
        void queueWrite((track) => fake().router.put('/texto', {}, track({})));
        page.form.note = 'enviado';
        page.submit();
        page.form.note = 'enviado e mais';
        page.submit();

        expect(editedSinceSend(page.form)).toBe(true);
        const close = vi.fn();
        page.request(close);
        await flushPromises();
        expect(close).not.toHaveBeenCalled();
    });

    it('repor o formulário deixa de o dar por alterado depois do envio', async () => {
        const page = mountWith(FormPage);
        page.form.note = 'texto';
        page.submit();
        page.form.note = 'texto e mais';
        await page.form.succeed();
        expect(hasLaterEdits(page.form)).toBe(true);

        page.form.reset();

        expect(hasLaterEdits(page.form)).toBe(false);
    });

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
        expect(hasLaterEdits(page.form)).toBe(true);
        fake().router.visit('/outra');
        await flushPromises();
        expect(dialog()).not.toBeNull();
    });
});
