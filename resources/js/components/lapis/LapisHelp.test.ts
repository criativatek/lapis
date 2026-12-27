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
import LapisPresenceChoice from '@/components/lapis/LapisPresenceChoice.vue';
import { HIDDEN_KEY, PRESENCE_KEY, useLapisHelp } from '@/composables/useLapisHelp';
import { assetName, variantFor, widthFor } from '@/lib/lapis/assets';

const lapisProps = (overrides: Record<string, unknown> = {}) => ({
    lapisCharacter: { figure: true, articles: [], newAccount: true, extended: false, base: '/lapis-local', assets: [], ...overrides },
});

/** A barra de topo, o conteúdo da página (opcional) e o que flutua. */
const shell = (content: ReturnType<typeof h>[] = []) => defineComponent({ setup: () => () => h('div', [h(LapisHeaderHelp), ...content, h(LapisHelp)]) });

const welcome = () => h(LapisMoment, { id: 'welcome', attitude: 2, title: 'Boas-vindas', firstPhase: true }, () => 'Texto');
const emptyFigure = () => h(LapisFigure, { attitude: 5, height: 72, context: 'empty' }, { fallback: () => h('i', { 'data-icon': '' }) });

let wrapper: ReturnType<typeof mount> | null = null;

async function render(props: Record<string, unknown> = lapisProps(), content: ReturnType<typeof h>[] = []) {
    page.props = props;
    wrapper = mount(shell(content), { attachTo: document.body });
    await flushPromises();

    return wrapper;
}

const access = () => document.querySelector<HTMLButtonElement>('[data-lapis-access]');
const header = () => document.querySelector<HTMLButtonElement>('[data-lapis-header-help]');
const panel = () => document.querySelector<HTMLElement>('[data-lapis-panel]');
/** As figuras que se veem: as de um contentor `invisible` não contam. */
const figures = () => [...document.querySelectorAll<HTMLElement>('[data-lapis-character]')].filter((figure) => !figure.closest('.invisible'));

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

describe('chave desligada (sem a prop do servidor)', () => {
    it('não desenha nada do Lápis e deixa o «Reportar problema» como está', async () => {
        await render({}, [emptyFigure(), welcome()]);

        expect(document.querySelector('[data-lapis-access], [data-lapis-header-help], [data-lapis-character], [data-lapis-panel], [data-lapis-moment]')).toBeNull();
        expect(document.querySelector('[data-original-launcher]')).not.toBeNull();
        expect(document.querySelector('[data-icon]')).not.toBeNull();
    });
});

describe('«Ajuda» está sempre na barra de topo', () => {
    it.each(['completo', 'discreto', 'desligado'])('na presença «%s», com texto e sem esconder por largura', async (value) => {
        localStorage.setItem(PRESENCE_KEY, value);
        await render();

        expect(header()!.textContent?.trim()).toBe('Ajuda');
        expect(header()!.className).not.toMatch(/md:hidden|sr-only/);
    });

    it('também numa página de ausência, onde não há figura em lado nenhum, nem no painel', async () => {
        localStorage.setItem(PRESENCE_KEY, 'completo');
        await render(lapisProps({ figure: false, extended: true }), [emptyFigure()]);

        expect(header()!.textContent?.trim()).toBe('Ajuda');
        await click(header());
        expect(panel()).not.toBeNull();
        expect(access()).toBeNull();
        expect(document.querySelector('[data-lapis-character]')).toBeNull();
    });

    it('não há botão flutuante de reportar; o pedido da barra de topo abre o reporte', async () => {
        await render();
        expect(document.querySelector('[data-original-launcher]')).toBeNull();

        useLapisHelp().requestReport({ currentTarget: header() } as unknown as Event);
        await flushPromises();
        expect(openReporter).toHaveBeenCalledOnce();
    });
});

describe('UMA figura de cada vez', () => {
    const atMostOne = () => expect(figures().length).toBeLessThanOrEqual(1);

    it('com figura no conteúdo, o canto não existe', async () => {
        await render(lapisProps(), [welcome()]);

        expect(figures().map((figure) => figure.dataset.lapisContext)).toEqual(['moment']);
        expect(access()).toBeNull();
    });

    it('ao dispensar o acolhimento, o canto volta', async () => {
        await render(lapisProps(), [welcome()]);
        await click(document.querySelector('[data-lapis-moment] button'));

        expect(figures().map((figure) => figure.dataset.lapisContext)).toEqual(['corner']);
    });

    it('com o painel aberto só se vê a do painel', async () => {
        await render(lapisProps(), [welcome()]);
        await click(header());
        atMostOne();
        expect(figures()[0].dataset.lapisContext).toBe('panel');

        await escape();
        atMostOne();
        expect(figures()[0].dataset.lapisContext).toBe('moment');
    });

    it('duas figuras de conteúdo na mesma página: só a primeira se desenha', async () => {
        await render(lapisProps({ extended: true }), [welcome(), emptyFigure()]);

        expect(figures()).toHaveLength(1);
    });

    it('a partir do canto, o painel esconde a figura do canto', async () => {
        await render();
        atMostOne();
        await click(access());
        atMostOne();
        expect(figures()[0].dataset.lapisContext).toBe('panel');
    });
});

describe('presença', () => {
    it('por omissão: conta nova «completa», conta existente «discreta»', async () => {
        await render(lapisProps({ newAccount: true }));
        expect(access()).not.toBeNull();
        wrapper!.unmount();
        document.body.innerHTML = '';

        await render(lapisProps({ newAccount: false }));
        expect(access()).toBeNull();
    });

    it('discreta: sem canto e sem figura no conteúdo; a figura só dentro do painel', async () => {
        localStorage.setItem(PRESENCE_KEY, 'discreto');
        await render(lapisProps({ extended: true }), [emptyFigure()]);

        expect(access()).toBeNull();
        expect(figures()).toHaveLength(0);
        await click(header());
        expect(figures().map((figure) => figure.dataset.lapisContext)).toEqual(['panel']);
    });

    it('desligada: nem no painel; quem tinha ocultado no primeiro protótipo continua sem figura', async () => {
        localStorage.setItem(HIDDEN_KEY, '1');
        await render();
        await click(header());

        expect(access()).toBeNull();
        expect(figures()).toHaveLength(0);
    });

    it('a escolha está fora do painel, e guarda-se no browser', async () => {
        await render();
        await click(header());
        expect(panel()!.querySelector('[data-lapis-presence]')).toBeNull();
        expect(panel()!.querySelector('[data-lapis-preference]')?.getAttribute('href')).toBe('/settings/appearance');

        page.props = lapisProps();
        const choice = mount(LapisPresenceChoice);
        await flushPromises();
        await choice.find('input[value="desligado"]').setValue();
        expect(localStorage.getItem(PRESENCE_KEY)).toBe('desligado');
    });
});

describe('o canto', () => {
    it('tem nome, rótulo «Ajuda» ao passar e ao focar, e só abre por gesto', async () => {
        await render();
        const button = access()!;

        expect(button.tagName).toBe('BUTTON');
        expect(button.getAttribute('aria-label')).toBe('Abrir ajuda do Lápis');
        const label = button.querySelector('[data-lapis-access-label]')!;
        expect(label.textContent?.trim()).toBe('Ajuda');
        expect(label.className).toContain('group-hover:opacity-100');
        expect(label.className).toContain('group-focus-visible:opacity-100');

        button.dispatchEvent(new MouseEvent('mouseenter'));
        button.focus();
        await flushPromises();
        expect(panel()).toBeNull();

        await click(button);
        expect(panel()).not.toBeNull();
        expect(button.getAttribute('aria-expanded')).toBe('true');
        await escape();
        expect(document.activeElement).toBe(button);
    });

    it('revela por transform e sem transição com movimento reduzido', async () => {
        await render();
        const slider = access()!.querySelector('[data-lapis-access-figure]')!.className;

        expect(slider).toContain('group-hover:translate-x-0');
        expect(slider).toContain('group-focus-visible:translate-x-0');
        expect(slider).toContain('motion-reduce:transition-none');
    });
});

describe('o painel', () => {
    it('só tem ajuda local: artigos, pesquisa, Centro de Ajuda e reporte; nada de IA', async () => {
        await render(lapisProps({ articles: [{ id: 'classes.create', title: 'Criar uma turma', summary: 'Como.' }] }));
        await click(header());

        expect(panel()!.querySelector('[data-lapis-articles]')?.textContent).toContain('Criar uma turma');
        expect(panel()!.querySelector('input[type="search"]')).not.toBeNull();
        expect(panel()!.querySelector('[data-lapis-help-center]')?.getAttribute('href')).toBe('/help');
        expect(panel()!.textContent).not.toMatch(/\bIA\b|assistente|inteligência|a analisar/i);
        expect(panel()!.querySelector('[data-lapis-character="5"]')).not.toBeNull();
    });

    it('«Reportar problema» fecha o painel, abre o reporte e devolve o foco', async () => {
        await render();
        header()!.focus();
        await click(header());
        await click(panel()!.querySelector('[data-lapis-report]'));

        expect(panel()).toBeNull();
        expect(openReporter).toHaveBeenCalledOnce();

        vi.useFakeTimers();
        closeReporter();
        await vi.advanceTimersByTimeAsync(60);
        vi.useRealTimers();
        expect(document.activeElement).toBe(header());
    });
});

describe('o acolhimento', () => {
    it('mostra-se uma vez, e o texto não depende da figura', async () => {
        localStorage.setItem(PRESENCE_KEY, 'desligado');
        await render(lapisProps(), [welcome()]);
        expect(document.querySelector('[data-lapis-moment]')?.textContent).toContain('Texto');
        expect(figures()).toHaveLength(0);

        wrapper!.unmount();
        document.body.innerHTML = '';
        await render(lapisProps(), [welcome()]);
        expect(document.querySelector('[data-lapis-moment]')).toBeNull();
    });

    it('fora da primeira fase, a figura só aparece com a opção de ensaio', async () => {
        await render(lapisProps({ extended: false }), [emptyFigure()]);
        expect(document.querySelector('[data-lapis-context="empty"]')).toBeNull();
        expect(document.querySelector('[data-icon]')).not.toBeNull();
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
