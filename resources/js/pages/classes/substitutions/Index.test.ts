import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

const wrappers: VueWrapper[] = [];

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    document.body.innerHTML = '';
});

const classes = [
    {
        ulid: 'class-1',
        label: '7.º A',
        subject: 'Matemática',
        academic_year: '2026/2027',
        titulars: ['Teresa Titular'],
        substitutions: [
            {
                ulid: 'sub-1',
                kind: 'temporary',
                name: 'Sílvio Substituto',
                starts_on: '2027-01-11',
                expected_end_on: '2027-01-15',
                ends_on: null,
                pending: { tone: 'warning', label: 'Fim previsto ultrapassado' },
            },
        ],
    },
    { ulid: 'class-2', label: '8.º B', subject: null, academic_year: '2026/2027', titulars: [], substitutions: [] },
    {
        ulid: 'class-3',
        label: '9.º C',
        subject: 'Português',
        academic_year: '2026/2027',
        titulars: [null],
        substitutions: [
            { ulid: 'sub-2', kind: 'handover', name: null, starts_on: '2027-01-11', expected_end_on: null, ends_on: '2027-01-25', pending: null },
        ],
    },
];

function mountPage(props: Record<string, unknown> = {}) {
    const wrapper = mount(Index, { props: { classes, unassigned: 2, ...props } as never });
    wrappers.push(wrapper);

    return wrapper;
}

describe('classes/substitutions/Index — a página do responsável', () => {
    it('lists each class with its titular and the substitutions in force, and nothing pedagogical', () => {
        const wrapper = mountPage();
        const rows = wrapper.findAll('[data-testid="substitution-class-row"]');

        expect(rows).toHaveLength(3);
        expect(rows[0].text()).toContain('7.º A');
        expect(rows[0].text()).toContain('Teresa Titular');
        expect(rows[0].text()).toContain('Sílvio Substituto — Substituto(a)');
        expect(rows[0].text()).toContain('desde 11/01/2027 · fim previsto 15/01/2027');
        expect(rows[1].text()).toContain('Sem titular');
        expect(rows[2].text()).toContain('um professor que já não está na organização — Passagem de testemunho (consulta)');
        expect(rows[2].text()).toContain('acesso até 25/01/2027');
        expect(rows[0].get('a').attributes('href')).toBe('/classes/substitutions/class-1');
        expect(rows[0].get('a').classes()).toContain('min-h-11');
    });

    it('shows the pending items first, linked to the class, and the count of classes without a teacher', () => {
        const wrapper = mountPage();
        const pending = wrapper.get('[data-testid="substitution-pending"]');

        expect(pending.findAll('li')).toHaveLength(1);
        expect(pending.text()).toContain('7.º A — Sílvio Substituto');
        expect(pending.text()).toContain('Fim previsto ultrapassado');
        expect(pending.get('a').attributes('href')).toBe('/classes/substitutions/class-1');
        expect(wrapper.get('[data-testid="unassigned-link"]').text()).toBe('Turmas a reatribuir (2)');
        expect(mountPage({ classes: [classes[1]] }).find('[data-testid="substitution-pending"]').exists()).toBe(false);
    });

    it('filters by class or by teacher', async () => {
        const wrapper = mountPage();

        await wrapper.get('#substitutions-search').setValue('sílvio');
        expect(wrapper.findAll('[data-testid="substitution-class-row"]')).toHaveLength(1);

        await wrapper.get('#substitutions-search').setValue('nada disto');
        expect(wrapper.findAll('[data-testid="substitution-class-row"]')).toHaveLength(0);
        expect(wrapper.text()).toContain('Nenhuma turma corresponde à procura.');
    });

    it('says so when the organization has no class with a teacher', () => {
        expect(mountPage({ classes: [] }).text()).toContain('Não há turmas com professor nesta organização.');
    });
});
