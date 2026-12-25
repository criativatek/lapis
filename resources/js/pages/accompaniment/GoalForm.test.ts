import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { StudentGoal } from '@/lib/studentGoals';
import GoalForm from './GoalForm.vue';
import type { Props } from './GoalForm.vue';

const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[], router: { get: vi.fn() } }));

vi.mock('@inertiajs/vue3', () => ({
    router: mocks.router,
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => {
        const form: Record<string, unknown> = reactive({ ...data, errors: {}, processing: false, post: vi.fn(), put: vi.fn() });
        form.transform = vi.fn(() => form);
        mocks.forms.push(form);

        return form;
    },
}));

function props(overrides: Partial<Props> = {}): Props {
    return {
        mode: 'create',
        student: { ulid: 'stu-1', identification: 'A. B.' },
        goal: null,
        suggestions: [
            { text: 'Ler e compreender instruções curtas.', source: 'Biblioteca comum' },
            { text: 'Organizar o material de trabalho.', source: 'Biblioteca da organização' },
        ],
        suggestionFilters: { area: null, q: '' },
        responsibles: [{ id: 1, name: 'Docente Fictício' }],
        defaults: { responsibles: [1], starts_on: '2026-10-15' },
        options: {
            areas: [
                { value: 'reading', label: 'Leitura' },
                { value: 'other', label: 'Outra' },
            ],
            indicators: [
                { value: 'narrative', label: 'Sem indicador (narrativa)' },
                { value: 'frequency', label: 'Frequência' },
                { value: 'qualitative_scale', label: 'Escala qualitativa' },
            ],
        },
        area: { organization: false },
        ...overrides,
    };
}

describe('accompaniment/GoalForm', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
        mocks.router.get.mockClear();
    });

    it('starts with the description only, and «Mais detalhes» reveals the rest', async () => {
        const wrapper = mount(GoalForm, { props: props() });

        expect(wrapper.find('#description').exists()).toBe(true);
        expect(wrapper.find('[data-testid="goal-details"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="sensitive-text-hint"]').exists()).toBe(true);

        await wrapper.get('[data-testid="more-details"]').trigger('click');

        const details = wrapper.get('[data-testid="goal-details"]');

        for (const label of ['Área', 'Prazo', 'Situação inicial', 'Resultado pretendido', 'Estratégias', 'Critérios de acompanhamento', 'Indicador', 'Responsáveis', 'Partilhar com os professores da turma']) {
            expect(details.text()).toContain(label);
        }
    });

    it('offers the library resources in the details and sends only their ulids', async () => {
        const goal = {
            ulid: 'goal-1', active: true, full: true, can_write: true, area: null, area_label: null, starts_on: '2026-09-20', due_on: null,
            overdue: false, status: 'in_progress', status_label: 'Em curso', status_changed_on: null, shared: false, author: 'Docente Fictício',
            indicator: { type: 'narrative', label: 'Narrativa', unit: null, target: null, target_label: null }, observations_count: 0,
            description: 'Ler.', strategies: null, initial_situation: null, expected_outcome: null, monitoring_criteria: null,
            responsibles: [], responsible_ids: [], observations: [], reviews: [],
            resources: [{ ulid: 'r1', title: 'Pictogramas', kind: 'material', kind_label: 'Material', url: null, archived: false, private: true, own: true }],
        } as StudentGoal;
        const wrapper = mount(GoalForm, { props: props({ mode: 'edit', goal }) });

        // Com recursos referidos, os detalhes abrem já.
        const picker = wrapper.get('[data-testid="resource-picker"]');
        expect(picker.text()).toContain('Pictogramas');
        expect(picker.text()).toContain('Os professores da turma não os veem.');

        await wrapper.get('[data-testid="goal-form"]').trigger('submit');
        const form = mocks.forms[0] as { transform: ReturnType<typeof vi.fn> };
        const transform = form.transform.mock.calls[0][0] as (data: Record<string, unknown>) => Record<string, unknown>;
        expect(transform({ indicator_type: 'narrative', indicator_unit: '', indicator_target: '' }).resources).toEqual(['r1']);
    });

    it('copies a library suggestion into the description, editable, never a link', async () => {
        const wrapper = mount(GoalForm, { props: props() });

        await wrapper.findAll('[data-testid="suggestion"]')[1].trigger('click');

        expect(mocks.forms.at(-1)!.description).toBe('Organizar o material de trabalho.');
        expect(wrapper.text()).toContain('Escolher uma sugestão copia o texto');
    });

    it('labels the suggestion filters, apart from the goal area', () => {
        const wrapper = mount(GoalForm, { props: props() });
        const area = wrapper.get('#suggestion-area');
        const search = wrapper.get('#suggestion-q');

        expect(area.attributes('aria-label')).toBe('Área das sugestões');
        expect(search.attributes('aria-label')).toBe('Procurar nas sugestões');
        // E o rótulo visível continua ligado ao campo.
        expect(wrapper.find('label[for="suggestion-area"]').text()).toBe('Área');
        expect(wrapper.find('label[for="suggestion-q"]').text()).toBe('Procurar');
    });

    it('asks the server for suggestions by area', async () => {
        const wrapper = mount(GoalForm, { props: props() });

        await wrapper.get('#suggestion-area').setValue('reading');

        expect(mocks.router.get).toHaveBeenCalledWith('/acompanhamento/alunos/stu-1/objetivos/novo', { area: 'reading' }, expect.objectContaining({ only: ['suggestions', 'suggestionFilters'] }));
    });

    it('offers the unit only for a frequency and the target only for numeric indicators', async () => {
        const wrapper = mount(GoalForm, { props: props() });
        await wrapper.get('[data-testid="more-details"]').trigger('click');

        expect(wrapper.find('#indicator-unit').exists()).toBe(false);
        expect(wrapper.find('#indicator-target').exists()).toBe(false);

        await wrapper.get('#indicator-type').setValue('frequency');
        expect(wrapper.find('#indicator-unit').exists()).toBe(true);
        expect(wrapper.find('#indicator-target').exists()).toBe(true);

        await wrapper.get('#indicator-type').setValue('qualitative_scale');
        expect(wrapper.find('#indicator-unit').exists()).toBe(false);
        expect(wrapper.find('#indicator-target').exists()).toBe(false);
    });

    it('creates with the accompanying professional as the default responsible', async () => {
        const wrapper = mount(GoalForm, { props: props() });

        await wrapper.get('#description').setValue('Pedir ajuda com palavras.');
        await wrapper.get('form').trigger('submit');

        const form = mocks.forms.at(-1)!;
        expect(form.responsibles).toEqual([1]);
        expect(form.share_with_class_teachers).toBe(false);
        expect(form.post).toHaveBeenCalledWith('/acompanhamento/alunos/stu-1/objetivos', expect.anything());
    });

    it('edits an existing goal with its details open and saves through the update route', async () => {
        const goal = {
            ulid: 'goal-1', active: true, full: true, can_write: true, area: 'reading', area_label: 'Leitura',
            starts_on: '2026-09-20', due_on: '2026-12-01', overdue: false, status: 'in_progress', status_label: 'Em curso',
            status_changed_on: null, shared: true, author: 'Docente Fictício',
            indicator: { type: 'frequency', label: 'Frequência', unit: 'vezes', target: '3', target_label: '3 vezes' },
            observations_count: 0, description: 'Ler.', strategies: 'Leitura a pares.', initial_situation: null,
            expected_outcome: null, monitoring_criteria: null, responsibles: ['Docente Fictício'], responsible_ids: [1], observations: [], reviews: [],
        } satisfies StudentGoal;

        const wrapper = mount(GoalForm, { props: props({ mode: 'edit', goal, suggestions: [], defaults: { responsibles: [1], starts_on: '2026-09-20' } }) });

        expect(wrapper.find('[data-testid="goal-details"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="goal-suggestions"]').exists()).toBe(false);
        expect((wrapper.get('[data-testid="share-toggle"]').element as HTMLInputElement).checked).toBe(true);

        await wrapper.get('form').trigger('submit');

        expect(mocks.forms.at(-1)!.put).toHaveBeenCalledWith('/acompanhamento/objetivos/goal-1', expect.anything());
    });
});
