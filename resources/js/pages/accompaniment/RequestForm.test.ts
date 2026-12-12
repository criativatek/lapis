import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import RequestForm from './RequestForm.vue';
import type { Props } from './RequestForm.vue';

const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[] }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => {
        const form: Record<string, unknown> = reactive({ ...data, errors: {}, processing: false, post: vi.fn() });
        form.transform = vi.fn((callback: (value: Record<string, unknown>) => Record<string, unknown>) => {
            form.transformed = callback({ ...data, ...form });

            return form;
        });
        mocks.forms.push(form);

        return form;
    },
}));

function props(overrides: Partial<Props> = {}): Props {
    return {
        student: { ulid: 'stu-1', identification: 'Aluna Fictícia' },
        personal: false,
        contexts: [
            { value: 'class:cls-1', label: 'Turma 8.º B · Português' },
            { value: 'accompaniment:acc-1', label: 'O meu acompanhamento — Tutoria' },
        ],
        defaults: { context: 'class:cls-1', kind: null, purpose: '', intervention_ulid: null },
        kinds: [
            { value: 'observation', label: 'Observação' },
            { value: 'consultation', label: 'Consultoria' },
        ],
        responsibilities: [
            { value: 'direct_support', label: 'Apoio direto' },
            { value: 'tutoring', label: 'Tutoria' },
            { value: 'class_direction', label: 'Direção de turma' },
        ],
        holders: [
            { name: 'Profissional de Apoio', responsibilities: ['direct_support'], responsibility_label: 'Apoio direto' },
            { name: 'Tutora', responsibilities: ['tutoring'], responsibility_label: 'Tutoria' },
        ],
        members: [{ id: 7, name: 'Professora de Educação Especial' }],
        today: '2026-10-15',
        area: { organization: false },
        ...overrides,
    };
}

describe('accompaniment/RequestForm', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('starts addressed to whoever accompanies the student and shows whom it reaches', async () => {
        const wrapper = mount(RequestForm, { props: props() });

        expect(wrapper.get('[data-testid="request-responsibility"]').text()).toContain('Profissional de Apoio (Apoio direto); Tutora (Tutoria)');

        // Only the responsibilities someone holds today are offered.
        const options = wrapper.findAll('#request-responsibility option').map((option) => option.text());
        expect(options).toEqual(['Qualquer responsabilidade', 'Apoio direto', 'Tutoria']);

        await wrapper.get('#request-responsibility').setValue('tutoring');
        expect(wrapper.get('[data-testid="request-responsibility"]').text()).toContain('Chega a: Tutora (Tutoria).');
    });

    it('reaches a professional through any of the responsibilities of one accompaniment', async () => {
        const wrapper = mount(RequestForm, {
            props: props({
                holders: [
                    { name: 'Professora de Educação Especial', responsibilities: ['direct_support', 'co_teaching'], responsibility_label: 'Apoio direto, Coadjuvação em sala' },
                    { name: 'Tutora', responsibilities: ['tutoring'], responsibility_label: 'Tutoria' },
                ],
                responsibilities: [
                    { value: 'direct_support', label: 'Apoio direto' },
                    { value: 'co_teaching', label: 'Coadjuvação em sala' },
                    { value: 'tutoring', label: 'Tutoria' },
                    { value: 'class_direction', label: 'Direção de turma' },
                ],
            }),
        });

        const options = wrapper.findAll('#request-responsibility option').map((option) => option.text());
        expect(options).toEqual(['Qualquer responsabilidade', 'Apoio direto', 'Coadjuvação em sala', 'Tutoria']);

        await wrapper.get('#request-responsibility').setValue('co_teaching');
        expect(wrapper.get('[data-testid="request-responsibility"]').text()).toContain('Chega a: Professora de Educação Especial (Apoio direto, Coadjuvação em sala).');

        await wrapper.get('#request-responsibility').setValue('direct_support');
        expect(wrapper.get('[data-testid="request-responsibility"]').text()).toContain('Chega a: Professora de Educação Especial (Apoio direto, Coadjuvação em sala).');
    });

    it('posts to the student with only the recipient fields of the chosen kind of recipient', async () => {
        const wrapper = mount(RequestForm, { props: props() });
        const form = mocks.forms[0];

        await wrapper.find('input[value="member"]').setValue(true);
        await wrapper.get('#request-member').setValue('7');
        await wrapper.find('input[value="observation"]').setValue(true);
        await wrapper.get('#request-purpose').setValue('Observar a leitura em aula.');
        await wrapper.get('[data-testid="request-form"]').trigger('submit');

        expect(form.post).toHaveBeenCalledWith('/acompanhamento/alunos/stu-1/pedidos', { preserveScroll: true });
        expect(form.transformed).toMatchObject({ recipient_type: 'member', recipient_responsibility: null, external_recipient: null, due_on: null, intervention_ulid: null });
    });

    it('in a personal account asks only for someone outside and says nothing is sent', () => {
        const wrapper = mount(RequestForm, { props: props({ personal: true, holders: [], members: [], contexts: [{ value: 'class:cls-1', label: 'Turma 5.º C' }] }) });

        expect(wrapper.find('[data-testid="request-external"]').exists()).toBe(true);
        expect(wrapper.find('input[value="member"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('A aplicação não envia o pedido');
        expect(wrapper.get('[data-testid="request-submit"]').text()).toBe('Preparar pedido');
        expect(wrapper.get('[data-testid="request-context-label"]').text()).toBe('Contexto: Turma 5.º C');
    });

    it('carries the measure it started from and warns against diagnoses', () => {
        const wrapper = mount(RequestForm, {
            props: props({ defaults: { context: 'accompaniment:acc-1', kind: 'consultation', purpose: 'A propósito da medida «Tempo suplementar»: ', intervention_ulid: 'int-1' } }),
        });

        expect((wrapper.get('#request-purpose').element as HTMLTextAreaElement).value).toBe('A propósito da medida «Tempo suplementar»: ');
        expect(mocks.forms[0].intervention_ulid).toBe('int-1');
        expect(wrapper.find('[data-testid="sensitive-text-hint"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="collaboration-request-notice"]').exists()).toBe(true);
    });

    it('keeps the choices at least 44 px tall', () => {
        const wrapper = mount(RequestForm, { props: props() });

        const choices = wrapper.findAll('fieldset label').filter((label) => label.find('input').exists());

        expect(choices.length).toBeGreaterThan(0);

        for (const label of choices) {
            expect(label.classes()).toContain('min-h-11');
        }
    });

    it('starts from an assessment element with the type, purpose and due date the server proposes, and says the adaptation applies anyway', async () => {
        const wrapper = mount(RequestForm, {
            props: props({
                defaults: {
                    context: 'class:cls-1',
                    kind: 'observation',
                    purpose: 'Articulação para aplicar adaptações à avaliação no elemento «Teste de leitura», previsto para 20/10/2026: Tempo suplementar. ',
                    intervention_ulid: null,
                    instrument_ulid: 'el-1',
                    due_on: '2026-10-20',
                },
                instrument: { title: 'Teste de leitura', applied_on: '2026-10-20' },
            }),
        });
        const form = mocks.forms[0];

        const block = wrapper.get('[data-testid="request-instrument"]');
        expect(block.text()).toContain('Teste de leitura · 20/10/2026');
        expect(block.text()).toContain('aplicam-se independentemente da resposta');
        expect((wrapper.get('#request-purpose').element as HTMLTextAreaElement).value).toContain('Tempo suplementar');
        expect((wrapper.get('#request-due').element as HTMLInputElement).value).toBe('2026-10-20');
        // O prazo proposto vê-se: a secção «Mais» abre.
        expect(wrapper.get('details').attributes('open')).toBeDefined();

        await wrapper.get('[data-testid="request-form"]').trigger('submit');

        expect(form.transformed).toMatchObject({ instrument_ulid: 'el-1', due_on: '2026-10-20', kind: 'observation' });
    });

    it('shows no element block and sends no element in the ordinary form', async () => {
        const wrapper = mount(RequestForm, { props: props() });

        expect(wrapper.find('[data-testid="request-instrument"]').exists()).toBe(false);

        await wrapper.get('[data-testid="request-form"]').trigger('submit');

        expect(mocks.forms[0].transformed).toMatchObject({ instrument_ulid: null, due_on: null });
    });
});
