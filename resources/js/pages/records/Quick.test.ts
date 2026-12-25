import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Quick from './Quick.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        props: { href: { type: String, required: true } },
        setup: (props, { attrs, slots }) => () => h('a', { ...attrs, href: props.href }, slots.default?.()),
    }),
}));

const lessons = [
    { ulid: 'L1', label: '7.º A', subject: 'Português', starts_at: '10:00', ends_at: '10:50', current: true, href: '/classes/C1/records?aula=L1&voltar=/registar' },
    { ulid: 'L2', label: '8.º B · T1', subject: 'Português', starts_at: '14:00', ends_at: '14:50', current: false, href: '/classes/C2/records?aula=L2&voltar=/registar' },
];

const classes = [
    { ulid: 'C1', label: '7.º A', subject: 'Português', href: '/classes/C1/records?voltar=/registar' },
    { ulid: 'C2', label: '8.º B', subject: 'Português', href: '/classes/C2/records?voltar=/registar' },
];

describe('records/Quick', () => {
    it('lists today’s lessons and every class, each as a link to the records page', () => {
        const wrapper = mount(Quick, { props: { lessonsAvailable: true, lessons, classes } });

        expect(wrapper.text()).toContain('Aulas de agora e de hoje');
        const lessonLinks = wrapper.findAll('[data-test="quick-lesson"]');
        expect(lessonLinks).toHaveLength(2);
        expect(lessonLinks[0].attributes('href')).toBe('/classes/C1/records?aula=L1&voltar=/registar');
        expect(lessonLinks[0].text()).toContain('10:00–10:50');
        expect(lessonLinks[1].text()).toContain('8.º B · T1');

        const classLinks = wrapper.findAll('[data-test="quick-class"]');
        expect(classLinks.map((link) => link.attributes('href'))).toEqual(['/classes/C1/records?voltar=/registar', '/classes/C2/records?voltar=/registar']);
        wrapper.unmount();
    });

    it('marks only the current lessons with «Agora»', () => {
        const wrapper = mount(Quick, { props: { lessonsAvailable: true, lessons, classes } });
        const lessonLinks = wrapper.findAll('[data-test="quick-lesson"]');

        expect(lessonLinks[0].find('[data-test="quick-now"]').text()).toBe('Agora');
        expect(lessonLinks[1].find('[data-test="quick-now"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('without the lessons module shows only the classes, with no mention of plans', () => {
        const wrapper = mount(Quick, { props: { lessonsAvailable: false, lessons: [], classes } });

        expect(wrapper.text()).not.toContain('Aulas de agora');
        expect(wrapper.text()).not.toContain('Pro');
        expect(wrapper.findAll('[data-test="quick-class"]')).toHaveLength(2);
        wrapper.unmount();
    });

    it('without classes says so and links to the classes page', () => {
        const wrapper = mount(Quick, { props: { lessonsAvailable: true, lessons: [], classes: [] } });

        expect(wrapper.text()).toContain('Ainda não tem turmas onde possa registar.');
        expect(wrapper.find('[data-test="quick-classes-link"]').attributes('href')).toBe('/classes');
        wrapper.unmount();
    });
});
