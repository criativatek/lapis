import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { h, ref } from 'vue';
import { SidebarProvider } from '@/components/ui/sidebar';
import type { SharedNavItem, SharedNavSection } from '@/types';
import NavProfessor from './NavProfessor.vue';

const currentUrl = ref('/dashboard');

vi.mock('@inertiajs/vue3', async () => {
    const { defineComponent, h } = await import('vue');

    return {
        usePage: () => ({
            get url() {
                return currentUrl.value;
            },
        }),
        Link: defineComponent({
            props: { href: { type: String, default: '' } },
            setup:
                (props, { slots, attrs }) =>
                () =>
                    h('a', { ...attrs, href: props.href }, slots.default?.()),
        }),
    };
});

vi.mock('@/composables/useCurrentUrl', () => ({
    useCurrentUrl: () => ({
        currentUrl,
        // Como o real: compara só o caminho, nunca a query.
        isCurrentUrl: (href: string) =>
            new URL(href, 'http://localhost').pathname ===
            new URL(currentUrl.value, 'http://localhost').pathname,
    }),
}));

function item(overrides: Partial<SharedNavItem>): SharedNavItem {
    return {
        key: 'x',
        label: 'X',
        description: null,
        match: [],
        icon: 'LayoutGrid',
        priority: false,
        phase: 1,
        href: '/x',
        built: true,
        ...overrides,
    };
}

const section: SharedNavSection = {
    label: 'Organização do ano letivo',
    items: [
        item({
            key: 'teacher-timetable',
            label: 'Horário do Professor',
            href: '/timetable',
        }),
        item({
            key: 'lessons',
            label: 'Aulas e Sumários',
            icon: 'Presentation',
            priority: true,
            href: '/lessons',
        }),
    ],
};

function menu(url: string, collapsed = false) {
    currentUrl.value = url;

    return mount({
        render: () =>
            h(SidebarProvider, { defaultOpen: !collapsed }, () =>
                h(NavProfessor, { section }),
            ),
    });
}

describe('NavProfessor — prioridade de «Aulas e Sumários»', () => {
    it('noutra secção: marcado como prioritário, mas não como ativo', () => {
        const wrapper = menu('/dashboard');
        const lessons = wrapper.find('a[href="/lessons"]');

        expect(lessons.attributes('data-priority')).toBe('true');
        expect(lessons.attributes('data-active')).not.toBe('true');
        // Marcador âmbar no ícone, sem fundo nem filete na linha.
        expect(lessons.classes()).toContain(
            'data-[active=false]:[&>svg]:bg-sidebar-priority-tile',
        );
        expect(
            wrapper.find('a[href="/timetable"]').attributes('data-priority'),
        ).toBeUndefined();
    });

    it('dentro de Aulas: o ativo tem a estrutura própria (filete âmbar, fundo azul, 600)', () => {
        const lessons = menu('/lessons').find('a[href="/lessons"]');

        expect(lessons.attributes('data-active')).toBe('true');
        expect(lessons.classes()).toContain(
            'data-[active=true]:before:bg-sidebar-mark',
        );
        expect(lessons.classes()).toContain(
            'data-[active=true]:bg-sidebar-active',
        );
    });

    it('um item comum ativo não ganha a marca de prioridade', () => {
        const timetable = menu('/timetable').find('a[href="/timetable"]');

        expect(timetable.attributes('data-active')).toBe('true');
        expect(timetable.classes()).not.toContain(
            'data-[active=false]:[&>svg]:bg-sidebar-priority-tile',
        );
    });

    it('colapsado: continua um link com ícone, marca e nome acessível', () => {
        const lessons = menu('/dashboard', true).find('a[href="/lessons"]');

        expect(lessons.find('svg').exists()).toBe(true);
        expect(lessons.attributes('data-priority')).toBe('true');
        expect(lessons.text()).toContain('Aulas e Sumários');
        expect(lessons.attributes('tabindex')).toBeUndefined();
    });
});

describe('NavProfessor — «em breve» só para páginas por construir', () => {
    it('um link sem contador não ganha a cópia inativa «em breve»', () => {
        const wrapper = menu('/dashboard');

        expect(wrapper.findAll('a')).toHaveLength(2);
        expect(wrapper.text()).not.toContain('em breve');
        expect(wrapper.findAll('[aria-disabled="true"]')).toHaveLength(0);
    });

    it('uma entrada sem página aparece uma vez, inativa e marcada «em breve»', () => {
        currentUrl.value = '/dashboard';
        const wrapper = mount({
            render: () =>
                h(SidebarProvider, { defaultOpen: true }, () =>
                    h(NavProfessor, {
                        section: {
                            label: null,
                            items: [
                                item({
                                    key: 'later',
                                    label: 'Mais tarde',
                                    href: null,
                                    built: false,
                                }),
                            ],
                        },
                    }),
                ),
        });

        expect(wrapper.findAll('a')).toHaveLength(0);
        expect(wrapper.findAll('[aria-disabled="true"]')).toHaveLength(1);
        expect(wrapper.text().match(/em breve/g)).toHaveLength(1);
    });
});

describe('NavProfessor — o módulo de Educação Especial e Inclusão', () => {
    it('mostra o rótulo curto «EE/Inclusão» e o nome completo no título da ligação', () => {
        currentUrl.value = '/dashboard';
        const wrapper = mount({
            render: () =>
                h(SidebarProvider, { defaultOpen: true }, () =>
                    h(NavProfessor, {
                        section: {
                            label: null,
                            items: [
                                item({
                                    key: 'accompaniment',
                                    label: 'EE/Inclusão',
                                    description:
                                        'Educação Especial e Inclusão: alunos que acompanha, medidas e adaptações.',
                                    href: '/acompanhamento',
                                }),
                            ],
                        },
                    }),
                ),
        });

        const link = wrapper.get('a[href="/acompanhamento"]');
        expect(link.text()).toBe('EE/Inclusão');
        expect(link.attributes('title')).toContain(
            'Educação Especial e Inclusão',
        );
        expect(wrapper.text()).not.toContain('Acompanhamento');
    });
});

describe('NavProfessor — a entrada «Colaboração»', () => {
    function collaborationMenu(
        badges: Record<string, number>,
        extra: {
            badgeLabels?: Record<string, string>;
            hrefs?: Record<string, string>;
        } = {},
    ) {
        currentUrl.value = '/dashboard';

        return mount({
            render: () =>
                h(SidebarProvider, { defaultOpen: true }, () =>
                    h(NavProfessor, {
                        badges,
                        ...extra,
                        section: {
                            label: 'Ação pedagógica',
                            items: [
                                item({
                                    key: 'records',
                                    label: 'Registos',
                                    href: '/records',
                                }),
                                item({
                                    key: 'collaboration',
                                    label: 'Colaboração',
                                    description:
                                        'Pedidos de colaboração entre profissionais.',
                                    href: '/colaboracao/pedidos',
                                }),
                            ],
                        },
                    }),
                ),
        });
    }

    it('aparece uma só vez, como ligação, e leva a contagem dos pedidos à espera — só o número', () => {
        const wrapper = collaborationMenu({ collaboration: 2 });

        expect(wrapper.findAll('a[href="/colaboracao/pedidos"]')).toHaveLength(
            1,
        );
        expect(wrapper.findAll('a')).toHaveLength(2);
        expect(wrapper.text()).not.toContain('em breve');
        expect(wrapper.get('a[href="/colaboracao/pedidos"]').text()).toContain(
            '2',
        );
        expect(wrapper.get('a[href="/records"]').text()).toBe('Registos');
    });

    it('só com partilhas à espera: leva aos convites de Materiais e não diz «pedido»', () => {
        const wrapper = collaborationMenu(
            { collaboration: 1 },
            {
                badgeLabels: {
                    collaboration: '1 partilha à espera de resposta',
                },
                hrefs: {
                    collaboration: '/colaboracao/materiais?separador=convites',
                },
            },
        );

        const link = wrapper.get(
            'a[href="/colaboracao/materiais?separador=convites"]',
        );
        expect(link.text()).toContain('1 partilha à espera de resposta');
        expect(link.text()).not.toContain('pedido');
        expect(wrapper.find('a[href="/colaboracao/pedidos"]').exists()).toBe(
            false,
        );
    });

    it('sem pedidos à espera não mostra contagem nenhuma', () => {
        const wrapper = collaborationMenu({ collaboration: 0 });

        expect(wrapper.get('a[href="/colaboracao/pedidos"]').text()).toBe(
            'Colaboração',
        );
    });
});

describe('NavProfessor — vistas do mesmo painel do ensino superior', () => {
    const higher: SharedNavSection = {
        label: null,
        items: [
            item({
                key: 'he-dashboard',
                label: 'Painel',
                href: 'http://localhost/superior',
            }),
            item({
                key: 'he-units',
                label: 'Unidades curriculares',
                href: 'http://localhost/superior?vista=unidades',
            }),
            item({
                key: 'he-years',
                label: 'Anos letivos',
                href: 'http://localhost/superior?vista=anos',
            }),
        ],
    };

    function higherMenu(url: string) {
        currentUrl.value = url;

        return mount({
            render: () =>
                h(SidebarProvider, { defaultOpen: true }, () =>
                    h(NavProfessor, { section: higher }),
                ),
        });
    }

    const activeOf = (wrapper: ReturnType<typeof higherMenu>) =>
        wrapper
            .findAll('a')
            .filter((link) => link.attributes('data-active') === 'true')
            .map((link) => link.text());

    it('o painel só é o atual sem `vista`; cada vista só com o seu parâmetro', () => {
        expect(activeOf(higherMenu('/superior'))).toEqual(['Painel']);
        expect(activeOf(higherMenu('/superior?vista=unidades'))).toEqual([
            'Unidades curriculares',
        ]);
        expect(activeOf(higherMenu('/superior?vista=anos'))).toEqual([
            'Anos letivos',
        ]);
    });

    it('numa unidade curricular fica ativa «Unidades curriculares» (match), e a ordem dos parâmetros não conta', () => {
        const withMatch: SharedNavSection = {
            label: null,
            items: [
                item({
                    key: 'he-units',
                    label: 'Unidades curriculares',
                    href: 'http://localhost/superior?vista=unidades',
                    match: ['/superior/unidades'],
                }),
                item({
                    key: 'he-years',
                    label: 'Anos letivos',
                    href: 'http://localhost/superior?vista=anos&x=1',
                }),
            ],
        };
        const active = (url: string) => {
            currentUrl.value = url;

            return mount({
                render: () =>
                    h(SidebarProvider, { defaultOpen: true }, () =>
                        h(NavProfessor, { section: withMatch }),
                    ),
            })
                .findAll('a')
                .filter((link) => link.attributes('data-active') === 'true')
                .map((link) => link.text());
        };

        expect(active('/superior/unidades/01JABC')).toEqual([
            'Unidades curriculares',
        ]);
        expect(active('/superior?x=1&vista=anos')).toEqual(['Anos letivos']);
    });
});

describe('agrupamento visual (D3)', () => {
    it('o cabeçalho do grupo usa o tom de rótulo da barra, em letra normal', () => {
        const group = mount({
            render: () =>
                h(SidebarProvider, () => h(NavProfessor, { section })),
        }).get('[data-slot="sidebar-group"]');

        expect(group.html()).toContain('text-sidebar-label');
        expect(group.html()).not.toContain('uppercase');
        expect(group.classes()).toContain('mt-3.5');
    });
});

describe('NavProfessor — turma de demonstração', () => {
    const tracking: SharedNavSection = {
        label: 'Acompanhamento',
        items: [
            item({
                key: 'student-progress',
                label: 'Aluno',
                href: '/student-progress',
                match: ['/evolucao'],
            }),
            item({
                key: 'class-overview',
                label: 'Turma',
                href: '/acompanhamento/turma',
                match: ['/pauta', '/dominios'],
            }),
        ],
    };

    function trackingMenu(url: string) {
        currentUrl.value = url;

        return mount({
            render: () =>
                h(SidebarProvider, { defaultOpen: true }, () =>
                    h(NavProfessor, { section: tracking }),
                ),
        });
    }

    it('fora da demonstração, o fragmento de «match» acende a entrada real', () => {
        expect(
            trackingMenu('/classes/01ABC/evolucao')
                .find('a[href="/student-progress"]')
                .attributes('data-active'),
        ).toBe('true');
    });

    it('nas páginas /demonstracao nenhuma entrada real fica ativa, mesmo com o fragmento no caminho', () => {
        for (const url of [
            '/demonstracao',
            '/demonstracao/pauta',
            '/demonstracao/dominios',
            '/demonstracao/evolucao?aluno=s9',
            '/demonstracao/reuniao',
        ]) {
            const wrapper = trackingMenu(url);

            expect(
                wrapper
                    .findAll('a')
                    .filter(
                        (link) => link.attributes('data-active') === 'true',
                    ),
            ).toHaveLength(0);
        }
    });

    const help: SharedNavSection = {
        label: 'Ajuda',
        items: [
            item({
                key: 'help',
                label: 'Centro de Ajuda',
                href: '/help',
                match: ['/help/'],
            }),
            item({
                key: 'demo-class',
                label: 'Turma de demonstração',
                icon: 'MonitorPlay',
                href: '/demonstracao/pauta',
                match: ['/demonstracao'],
            }),
            item({
                key: 'support',
                label: 'Suporte',
                href: '/support',
                match: ['/support/'],
            }),
        ],
    };

    function helpMenu(url: string, collapsed = false) {
        currentUrl.value = url;

        return mount({
            render: () =>
                h(SidebarProvider, { defaultOpen: !collapsed }, () =>
                    h(NavProfessor, { section: help }),
                ),
        });
    }

    function activeHrefs(wrapper: ReturnType<typeof helpMenu>): string[] {
        return wrapper
            .findAll('a')
            .filter((link) => link.attributes('data-active') === 'true')
            .map((link) => link.attributes('href') ?? '');
    }

    it('a «Turma de demonstração» fica ativa (e só ela) em qualquer página /demonstracao', () => {
        for (const url of [
            '/demonstracao',
            '/demonstracao/pauta',
            '/demonstracao/dominios',
            '/demonstracao/evolucao?aluno=s9',
            '/demonstracao/reuniao',
        ]) {
            expect(activeHrefs(helpMenu(url))).toEqual(['/demonstracao/pauta']);
        }
    });

    it('fora da demonstração a «Turma de demonstração» não fica ativa', () => {
        expect(activeHrefs(helpMenu('/dashboard'))).toEqual([]);
        expect(activeHrefs(helpMenu('/help/artigo'))).toEqual(['/help']);
    });

    it('na ordem Centro de Ajuda → Turma de demonstração → Suporte, também recolhida', () => {
        for (const collapsed of [false, true]) {
            const links = helpMenu('/dashboard', collapsed).findAll('a');

            expect(links.map((link) => link.attributes('href'))).toEqual([
                '/help',
                '/demonstracao/pauta',
                '/support',
            ]);
            expect(links[1].text()).toContain('Turma de demonstração');
            expect(links[1].find('svg').exists()).toBe(true);
        }
    });
});
