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
        router: { get: vi.fn(), put: (...args: unknown[]) => put(...args) },
        Link: define({
            props: { href: { type: String, required: true } },
            setup: (props, { slots }) => () => create('a', { href: props.href }, slots.default?.()),
        }),
    };
});

const openReporter = vi.fn();
const put = vi.fn();
let closeReporter = () => {};

vi.mock('@/routes/settings/lapis-presence', () => ({ update: () => ({ url: '/settings/lapis-presence' }) }));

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
import LapisHeaderHelp from '@/components/lapis/LapisHeaderHelp.vue';
import LapisHelp from '@/components/lapis/LapisHelp.vue';
import LapisMoment from '@/components/lapis/LapisMoment.vue';
import LapisPresenceChoice from '@/components/lapis/LapisPresenceChoice.vue';
import { useLapisHelp } from '@/composables/useLapisHelp';
import { assetName, widthFor } from '@/lib/lapis/assets';

/** `active` como o servidor o calcula. */
const withActive = (lapis: Record<string, unknown>) => ({ active: lapis.available === true && lapis.presence !== 'desligado', ...lapis });

const lapisProps = (overrides: Record<string, unknown> = {}) => ({
    auth: { user: { id: 7 } },
    lapisCharacter: withActive({ available: true, figure: true, presence: 'completo', articles: [], newAccount: true, base: '/lapis', ...overrides }),
});

/** A barra de topo, o conteúdo da página (opcional) e o que flutua. */
const shell = (content: ReturnType<typeof h>[] = []) => defineComponent({ setup: () => () => h('div', [h(LapisHeaderHelp), ...content, h(LapisHelp)]) });

const welcome = () => h(LapisMoment, { title: 'Boas-vindas' }, () => 'Texto');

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
    put.mockClear();
    useLapisHelp().broken.value = false;
    page.url = '/dashboard';
});

afterEach(async () => {
    await useLapisHelp().closePanel(false);
    wrapper?.unmount();
    wrapper = null;
    document.body.innerHTML = '';
});

describe('interruptor desligado (sem a prop do servidor)', () => {
    it('não desenha nada do Lápis e deixa o «Reportar problema» como está', async () => {
        await render({}, [welcome()]);

        expect(document.querySelector('[data-lapis-access], [data-lapis-header-help], [data-lapis-character], [data-lapis-panel], [data-lapis-moment]')).toBeNull();
        expect(document.querySelector('[data-original-launcher]')).not.toBeNull();
    });
});

describe('presença desligada: a interface é a de sempre', () => {
    it('sem «Ajuda» na barra, sem painel nem canto, e com o botão flutuante de reportar', async () => {
        await render(lapisProps({ presence: 'desligado' }));

        expect(document.querySelector('[data-lapis-header-help], [data-lapis-panel], [data-lapis-access], [data-lapis-character]')).toBeNull();
        expect(document.querySelector('[data-original-launcher]')).not.toBeNull();
    });
});

describe('com o Lápis ligado, «Ajuda» está na barra de topo', () => {
    it.each(['completo', 'discreto'])('na presença «%s», com o nome «Ajuda» e só o ícone no telemóvel', async (value) => {
        await render(lapisProps({ presence: value }));

        // O nome acessível é sempre «Ajuda»; o texto só se esconde visualmente abaixo de `sm`.
        expect(header()!.textContent?.trim()).toBe('Ajuda');
        expect(header()!.className).not.toMatch(/md:hidden|(^|\s)sr-only/);
        expect(header()!.querySelector('span')!.className).toBe('max-sm:sr-only');
        expect(header()!.className).toContain('min-h-11');
        expect(header()!.className).toContain('min-w-11');
    });

    it('também numa página de ausência, onde não há figura em lado nenhum, nem no painel', async () => {
        await render(lapisProps({ figure: false }), [welcome()]);

        await click(header());
        expect(panel()).not.toBeNull();
        expect(access()).toBeNull();
        expect(panel()!.querySelector('[data-lapis-character]')).toBeNull();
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

    it('com figura no acolhimento, o canto não existe', async () => {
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

    it('a partir do canto, o painel esconde a figura do canto', async () => {
        await render();
        atMostOne();
        await click(access());
        atMostOne();
        expect(figures()[0].dataset.lapisContext).toBe('panel');
    });
});

describe('presença', () => {
    it('desligada (escolha expressa): nenhuma figura, nem em conta nova, nem no painel', async () => {
        await render(lapisProps({ presence: 'desligado' }), [welcome()]);
        expect(figures()).toHaveLength(0);
        expect(access()).toBeNull();
        expect(header()).toBeNull();
    });

    it('discreta: sem canto e sem figura no conteúdo; a figura só dentro do painel', async () => {
        await render(lapisProps({ presence: 'discreto' }), [welcome()]);

        expect(access()).toBeNull();
        expect(figures()).toHaveLength(0);
        await click(header());
        expect(figures().map((figure) => figure.dataset.lapisContext)).toEqual(['panel']);
    });

    it('a escolha está fora do painel e vai para o servidor, sem nada no browser', async () => {
        await render();
        await click(header());
        expect(panel()!.querySelector('[data-lapis-presence]')).toBeNull();
        expect(panel()!.querySelector('[data-lapis-preference]')?.getAttribute('href')).toBe('/settings/appearance');

        const choice = mount(LapisPresenceChoice);
        await choice.find('input[value="desligado"]').setValue();
        expect(put).toHaveBeenCalledWith('/settings/lapis-presence', { presence: 'desligado' }, expect.anything());
        expect(localStorage.length).toBe(0);
    });

    it('sem recursos no servidor fica tudo como sem o Lápis, sem imagens nem escolha', async () => {
        await render(lapisProps({ available: false, figure: false }), [welcome()]);

        expect(document.querySelector('[data-lapis-header-help], [data-lapis-character], img, [data-lapis-moment]')).toBeNull();
        expect(access()).toBeNull();
        expect(document.querySelector('[data-original-launcher]')).not.toBeNull();
        expect(mount(LapisPresenceChoice).find('fieldset').exists()).toBe(false);
    });
});

describe('o canto', () => {
    it('tem nome, rótulo «Ajuda» ao passar e ao focar, e só abre por gesto', async () => {
        await render();
        const button = access()!;

        expect(button.tagName).toBe('BUTTON');
        // 44×72 px (o manual pede pelo menos 44×44).
        expect(button.className).toContain('w-11');
        expect(button.className).toContain('h-18');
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
    it('mostra-se uma vez a cada conta, e o texto não depende da figura', async () => {
        await render(lapisProps({ presence: 'desligado' }), [welcome()]);
        expect(document.querySelector('[data-lapis-moment]')?.textContent).toContain('Texto');

        wrapper!.unmount();
        document.body.innerHTML = '';
        await render(lapisProps({ presence: 'desligado' }), [welcome()]);
        expect(document.querySelector('[data-lapis-moment]')).toBeNull();

        // Outro professor no mesmo computador.
        wrapper!.unmount();
        document.body.innerHTML = '';
        await render({ ...lapisProps({ presence: 'desligado' }), auth: { user: { id: 8 } } }, [welcome()]);
        expect(document.querySelector('[data-lapis-moment]')).not.toBeNull();
    });

    it('desligado, deixa ligar ali mesmo, e só por gesto', async () => {
        await render(lapisProps({ presence: 'desligado' }), [welcome()]);
        expect(put).not.toHaveBeenCalled();

        await click(document.querySelector('[data-lapis-enable]'));
        expect(put).toHaveBeenCalledWith('/settings/lapis-presence', { presence: 'completo' }, expect.anything());
    });

    it.each(['discreto', 'completo'])('na presença «%s» (já ativa, «discreto» é a omissão) não há convite para ligar', async (value) => {
        await render(lapisProps({ presence: value }), [welcome()]);

        expect(document.querySelector('[data-lapis-moment]')).not.toBeNull();
        expect(document.querySelector('[data-lapis-enable]')).toBeNull();
        expect(document.querySelector('[data-lapis-moment]')?.textContent).not.toContain('Ligar o Lápis');
    });
});

describe('a figura e os recursos', () => {
    it('só usa a variante C+, com a pose 11 própria para o canto direito', () => {
        expect(assetName(11)).toBe('lapis-11-discreto-direita-c-mais.webp');
        expect(widthFor(11, 72)).toBe(41);
        expect(assetName(1)).toBe('lapis-01-sereno-c-mais.webp');
    });

    it('decorativa; se uma imagem falhar, saem todas em vez de ficar partida', async () => {
        await render();
        const image = access()!.querySelector('img')!;

        expect(image.getAttribute('src')).toBe('/lapis/lapis-11-discreto-direita-c-mais.webp');
        expect(image.getAttribute('alt')).toBe('');
        expect(mount(LapisCharacter, { props: { attitude: 1, height: 64, context: 'panel' } }).find('[aria-hidden="true"]').exists()).toBe(true);

        image.dispatchEvent(new Event('error'));
        await flushPromises();
        expect(access()).toBeNull();
        expect(document.querySelector('[data-lapis-character] img')).toBeNull();
        expect(header()).not.toBeNull();
    });
});
