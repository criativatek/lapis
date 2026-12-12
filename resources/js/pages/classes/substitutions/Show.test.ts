import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Show from './Show.vue';

type Call = { method: string; url: string; data: unknown };

const calls: Call[] = [];

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => {
        let transformer: (payload: Record<string, unknown>) => unknown = (payload) => payload;
        const form = reactive({
            ...data,
            errors: {} as Record<string, string>,
            processing: false,
            transform(callback: (payload: Record<string, unknown>) => unknown) {
                transformer = callback;

                return form;
            },
            reset: vi.fn(),
            post: (url: string) => calls.push({ method: 'post', url, data: transformer({ ...snapshot() }) }),
            put: (url: string) => calls.push({ method: 'put', url, data: transformer({ ...snapshot() }) }),
            delete: (url: string) => calls.push({ method: 'delete', url, data: null }),
        });
        const snapshot = () => Object.fromEntries(Object.keys(data).map((key) => [key, (form as Record<string, unknown>)[key]]));

        return form;
    },
}));

const wrappers: VueWrapper[] = [];

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    document.body.innerHTML = '';
    calls.splice(0);
    vi.restoreAllMocks();
});

const substitution = {
    ulid: 'sub-1',
    kind: 'temporary',
    name: 'Sílvio Substituto',
    starts_on: '2027-01-11',
    expected_end_on: '2027-02-05',
    ends_on: null,
    pending: { tone: 'info', label: 'Fim previsto em 2 dias' },
};

const baseClass = {
    ulid: 'class-1',
    label: '7.º A',
    subject: 'Matemática',
    academic_year: '2026/2027',
    titulars: ['Teresa Titular'],
    open: true,
    teachers: [
        { name: 'Teresa Titular', role: 'Titular' },
        { name: 'Sílvio Substituto', role: 'Substituto(a)' },
    ],
    substitutions: [substitution],
};

const members = [
    { id: 1, name: 'Teresa Titular', in_class: true, titular: true },
    { id: 2, name: 'Sílvio Substituto', in_class: true, titular: false },
    { id: 3, name: 'Nuno Novo', in_class: false, titular: false },
];

function mountPage(schoolClass: Record<string, unknown> = {}, history: unknown[] = []) {
    const wrapper = mount(Show, {
        props: { schoolClass: { ...baseClass, ...schoolClass }, members, today: '2027-01-11', history } as never,
    });
    wrappers.push(wrapper);

    return wrapper;
}

describe('classes/substitutions/Show — gerir as substituições de uma turma', () => {
    it('shows who is linked to the class with the role in words, and the substitution in force', () => {
        const wrapper = mountPage();

        expect(wrapper.get('[data-testid="substitution-teachers"]').text()).toContain('Sílvio Substituto — Substituto(a)');
        const current = wrapper.get('[data-testid="substitution-current"]');
        expect(current.text()).toContain('Substituto(a), desde 11/01/2027');
        expect(current.text()).toContain('Fim previsto em 2 dias');
        expect((current.get('#expected-sub-1').element as HTMLInputElement).value).toBe('2027-02-05');
        expect(current.get('#ends-sub-1').attributes('min')).toBe('2027-01-11');
    });

    it('starts a temporary substitution with a member who is not yet in the class', async () => {
        const wrapper = mountPage({ substitutions: [] });
        const form = wrapper.get('[data-testid="substitution-start-form"]');

        // Só quem ainda não está ligado à turma é candidato.
        expect(form.findAll('#substitute option').map((option) => option.text())).toEqual(['Escolher membro…', 'Nuno Novo']);

        await form.get('#substitute').setValue(3);
        await form.get('#expected-end').setValue('2027-02-05');
        await form.trigger('submit');

        expect(calls).toEqual([
            { method: 'post', url: '/classes/substitutions/class-1', data: { member: 3, expected_end_on: '2027-02-05', ends_on: null } },
        ]);
    });

    it('changes the dates and ends a substitution only after confirmation', async () => {
        const wrapper = mountPage();
        const current = wrapper.get('[data-testid="substitution-current"]');

        await current.get('#ends-sub-1').setValue('2027-02-12');
        await current.get('form').trigger('submit');

        expect(calls[0]).toEqual({
            method: 'put',
            url: '/classes/substitutions/class-1/sub-1',
            data: { expected_end_on: '2027-02-05', ends_on: '2027-02-12' },
        });

        const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValueOnce(true);
        await current.get('[data-testid="substitution-end"]').trigger('click');
        expect(calls).toHaveLength(1);
        await current.get('[data-testid="substitution-end"]').trigger('click');
        expect(confirm).toHaveBeenLastCalledWith(expect.stringContaining('Sílvio Substituto deixa de ter acesso a 7.º A de imediato'));
        expect(calls[1]).toEqual({ method: 'delete', url: '/classes/substitutions/class-1/sub-1', data: null });
    });

    it('passes the ownership, with or without a bounded handover for the previous titular', async () => {
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        const wrapper = mountPage();
        const form = wrapper.get('[data-testid="substitution-transfer-form"]');

        // Quem já é titular não é candidato; o substituto é.
        expect(form.findAll('#new-titular option').map((option) => option.text())).toEqual(['Escolher membro…', 'Sílvio Substituto', 'Nuno Novo']);

        await form.get('#new-titular').setValue(3);
        await form.trigger('submit');
        expect(calls[0]).toEqual({
            method: 'post',
            url: '/classes/substitutions/class-1/transfer',
            data: { member: 3, handover: false, handover_ends_on: null },
        });

        expect(form.find('#handover-end').exists()).toBe(false);
        await form.get('input[type="checkbox"]').setValue(true);
        await form.get('#handover-end').setValue('2027-01-25');
        await form.trigger('submit');
        expect(calls[1].data).toEqual({ member: 3, handover: true, handover_ends_on: '2027-01-25' });
    });

    it('offers nothing to change in an archived class, and asks for a titular before a substitute', () => {
        const archived = mountPage({ open: false });

        expect(archived.find('[data-testid="substitution-closed"]').exists()).toBe(true);
        expect(archived.find('[data-testid="substitution-start-form"]').exists()).toBe(false);
        expect(archived.find('[data-testid="substitution-transfer-form"]').exists()).toBe(false);

        const withoutTitular = mountPage({ titulars: [], substitutions: [] });

        expect(withoutTitular.find('[data-testid="substitution-no-titular"]').exists()).toBe(true);
        expect(withoutTitular.find('[data-testid="substitution-start-form"]').exists()).toBe(false);
        expect(withoutTitular.find('[data-testid="substitution-transfer-form"]').exists()).toBe(true);
    });

    it('lists the whole history of the class, without naming a closed account', () => {
        const wrapper = mountPage({}, [
            { name: 'Teresa Titular', role: 'Titular', started_on: '2026-09-14', ended_on: null, start_reason: 'Criou a turma', end_reason: null },
            { name: null, role: 'Substituto(a)', started_on: '2026-11-03', ended_on: '2026-11-20', start_reason: 'Início de substituição', end_reason: 'Fim da substituição' },
        ]);

        expect(wrapper.get('[data-testid="substitution-history"]').findAll('li').map((line) => line.text())).toEqual([
            'Teresa Titular — Titular · desde 14/09/2026 · Criou a turma',
            'um professor que já não está na organização — Substituto(a) · de 03/11/2026 a 20/11/2026 · Início de substituição; Fim da substituição',
        ]);
    });
});
