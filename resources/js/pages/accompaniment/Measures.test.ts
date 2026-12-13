import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Measures from './Measures.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

const measure = {
    ulid: 'm-1',
    measures: [{ level: 'Medida seletiva', label: 'Apoio tutorial' }],
    adaptation: 'Tempo suplementar',
    status: 'in_progress',
    status_label: 'Em curso',
    started_on: '2026-09-20',
    expected_end_on: '2027-01-31',
    class_label: '7.º A',
    subject: 'Português',
    academic_year: '2026/2027',
};

describe('accompaniment/Measures', () => {
    it('groups the active measures and adaptations by student, read-only', () => {
        const wrapper = mount(Measures, {
            props: { groups: [{ student_ulid: 's-1', identification: 'A. B.', measures: [measure] }], withoutMeasures: 0, area: { organization: false } },
        });

        expect(wrapper.text()).toContain('A. B.');
        expect(wrapper.text()).toContain('Apoio tutorial');
        expect(wrapper.text()).toContain('Tempo suplementar');
        expect(wrapper.text()).toContain('vigência até 31/01/2027');
        expect(wrapper.find('form, input, textarea').exists()).toBe(false);
        expect(wrapper.find('a[href="/acompanhamento/alunos/s-1"]').exists()).toBe(true);
    });

    it('does not show the motive or objective unless the server sent them for a class the viewer teaches', () => {
        const without = mount(Measures, {
            props: { groups: [{ student_ulid: 's-1', identification: 'A. B.', measures: [measure] }], withoutMeasures: 0, area: { organization: false } },
        });
        const withDetail = mount(Measures, {
            props: {
                groups: [{ student_ulid: 's-1', identification: 'A. B.', measures: [{ ...measure, detail: { motive: 'Dificuldade de leitura', objective: 'Ler com fluência' } }] }],
                withoutMeasures: 0,
                area: { organization: false },
            },
        });

        expect(without.text()).not.toContain('Motivo');
        expect(withDetail.text()).toContain('Motivo: Dificuldade de leitura');
        expect(withDetail.text()).toContain('Objetivo: Ler com fluência');
    });

    it('says plainly when there is nothing, and counts no volume', () => {
        const wrapper = mount(Measures, { props: { groups: [], withoutMeasures: 0, area: { organization: false } } });

        expect(wrapper.text()).toContain('Não há medidas, estratégias ou adaptações ativas para mostrar.');
    });

    it('mentions the accompanied students that have none, in the plural or singular', () => {
        const one = mount(Measures, {
            props: { groups: [{ student_ulid: 's-1', identification: 'A. B.', measures: [measure] }], withoutMeasures: 1, area: { organization: false } },
        });
        const many = mount(Measures, {
            props: { groups: [{ student_ulid: 's-1', identification: 'A. B.', measures: [measure] }], withoutMeasures: 3, area: { organization: false } },
        });

        expect(one.text()).toContain('1 aluno acompanhado não tem');
        expect(many.text()).toContain('3 alunos acompanhados não têm');
    });
    describe('«Registar medida» (contributo 2)', () => {
        const one = [{ ulid: 's-1', identification: 'A. B.', href: '/acompanhamento/alunos/s-1/medidas?voltar=medidas' }];
        const two = [...one, { ulid: 's-2', identification: 'C. D.', href: '/acompanhamento/alunos/s-2/medidas?voltar=medidas' }];
        const group = { student_ulid: 's-1', identification: 'A. B.', measures: [measure] };

        it('com um só aluno acompanhado, vai direto ao formulário das medidas dele', () => {
            const wrapper = mount(Measures, { props: { groups: [group], withoutMeasures: 0, students: one, area: { organization: false } } });
            const action = wrapper.get('[data-testid="register-measure"]');

            expect(action.text()).toContain('Registar medida');
            expect(action.element.tagName).toBe('A');
            expect(action.attributes('href')).toBe('/acompanhamento/alunos/s-1/medidas?voltar=medidas');
            expect(action.classes()).toContain('min-h-11');
        });

        it('com vários, escolhe-se o aluno numa lista de alvos altos', async () => {
            const wrapper = mount(Measures, { props: { groups: [group], withoutMeasures: 1, students: two, area: { organization: false } }, attachTo: document.body });
            const action = wrapper.get('[data-testid="register-measure"]');

            expect(action.element.tagName).toBe('BUTTON');
            expect(action.classes()).toContain('min-h-11');
            expect(document.body.querySelector('[data-testid="register-measure-dialog"]')).toBeNull();

            await action.trigger('click');

            const links = [...document.body.querySelectorAll('[data-testid="register-measure-student"]')];
            expect(links.map((link) => link.textContent?.trim())).toEqual(['A. B.', 'C. D.']);
            expect(links.map((link) => link.getAttribute('href'))).toEqual(two.map((student) => student.href));
            expect(links.every((link) => link.classList.contains('min-h-11'))).toBe(true);
            wrapper.unmount();
        });

        it('sem medidas mas com alunos, o estado vazio tem a mesma ação', () => {
            const wrapper = mount(Measures, { props: { groups: [], withoutMeasures: 1, students: one, area: { organization: false } } });
            const empty = wrapper.get('[data-testid="measures-empty"]');

            expect(empty.get('[data-testid="register-measure-empty"]').attributes('href')).toBe('/acompanhamento/alunos/s-1/medidas?voltar=medidas');
            expect(empty.get('[data-testid="register-measure-empty"]').classes()).toContain('min-h-11');
        });

        it('sem alunos acompanhados não há ação: o vazio leva a «Alunos acompanhados»', () => {
            const wrapper = mount(Measures, { props: { groups: [], withoutMeasures: 0, students: [], area: { organization: false } } });

            expect(wrapper.find('[data-testid="register-measure"]').exists()).toBe(false);
            expect(wrapper.find('[data-testid="register-measure-empty"]').exists()).toBe(false);
            expect(wrapper.get('[data-testid="measures-go-to-students"]').attributes('href')).toBe('/acompanhamento/alunos');
        });
    });
});
