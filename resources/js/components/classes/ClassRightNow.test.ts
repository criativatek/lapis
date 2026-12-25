import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import ClassRightNow from './ClassRightNow.vue';
import type { RightNow } from './ClassRightNow.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
}));

const empty: RightNow = {
    lessons: [],
    summaries: null,
    corrections: [],
    more_corrections: 0,
    classifications: null,
};

describe('ClassRightNow — «Agora nesta turma»', () => {
    it('diz que não há nada registado, sem afirmar que está tudo feito', () => {
        const wrapper = mount(ClassRightNow, { props: { rightNow: empty } });

        expect(wrapper.get('[data-test="right-now-empty"]').text()).toContain(
            'registado no Lapispro',
        );
        expect(wrapper.find('a').exists()).toBe(false);
    });

    it('lista aula, correção, sumários e classificações com uma só ação principal', () => {
        const wrapper = mount(ClassRightNow, {
            props: {
                rightNow: {
                    lessons: [
                        {
                            key: 'l1',
                            start_time: '08:30',
                            end_time: '09:20',
                            group_label: null,
                            number: '11',
                            outcome_label: null,
                            state: 'done',
                            opened: true,
                            href: '/lessons/a',
                        },
                    ],
                    summaries: { count: 2, href: '/lessons?summary=sem' },
                    corrections: [
                        {
                            ulid: 'i1',
                            title: 'Teste de leitura',
                            pending_students: 1,
                            href: '/assessments/i1',
                        },
                    ],
                    more_corrections: 2,
                    classifications: {
                        proposed: 3,
                        confirmed: 0,
                        href: '/classes/c/classifications',
                    },
                },
            },
        });

        expect(wrapper.text()).toContain(
            'Aula de hoje às 08:30 · lição n.º 11',
        );
        expect(wrapper.text()).toContain('1 aluno por corrigir');
        expect(wrapper.text()).toContain('2 aulas anteriores sem sumário');
        expect(wrapper.text()).toContain('3 por confirmar');
        expect(wrapper.text()).toContain('E mais 2 elementos em correção.');

        // A aula já registada não leva a cor forte: leva-a o primeiro trabalho por fazer.
        const primary = wrapper
            .findAll('a')
            .filter((link) => link.classes().includes('bg-primary'));
        expect(primary).toHaveLength(1);
        expect(primary[0].attributes('href')).toBe('/assessments/i1');
    });

    it('distingue os turnos à mesma hora e dá a ação principal só a um', () => {
        const turn = (group: string) => ({
            key: `k-${group}`,
            start_time: '08:30',
            end_time: '09:20',
            group_label: group,
            number: null,
            outcome_label: null,
            state: 'unopened' as const,
            opened: false,
            href: '/lessons',
        });
        const wrapper = mount(ClassRightNow, {
            props: {
                rightNow: { ...empty, lessons: [turn('T1'), turn('T2')] },
            },
        });

        expect(wrapper.text()).toContain('Aula de hoje às 08:30 · T1');
        expect(wrapper.text()).toContain('Aula de hoje às 08:30 · T2');
        expect(
            wrapper
                .findAll('a')
                .filter((link) => link.classes().includes('bg-primary')),
        ).toHaveLength(1);
    });
});
