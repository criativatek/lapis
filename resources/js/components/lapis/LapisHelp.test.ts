import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';

const page = reactive({
    url: '/dashboard',
    props: {} as Record<string, unknown>,
});

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent: define, h: create } = await import('vue');

    return {
        usePage: () => page,
        Link: define({
            props: { href: { type: String, required: true } },
            setup: (props, { slots }) => () => create('a', { href: props.href }, slots.default?.()),
        }),
    };
});

const openReporter = vi.fn();
let closeReporter = () => {};

vi.mock('@/components/IssueReporter.vue', async () => {
    const { defineComponent: define, h: create } = await import('vue');

    return {
        default: define({
            props: { launcher: { type: Boolean, default: true } },
            emits: ['closed'],
            setup(props, { expose, emit }) {
                expose({ openReporter });
                closeReporter = () => emit('closed');

                return () => (props.launcher ? create('button', { 'data-original-launcher': '' }, 'Reportar problema') : null);
            },
        }),
    };
});

import LapisCharacter from '@/components/lapis/LapisCharacter.vue';
import LapisFigure from '@/components/lapis/LapisFigure.vue';
import LapisHeaderHelp from '@/components/lapis/LapisHeaderHelp.vue';
import LapisHelp from '@/components/lapis/LapisHelp.vue';
import LapisMoment from '@/components/lapis/LapisMoment.vue';
import { CORNER_KEY, HIDDEN_KEY, PRESENCE_KEY, useLapisHelp } from '@/composables/useLapisHelp';
import { assetName, variantFor, widthFor } from '@/lib/lapis/assets';

const lapisProps = (overrides: Record<string, unknown> = {}) => ({
    lapisCharacter: { articles: [], assistant: false, corner: true, base: '/lapis-local', assets: [], ...overrides },
});

const Shell = defineComponent({ setup: () => () => h('div', [h(LapisHeaderHelp), h(LapisHelp)]) });

let wrapper: ReturnType<typeof mount> | null = null;

async function render(props: Record<string, unknown> = lapisProps()) {
    page.props = props;
    wrapper = mount(Shell, { attachTo: document.body });
    await flushPromises();

    return wrapper;
}

const access = () => document.querySelector<HTMLButtonElement>('[data-lapis-access]');
const header = () => document.querySelector<HTMLButtonElement>('[data-lapis-header-help]');
const panel = () => document.querySelector<HTMLElement>('[data-lapis-panel]');

async function click(element: HTMLElement | null) {
    expect(element).not.toBeNull();
    element!.click();
    await flushPromises();
}

async function escape() {
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', cancelable: true }));
    await flushPromises();
}

beforeEach(() => {
    localStorage.clear();
    openReporter.mockClear();
    page.url = '/dashboard';
});

afterEach(async () => {
    await useLapisHelp().closePanel(false);
    wrapper?.unmount();
    wrapper = null;
    document.body.innerHTML = '';
});

describe('chave desligada ou página de ausência (sem a prop do servidor)', () => {
    it('não desenha nada do Lápis e deixa o «Reportar problema» como está', async () => {
        await render({});

        expect(document.querySelector('[data-lapis-access], [data-lapis-header-help], [data-lapis-character], [data-lapis-panel]')).toBeNull();
        expect(document.querySelector('[data-original-launcher]')).not.toBeNull();
    });

    it('não mostra «Ajuda» mesmo que o professor o tenha ocultado antes', async () => {
        localStorage.setItem(HIDDEN_KEY, '1');
        await render({});

        expect(header()).toBeNull();
    });

    it('retira o Lápis quando se navega para uma página de ausência, e fecha o painel', async () => {
        await render();
        await click(access());
        page.url = '/classes/x/instruments/create';
        page.props = {};
        await flushPromises();

        expect(access()).toBeNull();
        expect(panel()).toBeNull();
        expect(document.querySelector('[data-original-launcher]')).not.toBeNull();
    });
});

describe('o acesso no canto', () => {
    it('tem nome, estado expandido, área de 44 px e só abre por gesto', async () => {
        await render();
        const button = access()!;

        expect(button.tagName).toBe('BUTTON');
        expect(button.getAttribute('aria-label')).toBe('Abrir ajuda do Lápis');
        expect(button.getAttribute('aria-expanded')).toBe('false');
        expect(button.style.height).toBe('72px');
        expect(button.style.width).toBe('46px');
        expect(panel()).toBeNull();

        // Passar o rato e focar não abrem nada.
        button.dispatchEvent(new MouseEvent('mouseenter'));
        button.focus();
        await flushPromises();
        expect(panel()).toBeNull();

        await click(button);
        expect(panel()).not.toBeNull();
        expect(button.getAttribute('aria-expanded')).toBe('true');
    });

    it('revela por transform, também com o foco, e sem transição com movimento reduzido', async () => {
        await render();
        const slider = access()!.firstElementChild!.className;

        expect(slider).toContain('translate-x-1/5');
        expect(slider).toContain('group-hover:translate-x-0');
        expect(slider).toContain('group-focus-visible:translate-x-0');
        expect(slider).toContain('motion-reduce:transition-none');
    });

    it('substitui o botão «Reportar problema» no mesmo canto', async () => {
        await render();

        expect(document.querySelector('[data-original-launcher]')).toBeNull();
        // Nada do Lápis se faz passar pelo botão de reportar (as variantes visuais movem-no).
        expect(document.querySelector('[data-issue-launcher]')).toBeNull();
    });
});

describe('o painel', () => {
    it('leva o foco ao Fechar, e Escape e Fechar devolvem-no ao acionador', async () => {
        await render();
        access()!.focus();
        await click(access());
        expect(document.activeElement?.getAttribute('aria-label')).toBe('Fechar');

        await escape();
        expect(panel()).toBeNull();
        expect(document.activeElement).toBe(access());

        await click(access());
        await click(panel()!.querySelector('[aria-label="Fechar"]'));
        expect(panel()).toBeNull();
        expect(document.activeElement).toBe(access());
    });

    it('mostra a atitude 01 (sem artigos) com a figura provisória, decorativa', async () => {
        await render();
        await click(access());
        const figure = panel()!.querySelector('[data-lapis-character="1"]')!;

        expect(figure.getAttribute('aria-hidden')).toBe('true');
        expect(figure.querySelector('[data-lapis-figure="provisório"]')).not.toBeNull();
    });

    it('sem artigos liga ao Centro de Ajuda; com artigos lista-os', async () => {
        await render();
        await click(access());
        expect(panel()!.querySelector('[data-lapis-articles]')).toBeNull();
        expect(panel()!.querySelector('[data-lapis-help-center]')?.getAttribute('href')).toBe('/help');
        wrapper!.unmount();
        await useLapisHelp().closePanel(false);
        document.body.innerHTML = '';

        await render(lapisProps({ articles: [{ id: 'classes.create', title: 'Criar uma turma', summary: 'Como.' }] }));
        await click(access());
        expect(panel()!.querySelector('[data-lapis-articles]')?.textContent).toContain('Criar uma turma');
    });

    it('sem IA não há assistente, caixa de conversa nem estados de análise', async () => {
        await render();
        await click(access());

        expect(panel()!.querySelector('[data-lapis-assistant]')).toBeNull();
        // A única entrada é a pesquisa no Centro de Ajuda (e a escolha de presença).
        expect(panel()!.querySelector('textarea, input[type="text"]')).toBeNull();
        expect(panel()!.querySelector('input[type="search"]')).not.toBeNull();
        expect(panel()!.textContent).not.toMatch(/a analisar|a preparar|assistente/i);
    });

    it('com a IA disponível mostra uma entrada separada e identificada', async () => {
        await render(lapisProps({ assistant: true }));
        await click(access());

        const assistant = panel()!.querySelector('[data-lapis-assistant]')!;
        expect(assistant.textContent).toContain('Assistente com IA');
        expect(assistant.textContent).toContain('à parte do Lápis');
        expect(assistant.querySelector('[data-lapis-character]')).toBeNull();
    });

    it('«Reportar problema» fecha o painel e abre o reporte', async () => {
        await render();
        await click(access());
        await click(panel()!.querySelector('[data-lapis-report]'));

        expect(panel()).toBeNull();
        expect(openReporter).toHaveBeenCalledOnce();

        // Ao fechar o reporte, o foco volta ao acionador do Lápis.
        vi.useFakeTimers();
        closeReporter();
        await vi.advanceTimersByTimeAsync(60);
        vi.useRealTimers();
        expect(document.activeElement).toBe(access());
    });
});

const choose = (value: string) => click(panel()!.querySelector<HTMLInputElement>(`[data-lapis-presence] input[value="${value}"]`));

describe('presença: completa, discreta, desligada', () => {
    it('desligada guarda no browser, deixa «Ajuda» em texto e é reversível no mesmo painel', async () => {
        await render();
        await click(access());
        await choose('desligado');

        expect(localStorage.getItem(PRESENCE_KEY)).toBe('desligado');
        expect(access()).toBeNull();
        expect(document.querySelector('[data-lapis-character]')).toBeNull();
        expect(header()!.textContent?.trim()).toBe('Ajuda');
        expect(header()!.className).not.toContain('md:hidden');

        // O acionador desapareceu: o foco vai para o acesso textual.
        await escape();
        expect(document.activeElement).toBe(header());

        await click(header());
        expect(panel()!.querySelector('[data-lapis-character]')).toBeNull();
        await choose('completo');
        expect(access()).not.toBeNull();
    });

    it('discreta mantém o acesso, mais pequeno e mais recolhido', async () => {
        localStorage.setItem(PRESENCE_KEY, 'discreto');
        await render();

        expect(access()!.style.height).toBe('48px');
        expect(access()!.firstElementChild!.className).toContain('translate-x-2/5');
    });

    it('respeita quem tinha ocultado no primeiro protótipo, e não volta sozinho', async () => {
        localStorage.setItem(HIDDEN_KEY, '1');
        await render();
        expect(access()).toBeNull();

        page.url = '/classes';
        page.props = lapisProps();
        await flushPromises();
        expect(access()).toBeNull();
    });

    it('em ecrã estreito o acesso está na barra de topo, mesmo visível', async () => {
        await render();

        expect(header()!.className).toContain('md:hidden');
        expect(access()!.className).toContain('hidden');
        expect(access()!.className).toContain('md:block');
    });

    it('a posição «topo» do protótipo leva a figura para a barra e não flutua nada', async () => {
        localStorage.setItem(CORNER_KEY, JSON.stringify({ position: 'topo' }));
        await render();

        expect(access()).toBeNull();
        expect(header()!.querySelector('[data-lapis-character="1"]')).not.toBeNull();
    });

    it('numa lista só com estado vazio não há acesso nem painel, e o reporte fica como está', async () => {
        await render(lapisProps({ corner: false }));

        expect(access()).toBeNull();
        expect(header()).toBeNull();
        expect(document.querySelector('[data-original-launcher]')).not.toBeNull();
    });
});

describe('a figura dentro das páginas', () => {
    const figure = () => mount(LapisFigure, { props: { attitude: 5, height: 96, context: 'empty' }, slots: { fallback: '<i data-icon />' } });

    it('só na presença completa; nas outras fica o ícone de sempre', async () => {
        page.props = lapisProps();
        const full = figure();
        await flushPromises();
        expect(full.find('[data-lapis-character="5"]').exists()).toBe(true);
        expect(full.find('[data-icon]').exists()).toBe(false);

        useLapisHelp().setPresence('discreto');
        await flushPromises();
        expect(full.find('[data-lapis-character]').exists()).toBe(false);
        expect(full.find('[data-icon]').exists()).toBe(true);
    });

    it('sem a prop do servidor não há figura', async () => {
        page.props = {};
        const off = figure();
        await flushPromises();
        expect(off.find('[data-lapis-character]').exists()).toBe(false);
        expect(off.find('[data-icon]').exists()).toBe(true);
    });

    it('a mensagem ocasional dispensa-se de vez, e o texto não depende da figura', async () => {
        page.props = lapisProps();
        localStorage.setItem(PRESENCE_KEY, 'desligado');
        const moment = () => mount(LapisMoment, { props: { id: 'x', attitude: 6, title: 'A primeira turma está criada' }, slots: { default: 'Texto' } });

        const first = moment();
        await flushPromises();
        expect(first.text()).toContain('Texto');
        expect(first.find('[data-lapis-character]').exists()).toBe(false);
        await first.find('button').trigger('click');
        expect(first.find('[data-lapis-moment]').exists()).toBe(false);

        const again = moment();
        await flushPromises();
        expect(again.find('[data-lapis-moment]').exists()).toBe(false);
    });
});

describe('a figura e os recursos definitivos', () => {
    it('escolhe C+ até 96 px e C acima', () => {
        expect(variantFor(96)).toBe('c-mais');
        expect(variantFor(97)).toBe('c');
        expect(assetName(11, 72)).toBe('lapis-11-discreto-direita-c-mais.webp');
        expect(widthFor(11, 72)).toBe(46);
        expect(assetName(1, 360)).toBe('lapis-01-sereno-c.webp');
    });

    it('só pede o ficheiro que existe, e recai na figura provisória se falhar', async () => {
        const missing = mount(LapisCharacter, { props: { attitude: 11, height: 72, context: 'corner' } });
        expect(missing.find('img').exists()).toBe(false);

        const present = mount(LapisCharacter, {
            props: { attitude: 11, height: 72, context: 'corner', assets: ['lapis-11-discreto-direita-c-mais.webp'] },
        });
        const image = present.find('img');
        expect(image.attributes('src')).toBe('/lapis-local/lapis-11-discreto-direita-c-mais.webp');
        expect(image.attributes('alt')).toBe('');
        expect(image.attributes('height')).toBe('72');

        await image.trigger('error');
        expect(present.find('[data-lapis-figure="provisório"]').exists()).toBe(true);
    });
});
