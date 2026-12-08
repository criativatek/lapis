import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import CompareVersions from './CompareVersions.vue';

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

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
    router: { get: mocks.get },
}));

const base = {
    profile: {
        ulid: 'p1',
        name: 'Português 7.º',
        subject: 'Português',
        academic_year: '2026/2027',
        grade_levels_label: '7.º',
    },
    versions: [
        { ulid: 'v2', number: 2, status_label: 'Em preparação' },
        { ulid: 'v1', number: 1, status_label: 'Disponível' },
    ],
    fromUlid: 'v1',
    toUlid: 'v2',
};

describe('CompareVersions', () => {
    it('marks the domains and rules that changed and says whether the scale changed', () => {
        const wrapper = mount(CompareVersions, {
            props: {
                ...base,
                comparison: {
                    from: {
                        version: 1,
                        scale: { name: 'Escala 1 a 5', kind: 'level' },
                    },
                    to: {
                        version: 2,
                        scale: {
                            name: 'Percentagem (0 a 100)',
                            kind: 'percentage',
                        },
                    },
                    scale_changes: true,
                    domains_same: true,
                    weights_same: false,
                    rules_same: false,
                    domains: [
                        {
                            name: 'Oralidade',
                            from_weight: '50',
                            to_weight: '60',
                            changed: true,
                        },
                        {
                            name: 'Escrita',
                            from_weight: '50',
                            to_weight: '50',
                            changed: false,
                        },
                    ],
                    rules: [
                        {
                            field: 'rounding_mode',
                            label: 'Arredondamento',
                            from: 'Meio para cima',
                            to: 'Para baixo',
                            changed: true,
                        },
                        {
                            field: 'rounding_scale',
                            label: 'Casas decimais',
                            from: '0',
                            to: '0',
                            changed: false,
                        },
                    ],
                },
            },
        });

        expect(wrapper.get('[data-test="compare-scale"]').text()).toContain(
            'escala diferente',
        );
        const domains = wrapper.findAll('[data-test="compare-domain"]');
        expect(domains[0].classes().join(' ')).toContain('bg-amber-50');
        expect(domains[0].text()).toContain('50%');
        expect(domains[0].text()).toContain('60%');
        expect(domains[1].classes().join(' ')).not.toContain('bg-amber-50');
        const rules = wrapper.findAll('[data-test="compare-rule"]');
        expect(rules[0].classes().join(' ')).toContain('bg-amber-50');
        expect(rules[1].classes().join(' ')).not.toContain('bg-amber-50');
        expect(wrapper.find('[data-test="compare-identical"]').exists()).toBe(
            false,
        );
        // The difference is also said in words, never only by colour.
        expect(domains[0].get('[data-test="change-marker"]').text()).toBe(
            'alterado',
        );
        expect(domains[1].find('[data-test="change-marker"]').exists()).toBe(
            false,
        );
        expect(rules[0].get('[data-test="change-marker"]').text()).toBe(
            'alterado',
        );
        expect(rules[1].find('[data-test="change-marker"]').exists()).toBe(
            false,
        );
    });

    it('says «novo» and «retirado» for a domain that only one version has', () => {
        const wrapper = mount(CompareVersions, {
            props: {
                ...base,
                comparison: {
                    from: { version: 1, scale: null },
                    to: { version: 2, scale: null },
                    scale_changes: false,
                    domains_same: false,
                    weights_same: false,
                    rules_same: true,
                    domains: [
                        {
                            name: 'Escrita',
                            from_weight: null,
                            to_weight: '40',
                            changed: true,
                        },
                        {
                            name: 'Leitura',
                            from_weight: '40',
                            to_weight: null,
                            changed: true,
                        },
                    ],
                    rules: [],
                },
            },
        });

        const markers = wrapper
            .findAll('[data-test="change-marker"]')
            .map((marker) => marker.text());
        expect(markers).toEqual(['novo', 'retirado']);
    });

    it('says when the two versions are the same, and asks to choose when there is nothing to compare', () => {
        const same = mount(CompareVersions, {
            props: {
                ...base,
                comparison: {
                    from: { version: 1, scale: null },
                    to: { version: 1, scale: null },
                    scale_changes: false,
                    domains_same: true,
                    weights_same: true,
                    rules_same: true,
                    domains: [],
                    rules: [],
                },
            },
        });
        expect(same.find('[data-test="compare-identical"]').exists()).toBe(
            true,
        );

        const none = mount(CompareVersions, {
            props: { ...base, fromUlid: null, toUlid: null, comparison: null },
        });
        expect(none.get('[data-test="compare-empty"]').text()).toContain(
            'Escolha duas versões',
        );
    });

    it('asks the server for the chosen pair', async () => {
        const wrapper = mount(CompareVersions, {
            props: { ...base, comparison: null },
        });

        await wrapper.get('[data-test="compare-submit"]').trigger('submit');
        await wrapper.get('form').trigger('submit');

        expect(mocks.get).toHaveBeenCalledWith(
            '/assessment-profiles/p1/versions/compare',
            { from: 'v1', to: 'v2' },
            expect.anything(),
        );
    });
});
