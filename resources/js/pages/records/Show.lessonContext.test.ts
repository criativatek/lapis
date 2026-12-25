import { mount } from '@vue/test-utils';
import { afterAll, beforeAll, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Show from './Show.vue';

// Q6: o aviso «a partir da aula» não pode dizer que a data é a da aula quando a aula ainda não
// aconteceu — o registo fica com a data de hoje (datas futuras são recusadas).
vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
    router: {
        post: vi.fn(),
        put: vi.fn(),
        delete: vi.fn(),
        get: vi.fn(),
        on: vi.fn(() => () => {}),
        visit: vi.fn(),
        reload: vi.fn(),
    },
    usePage: () => ({ props: {} }),
    useForm: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            errors: {},
            processing: false,
            post: vi.fn(),
            put: vi.fn(),
            reset: vi.fn(),
            clearErrors: vi.fn(),
        }),
}));

function contextText(date: string): string {
    const wrapper = mount(Show, {
        props: {
            schoolClass: {
                ulid: 'class-1',
                label: '7.º A',
                subject: 'Português',
            },
            enrollments: [],
            activeEnrollmentIds: [],
            domains: [],
            kinds: [
                {
                    value: 'note',
                    label: 'Observação',
                    group: 'other',
                    group_label: 'Outros',
                },
            ],
            severities: [],
            records: [],
            consultation: { year: 'year-1', class: 'class-1' },
            ai: { available: false, reason: null },
            incidentRewrite: null,
            incidentRewriteError: null,
            lessonContext: { ulid: 'lesson-1', date, label: 'Aula n.º 3' },
        },
    });
    const text = wrapper.find('[data-test="lesson-context"]').text();
    wrapper.unmount();

    return text;
}

describe('records/Show — contexto da aula', () => {
    beforeAll(() =>
        vi.useFakeTimers({ now: new Date('2026-10-12T10:00:00Z') }),
    );
    afterAll(() => vi.useRealTimers());

    it('numa aula já dada diz que a data é a da aula', () => {
        expect(contextText('2026-10-09')).toContain(
            'A data do registo é a da aula.',
        );
    });

    it('numa aula futura diz que o registo fica com a data de hoje', () => {
        const text = contextText('2026-10-20');

        expect(text).not.toContain('A data do registo é a da aula.');
        expect(text).toContain('o registo fica com a data de hoje');
    });
});
