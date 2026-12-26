import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

const puts = vi.hoisted(
    () => [] as { url: string; data: Record<string, unknown> }[],
);

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    usePage: () => ({ url: '/superior', props: {} }),
    useForm: (data: Record<string, unknown>) => ({
        ...data,
        errors: {},
        processing: false,
        reset: vi.fn(),
        clearErrors: vi.fn(),
        post: vi.fn(),
        put(url: string) {
            puts.push({ url, data: { ...this } });
        },
    }),
}));

const year = {
    ulid: 'y1',
    label: '2026/2027',
    starts_on: '2026-09-01',
    ends_on: '2027-07-31',
    institution_name: null,
    units: [
        {
            ulid: 'u1',
            name: 'Unidade Teste',
            code: 'UT1',
            label: '1.º semestre',
            students_count: 2,
            has_regime: false,
        },
    ],
};

describe('higher-education/Index', () => {
    it('sem anos guia: criar o ano, depois a unidade', () => {
        const wrapper = mount(Index, {
            props: { years: [], subjects: [], canCreate: true },
        });

        expect(wrapper.text()).not.toContain('Experimental');
        expect(wrapper.get('[data-test="first-year"]').text()).toContain(
            'Criar o ano letivo',
        );
        // Decisão de 23/12: o aviso uniforme, texto exato.
        expect(wrapper.get('[data-test="pauta-notice"]').text()).toBe(
            'Documento de apoio à avaliação. Não substitui a pauta oficial da instituição.',
        );
    });

    it('mostra as unidades com «Regime por definir» e a ligação à UC', () => {
        const wrapper = mount(Index, {
            props: { years: [year], subjects: [], canCreate: true },
        });

        expect(wrapper.text()).toContain('Regime por definir');
        expect(wrapper.text()).toContain('2 estudantes');
        expect(wrapper.get('a[href="/superior/unidades/u1"]').text()).toContain(
            'Unidade Teste',
        );
    });

    it('nos anos letivos corrige-se um ano já criado, com o que lá está', async () => {
        const wrapper = mount(Index, {
            props: {
                years: [year],
                subjects: [],
                canCreate: true,
                view: 'anos',
            },
            attachTo: document.body,
        });

        await wrapper.get('[data-test="edit-year-y1"]').trigger('click');

        expect(document.body.textContent).toContain('Editar ano letivo');
        document.body
            .querySelector('[role="dialog"] form')!
            .dispatchEvent(new Event('submit'));

        expect(puts.at(-1)?.url).toBe('/superior/anos/y1');
        expect(puts.at(-1)?.data.label).toBe('2026/2027');
        expect(puts.at(-1)?.data.starts_on).toBe('2026-09-01');
        wrapper.unmount();
    });
});
