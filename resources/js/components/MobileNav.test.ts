import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, ref } from 'vue';
import type { SharedNav, SharedNavItem } from '@/types';
import MobileNav from './MobileNav.vue';

/**
 * A navegação inferior do telemóvel nasce do menu que o servidor já filtrou:
 * quatro posições por chave, com recuo («Calendário» quando não há «Aulas»)
 * ou ausência, e «Menu» abre a sidebar.
 */
const currentUrl = ref('/dashboard');

const mocks = vi.hoisted(() => ({
    nav: { sections: [], footer: [] } as SharedNav,
    awaiting: {} as Record<string, number>,
    setOpenMobile: vi.fn(),
}));

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
    usePage: () => ({
        props: { nav: mocks.nav, ...mocks.awaiting },
        get url() {
            return currentUrl.value;
        },
    }),
}));

vi.mock('@/components/ui/sidebar', () => ({
    useSidebar: () => ({ setOpenMobile: mocks.setOpenMobile }),
}));

vi.mock('@/composables/useCurrentUrl', () => ({
    useCurrentUrl: () => ({
        currentUrl,
        // Como o real: só o caminho conta, nunca a query.
        isCurrentUrl: (href: string) =>
            new URL(href, 'http://localhost').pathname ===
            new URL(currentUrl.value, 'http://localhost').pathname,
    }),
}));

function item(
    key: string,
    label: string,
    overrides: Partial<SharedNavItem> = {},
): SharedNavItem {
    return {
        key,
        label,
        description: null,
        match: [],
        icon: 'LayoutGrid',
        priority: false,
        phase: 1,
        href: `/${key}`,
        built: true,
        ...overrides,
    };
}

function nav(items: SharedNavItem[]) {
    mocks.nav = {
        sections: [
            { label: null, items: items.slice(0, 1) },
            { label: 'Resto', items: items.slice(1) },
        ],
        footer: [],
    };

    return mount(MobileNav);
}

const pro = [
    item('dashboard', 'Painel do Professor'),
    item('classes', 'Turmas'),
    item('assessments', 'Grelhas de correção', { match: ['/classifications'] }),
    item('calendar', 'Calendário do Ano Letivo'),
    item('lessons', 'Aulas e Sumários', { icon: 'Presentation' }),
];

afterEach(() => {
    mocks.setOpenMobile.mockReset();
    mocks.awaiting = {};
    currentUrl.value = '/dashboard';
});

describe('MobileNav', () => {
    it('o nome acessível do «Menu» diz «partilha» quando só há partilhas, e «itens» com as duas', () => {
        mocks.awaiting = { materialSharesAwaiting: 1 };
        expect(
            nav(pro).get('[data-testid="mobile-nav-menu"]').text(),
        ).toContain('1 partilha à espera de resposta');

        mocks.awaiting = {
            materialSharesAwaiting: 1,
            collaborationRequestsAwaiting: 1,
        };
        const mixed = nav(pro).get('[data-testid="mobile-nav-menu"]').text();
        expect(mixed).toContain('2 itens à espera');
        expect(mixed).not.toContain('pedido');
    });

    it('no Pro: Painel, Aulas, Turmas, Grelhas e Menu', () => {
        const wrapper = nav(pro);
        const links = wrapper.findAll('a');

        expect(links.map((link) => link.text())).toEqual([
            'Painel',
            'Aulas',
            'Turmas',
            'Grelhas',
        ]);
        expect(links.map((link) => link.attributes('href'))).toEqual([
            '/dashboard',
            '/lessons',
            '/classes',
            '/assessments',
        ]);
        expect(wrapper.find('[data-testid="mobile-nav-menu"]').text()).toBe(
            'Menu',
        );
    });

    it('na Base, sem «Aulas», a segunda posição recua para o Calendário', () => {
        const links = nav(
            pro.filter((entry) => entry.key !== 'lessons'),
        ).findAll('a');

        expect(links.map((link) => link.text())).toEqual([
            'Painel',
            'Calendário',
            'Turmas',
            'Grelhas',
        ]);
        expect(links[1].attributes('href')).toBe('/calendar');
    });

    it('uma posição sem entrada no menu desaparece em vez de inventar um destino', () => {
        const wrapper = nav(
            pro.filter(
                (entry) =>
                    !['lessons', 'calendar', 'assessments'].includes(entry.key),
            ),
        );

        expect(wrapper.findAll('a').map((link) => link.text())).toEqual([
            'Painel',
            'Turmas',
        ]);
        expect(wrapper.find('ul').attributes('style')).toContain(
            'repeat(3, minmax(0, 1fr))',
        );
    });

    it('sem menu nenhum não desenha nada', () => {
        expect(nav([]).find('nav').exists()).toBe(false);
    });

    it('marca a posição atual pela rota exata ou pelos fragmentos do menu', () => {
        currentUrl.value = '/classes/01J/classifications';
        const links = nav(pro).findAll('a');

        expect(links[3].attributes('aria-current')).toBe('page');
        expect(links[0].attributes('aria-current')).toBeUndefined();
    });

    it('«Menu» abre a sidebar do telemóvel', async () => {
        await nav(pro).find('[data-testid="mobile-nav-menu"]').trigger('click');

        expect(mocks.setOpenMobile).toHaveBeenCalledWith(true);
    });

    describe('no contexto do ensino superior', () => {
        const higher = [
            item('he-dashboard', 'Painel', { href: '/superior' }),
            item('he-units', 'Unidades curriculares', {
                href: '/superior?vista=unidades',
            }),
            item('he-students', 'Estudantes', { href: null }),
            item('he-years', 'Anos letivos', { href: '/superior?vista=anos' }),
            item('he-settings', 'Configurações', { href: '/settings/profile' }),
        ];

        it('a barra existe e usa as entradas do superior, sem inventar «Estudantes»', () => {
            const wrapper = nav(higher);

            expect(wrapper.find('nav').exists()).toBe(true);
            expect(
                wrapper.findAll('a').map((link) => link.attributes('href')),
            ).toEqual([
                '/superior',
                '/superior?vista=unidades',
                '/superior?vista=anos',
                '/settings/profile',
            ]);
        });

        it('só a vista atual fica marcada', () => {
            currentUrl.value = '/superior?vista=anos';
            const active = (url: string) => {
                currentUrl.value = url;

                return nav(higher)
                    .findAll('a')
                    .filter(
                        (link) => link.attributes('aria-current') === 'page',
                    )
                    .map((link) => link.text());
            };

            expect(active('/superior')).toEqual(['Painel']);
            expect(active('/superior?vista=unidades')).toEqual(['Unidades']);
            expect(active('/superior?vista=anos')).toEqual(['Anos']);
        });
    });
});

describe('MobileNav — turma de demonstração', () => {
    it('nas páginas /demonstracao nenhuma posição real fica marcada', () => {
        const items = [
            item('dashboard', 'Painel do Professor'),
            item('classes', 'Turmas', { match: ['/pauta'] }),
            item('assessments', 'Grelhas de correção', {
                match: ['/evolucao'],
            }),
            item('lessons', 'Aulas e Sumários'),
        ];

        currentUrl.value = '/classes/01ABC/pauta';
        expect(
            nav(items)
                .findAll('a')
                .filter((link) => link.attributes('aria-current') === 'page')
                .map((link) => link.text()),
        ).toEqual(['Turmas']);

        for (const url of [
            '/demonstracao/pauta',
            '/demonstracao/evolucao?aluno=s9',
        ]) {
            currentUrl.value = url;
            expect(
                nav(items)
                    .findAll('a')
                    .filter(
                        (link) => link.attributes('aria-current') === 'page',
                    ),
            ).toHaveLength(0);
        }
    });
});
