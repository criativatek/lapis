import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, ref } from 'vue';
import UnsavedFormsGuard from '@/components/UnsavedFormsGuard.vue';
import { installPopstateGate } from '@/lib/popstateGate';
import type { InertiaFake } from '@/testing/inertiaFake';
import { resetUnsavedFormsForTests, useUnsavedForm, useUnsavedSource } from './useUnsavedForms';

/**
 * A GUARDA ÚNICA DOS FORMULÁRIOS: o mesmo `useUnsavedChangesGuard` e o mesmo diálogo das Aulas,
 * a responder pelos formulários que se registam. Aqui prova-se o mecanismo; cada formulário de
 * «Educação Especial e Inclusão» tem o seu caso em pages/accompaniment/UnsavedForms.test.ts.
 */
const inertia = vi.hoisted(() => ({ fake: null as unknown }));

vi.mock('@inertiajs/vue3', async () => {
    const { createInertiaFake } = await import('@/testing/inertiaFake');
    const fake = createInertiaFake();

    inertia.fake = fake;

    return { router: fake.router, useForm: fake.useForm };
});

type Fake = InertiaFake;

function fake(): Fake {
    return inertia.fake as Fake;
}

/** Uma página com um formulário de texto, como as de EE/Inclusão. */
const FormPage = defineComponent({
    props: { withSave: { type: Boolean, default: true } },
    setup(props, { expose }) {
        const form = fake().useForm({ note: '' });

        function submit(): void {
            form.post('/acompanhamento/exemplo', { preserveScroll: true });
        }

        const unsaved = useUnsavedForm(form, { label: 'Formulário de exemplo', submit: props.withSave ? submit : undefined });

        expose({ form, submit, unsaved });

        return () => h('textarea', { 'data-testid': 'note', value: form.note, onInput: (event: Event) => (form.note = (event.target as HTMLTextAreaElement).value) });
    },
});

const Shell = defineComponent({
    props: { withSave: { type: Boolean, default: true }, second: { type: Boolean, default: false } },
    setup(props) {
        return () => h('div', [h(FormPage, { ref: 'page', withSave: props.withSave }), props.second ? h(FormPage, { ref: 'other' }) : null, h(UnsavedFormsGuard)]);
    },
});

type PageRef = { form: ReturnType<Fake['useForm']> & { note: string }; submit: () => void; unsaved: { request: (action: () => void) => void } };

function page(wrapper: VueWrapper, name = 'page'): PageRef {
    return wrapper.findComponent({ ref: name }).vm as unknown as PageRef;
}

function button(testid: string): HTMLButtonElement | null {
    return document.body.querySelector(`[data-testid="${testid}"]`);
}

function dialogText(): string {
    return (document.body.querySelector('[data-testid="unsaved-changes-dialog"]')?.textContent ?? '').replace(/\s+/g, ' ').trim();
}

async function type(wrapper: VueWrapper, text: string): Promise<void> {
    await wrapper.find('[data-testid="note"]').setValue(text);
}

function fireBeforeUnload(): Event {
    const event = new Event('beforeunload', { cancelable: true });

    window.dispatchEvent(event);

    return event;
}

/** Deixa o Vue e o diálogo (que entra e sai por etapas) assentarem. */
async function settle(): Promise<void> {
    await flushPromises();
    await nextTick();
    await flushPromises();
}

let wrapper: VueWrapper;

beforeEach(() => {
    resetUnsavedFormsForTests();
    fake().reset();
});

afterEach(() => {
    wrapper?.unmount();
    document.body.innerHTML = '';
    vi.restoreAllMocks();
});

describe('um formulário intacto', () => {
    it('não avisa: nem na navegação, nem ao fechar o separador', async () => {
        wrapper = mount(Shell, { attachTo: document.body });

        expect(fake().router.visit('/changelog')).toBe(true);
        await settle();

        expect(button('unsaved-stay')).toBeNull();
        expect(fireBeforeUnload().defaultPrevented).toBe(false);
    });
});

describe('um formulário com texto por guardar', () => {
    beforeEach(async () => {
        wrapper = mount(Shell, { attachTo: document.body });
        await type(wrapper, 'O aluno leu em voz alta.');
    });

    it('suspende a navegação («Novidades») e pergunta, com o nome do formulário', async () => {
        expect(fake().router.visit('/changelog')).toBe(false);
        await settle();

        expect(dialogText()).toContain('Tens alterações por guardar');
        expect(dialogText()).toContain('Em Formulário de exemplo.');
        expect(fake().visits).toHaveLength(0);
    });

    it('suspende também um pedido que não é GET (mudar de organização, terminar a sessão)', async () => {
        expect(fake().router.post('/organizations/switch', { organization: 'x' })).toBe(false);
        await settle();

        expect(button('unsaved-stay')).not.toBeNull();
    });

    it('pede a proteção nativa do browser ao fechar ou recarregar o separador', () => {
        expect(fireBeforeUnload().defaultPrevented).toBe(true);
    });

    it('«Continuar a editar» fecha o aviso e o texto fica como estava', async () => {
        fake().router.visit('/changelog');
        await settle();
        button('unsaved-stay')?.click();
        await settle();

        expect(button('unsaved-stay')).toBeNull();
        expect(page(wrapper).form.note).toBe('O aluno leu em voz alta.');
        expect(fake().visits).toHaveLength(0);
    });

    it('«Sair sem guardar» repõe o formulário e segue para onde se ia', async () => {
        fake().router.visit('/changelog');
        await settle();
        button('unsaved-leave')?.click();
        await settle();

        expect(page(wrapper).form.note).toBe('');
        expect(fake().visits.map((visit) => visit.url)).toEqual([`${window.location.origin}/changelog`]);
    });

    it('«Guardar e continuar» grava primeiro e só segue quando o servidor aceita', async () => {
        fake().router.visit('/changelog');
        await settle();
        button('unsaved-save')?.click();
        await settle();

        expect(page(wrapper).form.requests).toHaveLength(1);
        expect(page(wrapper).form.requests[0].url).toBe('/acompanhamento/exemplo');
        expect(fake().visits).toHaveLength(0);

        await page(wrapper).form.succeed();
        await settle();
        await settle();

        expect(fake().visits.map((visit) => visit.url)).toEqual([`${window.location.origin}/changelog`]);
        expect(button('unsaved-stay')).toBeNull();
    });

    it('«Guardar e continuar» com erros do servidor fica onde estava, com o texto', async () => {
        fake().router.visit('/changelog');
        await settle();
        button('unsaved-save')?.click();
        await settle();
        page(wrapper).form.fail({ note: 'Demasiado longo.' });
        await settle();
        await settle();

        expect(fake().visits).toHaveLength(0);
        expect(button('unsaved-stay')).toBeNull();
        expect(page(wrapper).form.note).toBe('O aluno leu em voz alta.');
    });

    it('a gravação do próprio formulário nunca é interrogada, e depois de aceite já não avisa', async () => {
        page(wrapper).submit();
        await settle();

        expect(button('unsaved-stay')).toBeNull();
        expect(page(wrapper).form.requests).toHaveLength(1);

        await page(wrapper).form.succeed();

        expect(fake().router.visit('/changelog')).toBe(true);
        expect(fireBeforeUnload().defaultPrevented).toBe(false);
    });

    it('uma recarga parcial da própria página e um pré-carregamento passam', () => {
        expect(fake().router.get(window.location.pathname, {}, { only: ['students'] })).toBe(true);
        expect(fake().fireBefore('get', '/changelog', { prefetch: true })).toBe(true);
    });

    it('deixa de avisar quando o formulário sai do ecrã', async () => {
        wrapper.unmount();

        expect(fireBeforeUnload().defaultPrevented).toBe(false);
    });
});

describe('o botão «voltar» do browser', () => {
    // Como no arranque da aplicação (app.ts): a porta do `popstate` instala-se antes do Inertia.
    installPopstateGate();

    function pop(): PopStateEvent {
        const event = new PopStateEvent('popstate', { state: { page: {} } });

        window.dispatchEvent(event);

        return event;
    }

    it('com o formulário intacto, não se mete: o Inertia recebe o evento', () => {
        const inertiaListener = vi.fn();
        window.addEventListener('popstate', inertiaListener);
        const go = vi.spyOn(window.history, 'go').mockImplementation(() => undefined);

        wrapper = mount(Shell, { attachTo: document.body });
        pop();

        expect(inertiaListener).toHaveBeenCalledTimes(1);
        expect(go).not.toHaveBeenCalled();
        window.removeEventListener('popstate', inertiaListener);
    });

    it('com texto por guardar, trava o passo antes do Inertia, repõe o endereço e pergunta', async () => {
        const inertiaListener = vi.fn();
        window.addEventListener('popstate', inertiaListener);
        const go = vi.spyOn(window.history, 'go').mockImplementation(() => undefined);

        wrapper = mount(Shell, { attachTo: document.body });
        await type(wrapper, 'Texto a meio.');

        pop();
        await settle();

        // O Inertia não chegou a saber; o endereço volta a ser o do formulário.
        expect(inertiaListener).not.toHaveBeenCalled();
        expect(go).toHaveBeenCalledWith(1);
        expect(button('unsaved-stay')).not.toBeNull();

        // A reposição também dispara um `popstate`: é engolido.
        pop();
        expect(inertiaListener).not.toHaveBeenCalled();

        // «Sair sem guardar» repete o passo — e esse já chega ao Inertia.
        button('unsaved-leave')?.click();
        await settle();
        expect(go).toHaveBeenLastCalledWith(-1);

        pop();
        expect(inertiaListener).toHaveBeenCalledTimes(1);
        window.removeEventListener('popstate', inertiaListener);
    });

    it('«Continuar a editar» deixa tudo como estava', async () => {
        const go = vi.spyOn(window.history, 'go').mockImplementation(() => undefined);

        wrapper = mount(Shell, { attachTo: document.body });
        await type(wrapper, 'Texto a meio.');
        pop();
        pop();
        await settle();
        button('unsaved-stay')?.click();
        await settle();

        expect(go).toHaveBeenCalledTimes(1);
        expect(page(wrapper).form.note).toBe('Texto a meio.');
    });
});

describe('vários formulários e formulários sem uma gravação única', () => {
    it('sem `submit`, o aviso só deixa ficar ou sair', async () => {
        wrapper = mount(Shell, { props: { withSave: false }, attachTo: document.body });
        await type(wrapper, 'Texto.');
        fake().router.visit('/changelog');
        await settle();

        expect(button('unsaved-stay')).not.toBeNull();
        expect(button('unsaved-leave')).not.toBeNull();
        expect(button('unsaved-save')).toBeNull();
    });

    it('com dois formulários mexidos pergunta uma só vez, pelos dois', async () => {
        wrapper = mount(Shell, { props: { second: true }, attachTo: document.body });

        const notes = wrapper.findAll('[data-testid="note"]');
        await notes[0].setValue('Um.');
        await notes[1].setValue('Dois.');
        fake().router.visit('/changelog');
        await settle();

        expect(document.body.querySelectorAll('[data-testid="unsaved-changes-dialog"]')).toHaveLength(1);
        expect(dialogText()).toContain('Em 2 formulários desta página.');

        button('unsaved-leave')?.click();
        await settle();

        expect(page(wrapper).form.note).toBe('');
        expect(page(wrapper, 'other').form.note).toBe('');
    });
});

describe('fechar um diálogo ou cancelar uma edição (`request`)', () => {
    it('corre logo com o formulário intacto e pergunta com texto por guardar — só por esse formulário', async () => {
        wrapper = mount(Shell, { props: { second: true }, attachTo: document.body });

        const close = vi.fn();
        page(wrapper).unsaved.request(close);
        expect(close).toHaveBeenCalledTimes(1);

        const notes = wrapper.findAll('[data-testid="note"]');
        await notes[0].setValue('Um.');
        await notes[1].setValue('Dois.');

        page(wrapper).unsaved.request(close);
        await settle();

        expect(close).toHaveBeenCalledTimes(1);
        expect(dialogText()).toContain('Em Formulário de exemplo.');

        button('unsaved-leave')?.click();
        await settle();

        expect(close).toHaveBeenCalledTimes(2);
        expect(page(wrapper).form.note).toBe('');
        // O outro formulário não era o que se estava a fechar: fica como estava.
        expect(page(wrapper, 'other').form.note).toBe('Dois.');
    });

    it('sem a guarda montada (um componente isolado), corre logo', () => {
        const Lone = defineComponent({
            setup(_, { expose }) {
                const dirty = ref(true);

                expose(useUnsavedSource({ isDirty: () => dirty.value, isSubmitting: () => false, discard: () => {} }));

                return () => h('div');
            },
        });
        const lone = mount(Lone);
        const action = vi.fn();

        (lone.vm as unknown as { request: (action: () => void) => void }).request(action);

        expect(action).toHaveBeenCalledTimes(1);
        lone.unmount();
    });
});
