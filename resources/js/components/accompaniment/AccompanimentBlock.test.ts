import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import AccompanimentBlock from './AccompanimentBlock.vue';
import type { AccompanimentNoticeRow } from './AccompanimentBlock.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

function row(overrides: Partial<AccompanimentNoticeRow> = {}): AccompanimentNoticeRow {
    return {
        professional: 'Profissional Fictícia',
        responsibility_label: 'Apoio direto',
        starts_on: '2026-09-14',
        shared_note: null,
        ...overrides,
    };
}

describe('AccompanimentBlock', () => {
    it('says that the student is accompanied, by whom, with which responsibility and since when', () => {
        const wrapper = mount(AccompanimentBlock, { props: { accompaniments: [row()] } });

        expect(wrapper.text()).toContain('Acompanhamento');
        expect(wrapper.text()).toContain('Profissional Fictícia');
        expect(wrapper.text()).toContain('Apoio direto');
        expect(wrapper.text()).toContain('desde 14/09/2026');
    });

    it('shows the shared note when the professional wrote one, labelled as shared with the class teachers', () => {
        const wrapper = mount(AccompanimentBlock, {
            props: { accompaniments: [row({ shared_note: 'Funciona melhor com instruções curtas.' })] },
        });

        expect(wrapper.text()).toContain('Informação partilhada com os professores da turma');
        expect(wrapper.text()).toContain('Funciona melhor com instruções curtas.');
    });

    it('shows no note block at all when nothing was shared', () => {
        const wrapper = mount(AccompanimentBlock, { props: { accompaniments: [row()] } });

        expect(wrapper.text()).not.toContain('Informação partilhada');
    });

    it('renders nothing when nobody accompanies the student', () => {
        const wrapper = mount(AccompanimentBlock, { props: { accompaniments: [] } });

        expect(wrapper.find('[data-testid="accompaniment-block"]').exists()).toBe(false);
    });

    it('lists several accompanying professionals', () => {
        const wrapper = mount(AccompanimentBlock, {
            props: { accompaniments: [row(), row({ professional: 'Outra Profissional', responsibility_label: 'Tutoria' })] },
        });

        expect(wrapper.findAll('li')).toHaveLength(2);
        expect(wrapper.text()).toContain('Tutoria');
    });

    it('tells the class teacher of the supports, and shows ONLY what the author marked as shared', () => {
        const wrapper = mount(AccompanimentBlock, {
            props: {
                accompaniments: [],
                support: {
                    supports: [{ weekday_label: 'terça-feira', start_time: '10:00', end_time: '10:45', modality_label: 'Apoio em grupo', professional: 'Profissional Fictícia' }],
                    shared: [{ occurs_on: '2026-10-13', professional: 'Profissional Fictícia', observation: 'Funciona melhor com apoio visual.', next_steps: 'Rever a tabuada.' }],
                },
            },
        });

        expect(wrapper.find('[data-testid="accompaniment-block"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="support-notice"]').text()).toContain('terça-feira, 10:00–10:45');
        expect(wrapper.find('[data-testid="support-notice"]').text()).toContain('Apoio em grupo');
        expect(wrapper.find('[data-testid="support-shared"]').text()).toContain('Funciona melhor com apoio visual.');
        expect(wrapper.find('[data-testid="support-shared"]').text()).toContain('Rever a tabuada.');
        expect(wrapper.find('[data-testid="support-shared"]').text()).toContain('13/10/2026');
    });

    it('renders nothing for a class teacher when there are no supports and nothing was shared', () => {
        const wrapper = mount(AccompanimentBlock, { props: { accompaniments: [], support: { supports: [], shared: [] } } });

        expect(wrapper.find('[data-testid="accompaniment-block"]').exists()).toBe(false);
    });

    it('lists the goals shared with the class teachers, collapsed, with state, deadline and strategies only', () => {
        const wrapper = mount(AccompanimentBlock, {
            props: {
                goals: [
                    {
                        description: 'Ler instruções curtas.',
                        area_label: 'Leitura',
                        due_on: '2026-12-15',
                        status_label: 'Em curso',
                        strategies: 'Leitura a pares.',
                        professional: 'Profissional Fictícia',
                    },
                ],
            },
        });

        const goals = wrapper.get('[data-testid="shared-goals"]');
        expect(goals.element.tagName).toBe('DETAILS');
        expect(goals.attributes('open')).toBeUndefined();
        expect(goals.text()).toContain('Objetivos partilhados (1)');
        expect(goals.text().replace(/\s+/g, ' ')).toContain('Em curso · prazo 15/12/2026 · Leitura');
        expect(goals.text()).toContain('Leitura a pares.');
    });

    it('lists the previous accompaniments collapsed, with period, shared note and what was shared while they were current', () => {
        const wrapper = mount(AccompanimentBlock, {
            props: {
                previous: [
                    {
                        professional: 'Profissional Anterior Fictícia',
                        responsibility_label: 'Apoio direto',
                        starts_on: '2026-09-14',
                        ends_on: '2026-10-15',
                        shared_note: 'Prefere tarefas curtas.',
                        shared: [{ occurs_on: '2026-09-22', observation: 'Leu em voz alta.', next_steps: 'Continuar a leitura.' }],
                    },
                ],
            },
        });

        const details = wrapper.get('[data-testid="previous-accompaniments"]');
        expect(details.element.tagName).toBe('DETAILS');
        expect(details.attributes('open')).toBeUndefined();
        expect(details.get('summary').text()).toContain('Acompanhamentos anteriores (1)');
        expect(details.text()).toContain('de 14/09/2026 a 15/10/2026');
        expect(details.text()).toContain('Prefere tarefas curtas.');
        expect(details.text()).toContain('22/09/2026');
        expect(details.text()).toContain('Leu em voz alta.');
        expect(details.text()).toContain('Continuar a leitura.');
        // Só leitura: nenhuma ligação nem botão para agir.
        expect(details.findAll('a')).toHaveLength(0);
        expect(details.findAll('button')).toHaveLength(0);
    });

    it('links the reader to the syntheses they prepared in their own ended accompaniment, read-only', () => {
        const wrapper = mount(AccompanimentBlock, {
            props: {
                previous: [
                    {
                        professional: 'Você',
                        responsibility_label: 'Apoio direto',
                        starts_on: '2026-09-14',
                        ends_on: '2026-10-15',
                        shared_note: null,
                        shared: [],
                        syntheses: [
                            {
                                ulid: 'syn-1',
                                title: 'Síntese de avaliação · 14/09/2026 a 15/10/2026',
                                status: 'finalized',
                                status_label: 'Finalizado',
                                href: '/acompanhamento/sinteses/syn-1',
                            },
                        ],
                    },
                ],
            },
        });

        const syntheses = wrapper.get('[data-testid="previous-syntheses"]');
        expect(syntheses.text()).toContain('As suas sínteses de avaliação (só de leitura)');
        expect(syntheses.get('a').attributes('href')).toBe('/acompanhamento/sinteses/syn-1');
        expect(syntheses.text()).toContain('Finalizado');
        expect(wrapper.findAll('button')).toHaveLength(0);
    });

    it('has no previous section when there is no history', () => {
        const wrapper = mount(AccompanimentBlock, { props: { accompaniments: [row()] } });

        expect(wrapper.find('[data-testid="previous-accompaniments"]').exists()).toBe(false);
    });
});
