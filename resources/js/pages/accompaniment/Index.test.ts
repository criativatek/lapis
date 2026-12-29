import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';
import type { AccompanimentRow, Props } from './Index.vue';

const inertia = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { get: inertia.get, post: inertia.post },
}));

// O diálogo real teleporta para fora da árvore; aqui renderiza-se inline, e só
// enquanto está aberto.
vi.mock('@/components/ui/dialog', () => {
    const passthrough = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });

    return {
        Dialog: defineComponent({
            props: { open: { type: Boolean, default: false } },
            setup: (props, { slots }) => () => (props.open ? h('div', slots.default?.()) : null),
        }),
        DialogContent: passthrough,
        DialogDescription: passthrough,
        DialogFooter: passthrough,
        DialogHeader: passthrough,
        DialogTitle: passthrough,
    };
});

function row(overrides: Partial<AccompanimentRow> = {}): AccompanimentRow {
    return {
        ulid: 'acc-1',
        student_ulid: 'stu-1',
        identification: 'A. B.',
        responsibility_label: 'Tutoria',
        starts_on: '2026-09-14',
        ends_on: null,
        state: 'current',
        classes: ['7.º A · 2026/2027'],
        can_edit: true,
        can_end: true,
        ...overrides,
    };
}

function mountPage(overrides: Partial<Props> = {}) {
    return mount(Index, {
        props: { accompaniments: [row()], filter: 'vigentes', canCreate: true, area: { organization: false }, ...overrides },
    });
}

describe('accompaniment/Index', () => {
    beforeEach(() => {
        inertia.get.mockReset();
        inertia.post.mockReset();
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('lists the accompaniment with the identification as chosen, the responsibility, the date and the classes', () => {
        const wrapper = mountPage();

        expect(wrapper.text()).toContain('A. B.');
        expect(wrapper.text()).toContain('Tutoria');
        expect(wrapper.text()).toContain('desde 14/09/2026');
        expect(wrapper.text()).toContain('7.º A · 2026/2027');
        expect(wrapper.find('a[href="/acompanhamento/alunos/stu-1"]').exists()).toBe(true);
    });

    it('does not link an ended accompaniment to the student', () => {
        const wrapper = mountPage({ accompaniments: [row({ student_ulid: null, state: 'ended', identification: 'ALU-AB12' })] });

        expect(wrapper.find('a[href^="/acompanhamento/alunos/"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Terminado');
    });

    it('links an ended accompaniment to the own syntheses, read-only, without linking the student', () => {
        const wrapper = mountPage({
            filter: 'terminados',
            accompaniments: [
                row({
                    student_ulid: null,
                    state: 'ended',
                    ends_on: '2026-10-14',
                    syntheses: [
                        { ulid: 'syn-1', title: 'Síntese de avaliação · 14/09/2026 a 10/10/2026', status: 'finalized', status_label: 'Finalizado', href: '/acompanhamento/sinteses/syn-1' },
                    ],
                }),
            ],
        });

        const block = wrapper.get('[data-testid="ended-syntheses"]');
        expect(block.text()).toContain('As suas sínteses de avaliação (só de leitura)');
        expect(block.find('a[href="/acompanhamento/sinteses/syn-1"]').text()).toBe('Síntese de avaliação · 14/09/2026 a 10/10/2026');
        expect(block.text()).toContain('Finalizado');
        expect(wrapper.find('a[href^="/acompanhamento/alunos/"]').exists()).toBe(false);
    });

    it('shows no syntheses block when there is nothing the user may open', () => {
        const wrapper = mountPage({ filter: 'terminados', accompaniments: [row({ student_ulid: null, state: 'ended', syntheses: [] })] });

        expect(wrapper.find('[data-testid="ended-syntheses"]').exists()).toBe(false);
    });

    it('offers «Novo acompanhamento» only to whoever may create one', () => {
        expect(mountPage().text()).toContain('Novo acompanhamento');
        expect(mountPage({ canCreate: false }).text()).not.toContain('Novo acompanhamento');
    });

    it('switches between the ones in force and the finished ones through the server', async () => {
        const wrapper = mountPage();

        await wrapper.findAll('button').find((button) => button.text() === 'Terminados')!.trigger('click');

        expect(inertia.get).toHaveBeenCalledWith('/acompanhamento/alunos', { estado: 'terminados' }, expect.anything());
    });

    it('ends an accompaniment only after confirming, saying how many goals stay «Por rever»', async () => {
        const wrapper = mountPage({ accompaniments: [row({ goals_in_progress: 2 })] });
        const end = wrapper.findAll('button').find((button) => button.text() === 'Terminar')!;

        await end.trigger('click');
        expect(inertia.post).not.toHaveBeenCalled();
        expect(wrapper.get('[data-testid="end-accompaniment-goals"]').text()).toBe(
            'Terminar não conclui objetivos: 2 objetivos em curso ficam «Por rever», com a autoria e as observações que têm.',
        );

        await wrapper.get('[data-testid="end-accompaniment-cancel"]').trigger('click');
        expect(wrapper.find('[data-testid="end-accompaniment-dialog"]').exists()).toBe(false);
        expect(inertia.post).not.toHaveBeenCalled();

        await end.trigger('click');
        await wrapper.get('[data-testid="end-accompaniment-confirm"]').trigger('click');
        expect(inertia.post).toHaveBeenCalledWith('/acompanhamento/acc-1/terminar', {}, expect.anything());
    });

    it('says plainly when the accompaniment has no goals in progress', async () => {
        const wrapper = mountPage({ accompaniments: [row({ goals_in_progress: 0 })] });

        await wrapper.findAll('button').find((button) => button.text() === 'Terminar')!.trigger('click');

        expect(wrapper.get('[data-testid="end-accompaniment-goals"]').text()).toBe(
            'Terminar não conclui objetivos. Este acompanhamento não tem objetivos em curso.',
        );
    });

    it('says what is missing and how to start when there is nothing', () => {
        const wrapper = mountPage({ accompaniments: [] });

        expect(wrapper.text()).toContain('Ainda não acompanha nenhum aluno.');
        expect(wrapper.text()).toContain('Comece por escolher um aluno.');
    });

    it('tells a professional who cannot create that assignments come from the responsible', () => {
        const wrapper = mountPage({ accompaniments: [], canCreate: false });

        expect(wrapper.text()).toContain('atribuídos pelo responsável da organização');
    });

    it('keeps every action at least 44 px tall and shows no counters or rankings', () => {
        const wrapper = mountPage();

        expect(wrapper.findAll('button').every((button) => button.classes().includes('min-h-11'))).toBe(true);
        expect(wrapper.text()).not.toMatch(/ranking|total de|n\.º de registos/i);
    });

    describe('filtros da lista (EE03)', () => {
        const filterOptions = {
            classes: [
                { value: 'cls-7a', label: '7.º A · 2026/2027' },
                { value: 'cls-8b', label: '8.º B · 2026/2027' },
            ],
            grade_levels: [{ value: '7.º', label: '7.º' }],
            responsibilities: [
                { value: 'direct_support', label: 'Apoio direto' },
                { value: 'tutoring', label: 'Tutoria' },
            ],
            levels: [{ value: 'selective', label: 'Medida seletiva' }],
            measures: [{ value: 'tutorial_support', label: 'Apoio tutorial' }],
            modalities: [{ value: 'group_support', label: 'Apoio em grupo' }],
        };
        const none = {
            turma: null,
            ano: null,
            responsabilidade: null,
            nivel: null,
            medida: null,
            modalidade: null,
            revisao: null,
        };

        it('keeps the panel closed by default: the common case needs no extra click', () => {
            const wrapper = mountPage({
                filterOptions,
                filters: none,
                total: 1,
            });
            const toggle = wrapper.get('[data-testid="toggle-filters"]');

            expect(toggle.attributes('aria-expanded')).toBe('false');
            expect(toggle.attributes('aria-controls')).toBe(
                'accompaniment-filters-panel',
            );
            expect(
                wrapper
                    .get('[data-testid="filters-panel"]')
                    .attributes('style'),
            ).toContain('display: none');
            expect(wrapper.find('[data-testid="clear-filters"]').exists()).toBe(
                false,
            );
        });

        it('opens the panel by itself when the URL already carries filters, and says how many', () => {
            const wrapper = mountPage({
                filterOptions,
                filters: { ...none, turma: 'cls-7a', revisao: 'a-rever' },
                total: 1,
            });

            expect(
                wrapper
                    .get('[data-testid="toggle-filters"]')
                    .attributes('aria-expanded'),
            ).toBe('true');
            expect(
                wrapper.get('[data-testid="toggle-filters"]').text(),
            ).toContain('Filtros (2)');
            expect(
                (wrapper.get('#filter-class').element as HTMLSelectElement)
                    .value,
            ).toBe('cls-7a');
            expect(
                (wrapper.get('#filter-review').element as HTMLSelectElement)
                    .value,
            ).toBe('a-rever');
        });

        it('labels every filter and keeps each control at least 44 px tall', () => {
            const wrapper = mountPage({
                filterOptions,
                filters: none,
                total: 1,
            });

            for (const id of [
                'filter-responsibility',
                'filter-class',
                'filter-grade',
                'filter-modality',
                'filter-level',
                'filter-measure',
                'filter-review',
            ]) {
                expect(wrapper.find(`label[for="${id}"]`).exists()).toBe(true);
                expect(wrapper.get(`#${id}`).classes()).toContain('min-h-11');
            }
        });

        it('announces the number of results politely', () => {
            const count = mountPage({
                filterOptions,
                filters: none,
                total: 3,
            }).get('[data-testid="result-count"]');

            expect(count.text()).toBe('3 resultados');
            expect(count.attributes('aria-live')).toBe('polite');
            expect(
                mountPage({ filterOptions, filters: none, total: 1 })
                    .get('[data-testid="result-count"]')
                    .text(),
            ).toBe('1 resultado');
        });

        it('puts the chosen filter in the URL through the server, keeping the others, as a new history entry', async () => {
            const wrapper = mountPage({
                filterOptions,
                filters: { ...none, turma: 'cls-7a' },
                total: 1,
            });

            await wrapper.get('#filter-modality').setValue('group_support');

            expect(inertia.get).toHaveBeenCalledWith(
                '/acompanhamento/alunos',
                { turma: 'cls-7a', modalidade: 'group_support' },
                expect.objectContaining({ preserveState: true }),
            );
            expect(inertia.get.mock.calls[0][2]).not.toHaveProperty(
                'replace',
                true,
            );
        });

        it('drops a filter set back to «Todas»', async () => {
            const wrapper = mountPage({
                filterOptions,
                filters: { ...none, turma: 'cls-7a', nivel: 'selective' },
                total: 1,
            });

            await wrapper.get('#filter-class').setValue('');

            expect(inertia.get).toHaveBeenCalledWith(
                '/acompanhamento/alunos',
                { nivel: 'selective' },
                expect.anything(),
            );
        });

        it('clears every filter but keeps the view', async () => {
            const wrapper = mountPage({
                filter: 'terminados',
                filterOptions,
                filters: { ...none, responsabilidade: 'tutoring' },
                total: 1,
            });

            await wrapper.get('[data-testid="clear-filters"]').trigger('click');

            expect(inertia.get).toHaveBeenCalledWith(
                '/acompanhamento/alunos',
                { estado: 'terminados' },
                expect.anything(),
            );
        });

        it('offers only the responsibility on the finished ones, and drops the in-force filters when switching', async () => {
            const wrapper = mountPage({
                filterOptions,
                filters: {
                    ...none,
                    responsabilidade: 'tutoring',
                    turma: 'cls-7a',
                },
                total: 1,
            });

            await wrapper
                .findAll('button')
                .find((button) => button.text() === 'Terminados')!
                .trigger('click');
            expect(inertia.get).toHaveBeenCalledWith(
                '/acompanhamento/alunos',
                { estado: 'terminados', responsabilidade: 'tutoring' },
                expect.anything(),
            );

            const finished = mountPage({
                filter: 'terminados',
                filterOptions,
                filters: none,
                total: 1,
            });
            expect(finished.find('#filter-responsibility').exists()).toBe(true);
            expect(finished.find('#filter-class').exists()).toBe(false);
            expect(finished.find('#filter-review').exists()).toBe(false);
        });

        it('has its own empty state when nothing matches, with a way out', async () => {
            const wrapper = mountPage({
                accompaniments: [],
                filterOptions,
                filters: { ...none, medida: 'tutorial_support' },
                total: 0,
            });

            expect(wrapper.text()).toContain(
                'Nenhum aluno corresponde aos filtros.',
            );
            expect(wrapper.text()).not.toContain(
                'Ainda não acompanha nenhum aluno.',
            );

            await wrapper
                .get('[data-testid="empty-clear-filters"]')
                .trigger('click');
            expect(inertia.get).toHaveBeenCalledWith(
                '/acompanhamento/alunos',
                {},
                expect.anything(),
            );
        });

        it('shows no filter bar to someone who accompanies nobody yet', () => {
            const wrapper = mountPage({
                accompaniments: [],
                filterOptions,
                filters: none,
                total: 0,
            });

            expect(
                wrapper.find('[data-testid="accompaniment-filters"]').exists(),
            ).toBe(false);
        });
    });
});
