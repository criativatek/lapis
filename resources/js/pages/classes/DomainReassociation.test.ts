import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import DomainReassociation from './DomainReassociation.vue';

const get = vi.fn();
const post = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { get: (...args: unknown[]) => get(...args) },
    useForm: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            errors: {},
            processing: false,
            post: (...args: unknown[]) => post(...args),
        }),
}));

const SOURCES = [
    {
        id: 1,
        ulid: 'dom-leitura',
        name: 'Leitura',
        subject: 'Português',
        last_version_number: 2,
        note: 'versão 2 do perfil; fora do cálculo do período',
        status: 'removed' as const,
        element_count: 2,
        item_count: 5,
        has_scores: true,
        suggested_target_id: null,
    },
    {
        id: 2,
        ulid: 'dom-escrita',
        name: 'Escrita',
        subject: 'Português',
        last_version_number: 2,
        note: null,
        status: 'removed' as const,
        element_count: 1,
        item_count: 1,
        has_scores: false,
        suggested_target_id: 11,
    },
];
const TARGETS = [
    { id: 10, ulid: 'fr-compreensao', name: 'Compreensão', status: 'new' as const },
    { id: 11, ulid: 'fr-escrita', name: 'Escrita', status: 'unchanged' as const },
];

function previewOf() {
    return {
        periods: ['1.º Período'],
        rows: [
            {
                name: 'Eva Salgado',
                class_number: 1,
                changed: true,
                cells: [{ period_label: '1.º Período', state: 'refreshed' as const, before: null, after: '70.0', before_text: '—', after_text: '70%', changed: true }],
            },
            {
                name: 'Carolina Nunes',
                class_number: 2,
                changed: false,
                cells: [{ period_label: '1.º Período', state: 'kept' as const, before: '65', after: '65', before_text: '65%', after_text: '65%', changed: false }],
            },
        ],
        affected_enrollment_count: 1,
        recalculated_result_count: 1,
        kept_result_count: 1,
        mapped_count: 2,
        kept_outside_count: 0,
    };
}

function mountWith(props: Record<string, unknown> = {}) {
    return mount(DomainReassociation, {
        props: {
            schoolClass: { ulid: 'cls-1', label: '7.º A', subject: 'Português' },
            profileName: 'Francês 7',
            profileVersionNumber: 1,
            state: { sources: SOURCES, targets: TARGETS, has_profile: true },
            preview: null,
            ...props,
        },
    });
}

beforeEach(() => {
    get.mockClear();
    post.mockClear();
});

describe('classes/DomainReassociation', () => {
    it('lista os domínios removidos com contagens e sugere o homónimo, sem decidir pelo professor', () => {
        const wrapper = mountWith();
        const rows = wrapper.findAll('[data-testid="sources-table"] tbody tr');

        expect(rows).toHaveLength(2);
        expect(rows[0].text()).toContain('Leitura');
        expect(rows[0].text()).toContain('removido');
        expect(rows[0].text()).toContain('2 elementos · 5 perguntas');
        expect(rows[0].text()).toContain('com pontuações lançadas');
        expect((wrapper.get('#target-dom-leitura').element as HTMLSelectElement).value).toBe('');
        expect((wrapper.get('#target-dom-escrita').element as HTMLSelectElement).value).toBe('fr-escrita');
        expect(wrapper.get('#target-dom-escrita').text()).toContain('Manter fora do cálculo');
        expect(wrapper.get('#target-dom-escrita').text()).toContain('Compreensão (novo)');
        expect(wrapper.get('#target-dom-escrita').text()).toContain('Escrita (inalterado)');
    });

    it('pede o impacto com o que está escolhido e só deixa confirmar o impacto que corresponde à escolha', async () => {
        const wrapper = mountWith();
        await wrapper.get('#target-dom-leitura').setValue('fr-compreensao');
        await wrapper.get('[data-testid="show-impact"]').trigger('click');

        expect(get).toHaveBeenCalledWith(
            '/classes/cls-1/domain-reassociation',
            { map: { 'dom-leitura': 'fr-compreensao', 'dom-escrita': 'fr-escrita' } },
            expect.objectContaining({ preserveScroll: true }),
        );

        const shown = mountWith({ preview: previewOf(), chosen: { 'dom-leitura': 'fr-compreensao', 'dom-escrita': 'fr-escrita' } });
        const text = shown.get('[data-testid="impact"]').text().replace(/\s+/g, ' ');
        expect(text).toContain('1 aluno com a proposta alterada');
        expect(text).toContain('1 decisão mantida');
        expect(text).toContain('mantida');
        expect(text).toContain('As decisões confirmadas ou publicadas e os momentos guardados não mudam');
        expect(shown.find('button[type="submit"]').exists()).toBe(true);

        // Uma escolha mudada depois de ver o impacto invalida-o.
        await shown.get('#target-dom-leitura').setValue('');
        expect(shown.find('[data-testid="impact"]').exists()).toBe(false);
        expect(shown.get('[data-testid="impact-stale"]').text()).toContain('Ver impacto');
    });

    it('envia o mapeamento e o motivo ao confirmar', async () => {
        const wrapper = mountWith({ preview: previewOf(), chosen: { 'dom-leitura': null, 'dom-escrita': 'fr-escrita' } });

        await wrapper.get('input[type="text"]').setValue('Perfil de Francês.');
        await wrapper.get('form').trigger('submit');

        expect(post).toHaveBeenCalledWith('/classes/cls-1/domain-reassociation');
    });

    it('diz quando já não há nada a associar', () => {
        const wrapper = mountWith({ state: { sources: [], targets: TARGETS, has_profile: true } });

        expect(wrapper.get('[data-testid="nothing-to-do"]').text()).toContain('já estão associados');
        expect(wrapper.find('[data-testid="show-impact"]').exists()).toBe(false);
    });
});
