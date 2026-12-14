import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import MeasureCollaboration from './MeasureCollaboration.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
}));

const ana = { name: 'Ana Fictícia', href: '/ana' };
const bruno = { name: 'Bruno Fictício', href: '/bruno' };

describe('collaboration/MeasureCollaboration', () => {
    it('links straight to the form on a measure of one student', () => {
        const wrapper = mount(MeasureCollaboration, { props: { students: [ana], requests: [], group: false } });

        expect(wrapper.get('[data-testid="request-from-class-measure"]').attributes('href')).toBe('/ana');
        expect(wrapper.find('[data-testid="choose-student"]').exists()).toBe(false);
    });

    it('asks which student on a group measure, also when only one is left', async () => {
        for (const students of [[ana, bruno], [bruno]]) {
            const wrapper = mount(MeasureCollaboration, { props: { students, requests: [], group: true } });
            const toggle = wrapper.get('[data-testid="choose-student"]');

            expect(wrapper.find('[data-testid="request-about-student"]').exists()).toBe(false);
            await toggle.trigger('click');
            expect(toggle.attributes('aria-expanded')).toBe('true');
            expect(wrapper.findAll('[data-testid="request-about-student"]').map((link) => [link.text(), link.attributes('href')])).toEqual(students.map((student) => [student.name, student.href]));
            expect(toggle.classes()).toContain('min-h-11');
        }
    });

    it('shows the state with the student, and no way to ask when the server offers none', () => {
        const wrapper = mount(MeasureCollaboration, {
            props: { students: [], group: true, requests: [{ href: '/r', kind_label: 'Apoio', status_label: 'Enviado', phase: 'request', counterpart: 'Colega', student: 'Ana Fictícia' }] },
        });

        expect(wrapper.find('[data-testid="choose-student"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="linked-direct-request"]').text()).toContain('Enviado · Colega · sobre Ana Fictícia');
    });
});
