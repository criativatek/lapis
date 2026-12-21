import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { InovarColumnRow, InovarExportPreparation } from '@/types';
import InovarExport from './InovarExport.vue';

const routerPost = vi.hoisted(() => vi.fn());
const formTransform = vi.hoisted(() => vi.fn());
const formPost = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { post: routerPost },
    useForm: (fields: Record<string, unknown>) => {
        const form = reactive({
            ...fields,
            errors: {},
            processing: false,
            post: formPost,
            transform: (callback: (data: Record<string, unknown>) => unknown) => {
                formTransform(callback({ ...fields, ...form }));

                return form;
            },
        });

        return form;
    },
    usePage: () => ({ props: { errors: {} } }),
}));

/**
 * As colunas da grelha que o nome não resolve: o professor associa-as a um
 * domínio ou manda deixá-las, e a exportação espera. A coluna do nível sugerida
 * pelo cabeçalho NÃO vem escolhida.
 */

function column(overrides: Partial<InovarColumnRow> & Pick<InovarColumnRow, 'inovar_column' | 'inovar_header'>): InovarColumnRow {
    return { lapis_domain: null, lapis_domain_id: null, mapped: false, ignored: false, needs_mapping: false, mapped_by_teacher: false, issues: [], ...overrides };
}

function preparation(overrides: Partial<InovarExportPreparation> = {}): InovarExportPreparation {
    return {
        students: [],
        domains: [
            column({ inovar_column: 'D', inovar_header: 'Leitura', lapis_domain: 'Leitura', lapis_domain_id: 1, mapped: true }),
            column({
                inovar_column: 'E',
                inovar_header: 'Cidadania',
                needs_mapping: true,
                issues: ['A coluna «Cidadania» (E) não corresponde a nenhum domínio do perfil desta turma.'],
            }),
        ],
        profile_domains: [
            { id: 1, name: 'Leitura' },
            { id: 2, name: 'Escrita' },
        ],
        summary: {
            matched_students: 0,
            unmatched_students: 0,
            students_needing_teacher: 0,
            mapped_domains: 1,
            unmapped_domains: 1,
            ready_cells: 0,
            warnings: [],
            blocking_errors: ['A coluna «Cidadania» (E) não corresponde a nenhum domínio do perfil desta turma. Associe-a a um domínio ou escolha «Não preencher esta coluna» antes de exportar.'],
        },
        candidates: [],
        source: { label: 'Pauta', reference_label: null },
        level: {
            candidates: [{ column: 'I', header: 'Nível', samples: ['3'] }],
            default_include: true,
            suggested_column: 'I',
            unavailable_reason: null,
        },
        moment: 'final',
        moment_label: '1.º Semestre',
        effective_at: '2026-12-15',
        ...overrides,
    };
}

function mountPage(prep: InovarExportPreparation | null, extra: Record<string, unknown> = {}, period: Record<string, unknown> = {}) {
    return mount(InovarExport, {
        props: {
            schoolClass: { ulid: 'c1', label: '7.º A', subject: 'Português' },
            period: { ulid: 'p1', label: '1.º Semestre', kind_label: 'Semestre', ends_on: '2027-01-29', ...period },
            token: 'tok',
            preparation: prep,
            ...extra,
        },
    });
}

describe('InovarExport — colunas por associar', () => {
    beforeEach(() => {
        routerPost.mockClear();
        formTransform.mockClear();
    });

    it('oferece, para cada coluna por reconhecer, os domínios do perfil e «Não preencher esta coluna»', () => {
        const wrapper = mountPage(preparation());
        const select = wrapper.get('[data-testid="column-choice-E"]');

        expect(wrapper.get('[data-testid="column-mapping"]').text()).toContain('Coluna E — «Cidadania»');
        expect(select.text()).toContain('Leitura');
        expect(select.text()).toContain('Escrita');
        expect(select.text()).toContain('Não preencher esta coluna');
        // A coluna que o nome já resolveu não pede nada.
        expect(wrapper.find('[data-testid="column-choice-D"]').exists()).toBe(false);
    });

    it('bloqueia a exportação enquanto houver colunas por associar', () => {
        const wrapper = mountPage(preparation());
        const button = wrapper.findAll('button').find((candidate) => candidate.text().includes('Exportar'));

        expect(button?.attributes('disabled')).toBeDefined();
    });

    it('envia a escolha do professor ao servidor para revalidação', async () => {
        const wrapper = mountPage(preparation());

        await wrapper.get('[data-testid="column-choice-E"]').setValue('2');
        await wrapper.get('[data-testid="apply-column-mappings"]').trigger('click');

        expect(routerPost).toHaveBeenCalledTimes(1);
        expect(routerPost.mock.calls[0][0]).toBe('/classes/c1/pauta-avaliacao/inovar/p1/tok/correspondencias');
        expect(routerPost.mock.calls[0][1]).toMatchObject({ column_mappings: { E: '2' } });
    });

    it('«Não preencher» viaja como «ignore» e uma coluna sem escolha não viaja', async () => {
        const wrapper = mountPage(preparation());

        await wrapper.get('[data-testid="apply-column-mappings"]').trigger('click');
        expect(routerPost.mock.calls[0][1].column_mappings).toEqual({});

        await wrapper.get('[data-testid="column-choice-E"]').setValue('ignore');
        await wrapper.get('[data-testid="apply-column-mappings"]').trigger('click');
        expect(routerPost.mock.calls[1][1].column_mappings).toEqual({ E: 'ignore' });
    });

    it('mostra a decisão já tomada e deixa de bloquear quando não resta nenhuma por associar', () => {
        const wrapper = mountPage(
            preparation({
                domains: [
                    column({ inovar_column: 'E', inovar_header: 'Cidadania', ignored: true }),
                ],
                summary: { ...preparation().summary, unmapped_domains: 0, blocking_errors: [] },
            }),
        );

        expect((wrapper.get('[data-testid="column-choice-E"]').element as HTMLSelectElement).value).toBe('ignore');
        const button = wrapper.findAll('button').find((candidate) => candidate.text().includes('Exportar'));
        // Continua preso à coluna do nível, que ainda não foi escolhida.
        expect(button?.attributes('disabled')).toBeDefined();
    });
});

describe('InovarExport — coluna do nível sugerida', () => {
    it('sugere a coluna pelo cabeçalho mas não a deixa escolhida', () => {
        const wrapper = mountPage(preparation({ domains: [], summary: { ...preparation().summary, blocking_errors: [], unmapped_domains: 0 } }));

        expect(wrapper.get('[data-testid="suggested-level-column"]').text()).toContain('confirme');
        const radio = wrapper.get('input[type="radio"]');
        expect((radio.element as HTMLInputElement).checked).toBe(false);
        expect(wrapper.text()).toContain('Escolha uma coluna para poder incluir o nível.');
    });
});

describe('InovarExport — momento, arquivo e datas', () => {
    beforeEach(() => {
        formPost.mockClear();
    });

    async function submitUpload(wrapper: ReturnType<typeof mountPage>) {
        const input = wrapper.get('input[type="file"]');
        const file = new File(['x'], 'grelha.xls');

        Object.defineProperty(input.element, 'files', { value: [file], configurable: true });
        await input.trigger('change');
        const read = wrapper.findAll('button').find((candidate) => candidate.text().includes('Ler a grelha'));
        await read?.trigger('click');
    }

    it('o carregamento da grelha leva o momento intercalar no URL', async () => {
        const wrapper = mountPage(null, { token: null }, { moment: 'interim' });

        await submitUpload(wrapper);

        expect(formPost).toHaveBeenCalledTimes(1);
        expect(formPost.mock.calls[0][0]).toBe('/classes/c1/pauta-avaliacao/inovar/p1?momento=interim');
    });

    it('o carregamento sem momento intercalar continua sem parâmetro', async () => {
        const wrapper = mountPage(null, { token: null }, { moment: 'final' });

        await submitUpload(wrapper);

        expect(formPost.mock.calls[0][0]).toBe('/classes/c1/pauta-avaliacao/inovar/p1');
    });

    it('numa turma arquivada diz que está arquivada e não «observador»', () => {
        const wrapper = mountPage(preparation(), { canConsolidate: false, classArchived: true });
        const notice = wrapper.get('[data-testid="observer-cannot-confirm"]').text();

        expect(notice).toContain('Esta turma está arquivada');
        expect(notice).toContain('reative a turma');
        expect(notice).not.toContain('observador');
    });

    it('um observador continua a ler a mensagem de observador', () => {
        const wrapper = mountPage(preparation(), { canConsolidate: false, classArchived: false });

        expect(wrapper.get('[data-testid="observer-cannot-confirm"]').text()).toContain('Como observador');
    });

    it('mostra a data de fim do período em dd/mm/aaaa', () => {
        const wrapper = mountPage(preparation());

        expect(wrapper.text()).toContain('(29/01/2027)');
        expect(wrapper.text()).not.toContain('2027-01-29');
    });
});
