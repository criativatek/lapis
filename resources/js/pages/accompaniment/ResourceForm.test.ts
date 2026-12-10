import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import ResourceForm from './ResourceForm.vue';

const submitted = vi.hoisted(() => [] as Array<{ method: string; url: string; data: Record<string, unknown> }>);

vi.mock('@inertiajs/vue3', () => ({
    Head: { template: '<div />' },
    Link: { props: ['href'], template: '<a :href="href"><slot /></a>' },
    useForm: (initial: Record<string, unknown>) => {
        const form = reactive({
            ...initial,
            errors: {} as Record<string, string>,
            processing: false,
            post(url: string) {
                submitted.push({ method: 'post', url, data: JSON.parse(JSON.stringify(dataOf(form))) });
            },
            put(url: string) {
                submitted.push({ method: 'put', url, data: JSON.parse(JSON.stringify(dataOf(form))) });
            },
        });

        function dataOf(source: Record<string, unknown>): Record<string, unknown> {
            return Object.fromEntries(Object.keys(initial).map((key) => [key, source[key]]));
        }

        return form;
    },
}));

const options = {
    kinds: [
        { value: 'strategy', label: 'Estratégia' },
        { value: 'material', label: 'Material' },
    ],
    areas: [
        { value: 'reading', label: 'Leitura' },
        { value: 'autonomy', label: 'Autonomia' },
    ],
    needSuggestions: ['Interpretação de enunciados'],
};

const limits = { title: 150, description: 2000, url: 2048, source: 300, licence: 300, tag: 60, perFacet: 10 };

describe('accompaniment/ResourceForm', () => {
    beforeEach(() => {
        submitted.length = 0;
    });

    it('says a resource is not about students and the app keeps no files, and asks only kind and title', () => {
        const wrapper = mount(ResourceForm, { props: { mode: 'create', resource: null, options, limits, canShare: true, area: { organization: false } } });

        const hint = wrapper.find('[data-testid="resource-hint"]').text();
        expect(hint).toContain('não escreva nomes nem dados de alunos');
        expect(hint).toContain('não guarda ficheiros');
        expect(wrapper.find('input[type="file"]').exists()).toBe(false);
        expect(wrapper.text()).not.toMatch(/diagnóstico[^.]*\(obrigat/i);
        expect(wrapper.findAll('[required]')).toHaveLength(2);
    });

    it('sends the facets as lists: areas by tap, needs and free tags by typing', async () => {
        const wrapper = mount(ResourceForm, { props: { mode: 'create', resource: null, options, limits, canShare: false, area: { organization: false } } });

        await wrapper.find('[data-testid="resource-title"]').setValue('Pictogramas');
        await wrapper.find('[data-area="autonomy"]').trigger('click');
        expect(wrapper.find('[data-area="autonomy"]').attributes('aria-pressed')).toBe('true');

        const needs = wrapper.find('[data-testid="tag-list-resource-needs"] input');
        await needs.setValue('Organização da rotina');
        await needs.trigger('keydown', { key: 'Enter' });
        await needs.setValue('organização da rotina');
        await needs.trigger('keydown', { key: 'Enter' });

        const tags = wrapper.find('[data-testid="tag-list-resource-tags"] input');
        await tags.setValue('DUA');
        // Escrito e não acrescentado: sair do campo acrescenta (nada se perde ao guardar).
        await tags.trigger('blur');

        await wrapper.find('[data-testid="resource-form"]').trigger('submit');

        expect(submitted[0].method).toBe('post');
        expect(submitted[0].url).toBe('/acompanhamento/biblioteca');
        expect(submitted[0].data).toMatchObject({
            kind: 'strategy',
            title: 'Pictogramas',
            areas: ['autonomy'],
            needs: ['Organização da rotina'],
            tags: ['DUA'],
            competences: [],
            objectives: [],
        });
    });

    it('edits an existing resource in place', async () => {
        const wrapper = mount(ResourceForm, {
            props: {
                mode: 'edit',
                resource: {
                    ulid: 'r1',
                    kind: 'material',
                    title: 'Cartões',
                    description: null,
                    url: 'https://exemplo.test',
                    source: null,
                    licence_note: null,
                    areas: ['reading'],
                    needs: [],
                    competences: ['Leitura'],
                    objectives: [],
                    tags: [],
                    shared: false,
                    archived: false,
                },
                options,
                limits,
                canShare: true,
                area: { organization: false },
            },
        });

        await wrapper.find('[data-testid="resource-form"]').trigger('submit');

        expect(submitted[0]).toMatchObject({ method: 'put', url: '/acompanhamento/biblioteca/r1', data: { kind: 'material', areas: ['reading'], competences: ['Leitura'] } });
    });
});
