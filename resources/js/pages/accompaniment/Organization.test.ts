import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Organization from './Organization.vue';
import type { Props } from './Organization.vue';

const inertia = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { get: inertia.get, post: inertia.post },
}));

function props(overrides: Partial<Props> = {}): Props {
    return {
        accompaniments: {
            data: [
                {
                    ulid: 'acc-1',
                    professional: 'Profissional Fictícia',
                    identification: 'ALU-AB12',
                    responsibility_label: 'Apoio direto',
                    starts_on: '2026-09-14',
                    ends_on: null,
                    ended: false,
                    can_end: true,
                },
            ],
            links: [],
            total: 1,
        },
        filter: 'vigentes',
        area: { organization: true },
        ...overrides,
    };
}

describe('accompaniment/Organization', () => {
    beforeEach(() => {
        inertia.get.mockReset();
        inertia.post.mockReset();
    });

    it('shows who accompanies whom, with responsibility and dates — assignments only', () => {
        const wrapper = mount(Organization, { props: props() });

        expect(wrapper.text()).toContain('Profissional Fictícia');
        expect(wrapper.text()).toContain('ALU-AB12');
        expect(wrapper.text()).toContain('Apoio direto');
        expect(wrapper.text()).toContain('desde 14/09/2026');
        expect(wrapper.text()).toContain('O responsável vê as atribuições, não o conteúdo dos acompanhamentos.');
        expect(wrapper.text()).not.toMatch(/finalidade|informação partilhada/i);
    });

    it('offers to assign a student and to end an assignment after confirming', async () => {
        const wrapper = mount(Organization, { props: props() });

        expect(wrapper.find('a[href="/acompanhamento/novo"]').exists()).toBe(true);

        vi.stubGlobal('confirm', vi.fn(() => true));
        await wrapper.findAll('button').find((button) => button.text() === 'Terminar')!.trigger('click');
        vi.unstubAllGlobals();

        expect(inertia.post).toHaveBeenCalledWith('/acompanhamento/acc-1/terminar', {}, expect.anything());
    });

    it('does not offer to end what is already finished', () => {
        const wrapper = mount(Organization, {
            props: props({
                filter: 'terminados',
                accompaniments: {
                    data: [{ ulid: 'acc-2', professional: 'Profissional Fictícia', identification: 'ALU-AB12', responsibility_label: 'Tutoria', starts_on: '2025-09-14', ends_on: '2026-06-30', ended: true, can_end: false }],
                    links: [],
                    total: 1,
                },
            }),
        });

        expect(wrapper.findAll('button').some((button) => button.text() === 'Terminar')).toBe(false);
        expect(wrapper.text()).toContain('até 30/06/2026');
    });

    it('says plainly that nothing is assigned yet', () => {
        const wrapper = mount(Organization, { props: props({ accompaniments: { data: [], links: [], total: 0 } }) });

        expect(wrapper.text()).toContain('Ainda não há acompanhamentos atribuídos.');
    });

    it('offers «Reatribuir» only on the rows the server allows', () => {
        const base = props().accompaniments.data[0];
        const wrapper = mount(Organization, {
            props: props({
                accompaniments: {
                    data: [
                        { ...base, ulid: 'acc-1', can_reassign: true },
                        { ...base, ulid: 'acc-2', can_reassign: false },
                    ],
                    links: [],
                    total: 2,
                },
            }),
        });

        expect(wrapper.find('a[href="/acompanhamento/acc-1/reatribuir"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/acompanhamento/acc-2/reatribuir"]').exists()).toBe(false);
    });
});
