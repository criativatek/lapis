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
});
