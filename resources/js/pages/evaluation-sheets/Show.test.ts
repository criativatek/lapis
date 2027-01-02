import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, reactive } from 'vue';
import type { EvaluationSheet, EvaluationSheetDecisionScale, EvaluationSheetReadiness } from '@/types';
import Show from './Show.vue';

const routerPost = vi.fn();
const formPost = vi.hoisted(() => vi.fn());
const formTransform = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { get: vi.fn(), post: (...args: unknown[]) => routerPost(...args) },
    useForm: (fields: Record<string, unknown>) => {
        const form = reactive({
            ...fields,
            errors: {},
            processing: false,
            post: (...args: unknown[]) => formPost(...args),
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
 * Pautas de Avaliação (Fatia 2) — UMA ÚNICA VISTA, nunca três.
 *
 * Estes testes cobrem a regra central: os toggles de apresentação só
 * escondem colunas, nunca tocam nas props recebidas — e a coluna de nível
 * atribuído mostra "—" quando não há classificação, sem inventar um valor.
 */
function baseSheet(): EvaluationSheet {
    return {
        class_id: 1,
        academic_period_id: 1,
        scope: 'period',
        domains: [
            { domain_id: 1, name: 'Oralidade', sequence: 0, weight_percent: '25.0000', color: '#DCEAFB' },
            { domain_id: 2, name: 'Leitura', sequence: 1, weight_percent: '25.0000', color: '#E1F0E1' },
        ],
        students: [
            {
                enrollment_id: 10,
                class_number: 1,
                name: 'Carolina Nunes',
                overall: {
                    normalized_value: '91.000000',
                    scale_value: '5.000',
                    scale_level_id: 5,
                    scale_level_code: '5',
                    scale_level_label: 'Muito Bom',
                    result_state: 'ok',
                    has_coverage_warning: false,
                },
                domains: [
                    {
                        domain_id: 1,
                        name: 'Oralidade',
                        sequence: 0,
                        normalized_value: '90.000000',
                        weight_percent_applied: '25.0000',
                        scale_level_id: 5,
                        scale_level_code: '5',
                        scale_level_label: 'Muito Bom',
                        has_coverage_warning: false,
                        coverage: { absences: [], no_elements: false, excluded_domain_ids: [] },
                    },
                    {
                        domain_id: 2,
                        name: 'Leitura',
                        sequence: 1,
                        normalized_value: '93.125000',
                        weight_percent_applied: '25.0000',
                        scale_level_id: 5,
                        scale_level_code: '5',
                        scale_level_label: 'Muito Bom',
                        has_coverage_warning: false,
                        coverage: { absences: [], no_elements: false, excluded_domain_ids: [] },
                    },
                ],
                classification: {
                    status: 'confirmed',
                    proposed_value: '91.000',
                    proposed_scale_level_id: 5,
                    proposed_scale_level_code: '5',
                    proposed_scale_level_label: 'Muito Bom',
                    final_value: '4.000',
                    final_scale_level_id: 4,
                    final_scale_level_code: '4',
                    final_scale_level_label: 'Bom',
                    override_reason: null,
                },
                coverage: { absences: [], no_elements: false, excluded_domain_ids: [] },
            },
            {
                enrollment_id: 11,
                class_number: 2,
                name: 'Diogo Ferreira',
                overall: {
                    normalized_value: null,
                    scale_value: null,
                    scale_level_id: null,
                    scale_level_code: null,
                    scale_level_label: null,
                    result_state: 'no_value',
                    has_coverage_warning: true,
                },
                domains: [],
                classification: null,
                coverage: { absences: [], no_elements: true, excluded_domain_ids: [] },
            },
        ],
    };
}

/** A escala em que a decisão é tomada — «Escala 1 a 5», como o perfil-sistema. */
function baseDecision(): EvaluationSheetDecisionScale {
    return {
        label: 'Nível atribuído',
        classifies_by_level: true,
        levels: [
            { id: 1, code: '1', label: 'Muito Insuficiente' },
            { id: 2, code: '2', label: 'Insuficiente' },
            { id: 3, code: '3', label: 'Suficiente' },
            { id: 4, code: '4', label: 'Bom' },
            { id: 5, code: '5', label: 'Muito Bom' },
        ],
        min_value: '1',
        max_value: '5',
    };
}

function baseProps() {
    return {
        schoolClass: {
            ulid: 'class-1',
            label: '7.º A',
            subject: 'Português',
            academic_year: '2026/2027',
            has_profile: true,
            scale_name: null as string | null,
            profile_edit_url: null as string | null,
        },
        // Os dois momentos estruturais de uma unidade temporal, na ordem em que
        // se vivem — o intercalar imediatamente ANTES do respetivo final.
        periods: [
            {
                ulid: 'period-1',
                moment: 'interim' as const,
                label: 'Intercalar 1.º Semestre',
                kind_label: 'Semestre',
                moment_label: 'Momento intercalar do 1.º Semestre',
                selected: false,
            },
            {
                ulid: 'period-1',
                moment: 'final' as const,
                label: '1.º Semestre',
                kind_label: 'Semestre',
                moment_label: 'Semestre — 1.º Semestre',
                selected: true,
            },
        ],
        moment: 'final' as const,
        sheet: baseSheet(),
        decision: baseDecision(),
        // A escala por ordem: é dela que sai a COR de cada apreciação, pela
        // posição do nível e nunca pelo número que ele tem (§24).
        scaleBands: [
            { code: '1', label: 'Muito Insuficiente', sequence: 1, is_negative: true },
            { code: '2', label: 'Insuficiente', sequence: 2, is_negative: true },
            { code: '3', label: 'Suficiente', sequence: 3, is_negative: false },
            { code: '4', label: 'Bom', sequence: 4, is_negative: false },
            { code: '5', label: 'Muito Bom', sequence: 5, is_negative: false },
        ],
    };
}

/** A mesma pauta, com o que os alunos disseram de si próprios. */
function selfAssessedProps() {
    const props = decidableProps();
    const sheet = props.sheet;

    sheet.students[0].self_assessment = { code: '3', label: 'Suficiente', sequence: 3, is_negative: false };
    sheet.students[0].domains[0].self_assessment = { code: '2', label: 'Insuficiente', sequence: 2, is_negative: true };
    // Diogo não respondeu — ausência, nunca zero.

    return props;
}

/**
 * A mesma pauta, agora endereçável: o servidor disse onde cada decisão se
 * escreve e se ainda pode ser escrita. É isso — e só isso — que liga as ações.
 */
function decidableProps() {
    const props = baseProps();
    const sheet = props.sheet;

    sheet.students[0].enrollment_ulid = 'enrollment-carolina';
    sheet.students[0].can_decide = true;
    sheet.students[0].can_use_proposal = false;
    sheet.students[1].enrollment_ulid = 'enrollment-diogo';
    sheet.students[1].can_decide = true;
    sheet.students[1].can_use_proposal = false;

    return props;
}

describe('evaluation-sheets/Show — a legenda das cores (D6)', () => {
    it('diz o que o ecrã mostra: o negativo é neutro, nunca vermelho', () => {
        const wrapper = mount(Show, { props: baseProps() });
        const legend = wrapper.get('p.pauta-screen-only').text().replace(/\s+/g, ' ');

        expect(legend).toContain('um nível negativo fica em cinzento neutro');
        expect(legend).not.toContain('vermelho');
    });
});

describe('evaluation-sheets/Show — a única vista', () => {
    it('renders every domain name from the payload', () => {
        const wrapper = mount(Show, { props: baseProps() });

        expect(wrapper.text()).toContain('Oralidade');
        expect(wrapper.text()).toContain('Leitura');
    });

    it('shows "—" for the assigned level when the student has no classification', () => {
        const wrapper = mount(Show, { props: baseProps() });
        const rows = wrapper.findAll('tbody tr');
        const diogoRow = rows.find((row) => row.text().includes('Diogo Ferreira'));

        expect(diogoRow).toBeDefined();
        expect(diogoRow!.text()).toContain('—');
    });

    it('shows the decided level in bold and never the proposal once a decision exists', () => {
        const wrapper = mount(Show, { props: baseProps() });

        // Carolina's final decision (code "4") is what shows, not the proposal
        // (code "5") — a decision is never overwritten by the proposal.
        const rows = wrapper.findAll('tbody tr');
        const carolinaRow = rows.find((row) => row.text().includes('Carolina Nunes'));

        expect(carolinaRow).toBeDefined();
        expect(carolinaRow!.find('.font-bold').text()).toBe('4');
    });

    it('names the level by its code and never by the qualitative mention', () => {
        const wrapper = mount(Show, { props: baseProps() });

        const carolinaRow = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'));

        // COM OS QUANTITATIVOS À VISTA, numa pauta o nível é o número. A menção
        // não aparece em célula nenhuma da linha — nem no global, nem nos
        // domínios, nem na decisão. (Desligando-os, a regra inverte-se: ver
        // «quantitativos desligados» mais abaixo.)
        expect(carolinaRow!.text()).not.toContain('Muito Bom');

        // Mas não se perde: a frase inteira acompanha a célula, e diz também DE
        // QUEM é o juízo — negrito e itálico não são informação para quem não
        // os vê (§8, §14).
        const assigned = carolinaRow!.find('.font-bold');

        expect(assigned.attributes('title')).toBe('Decisão do professor: 4 — Bom.');
        expect(assigned.attributes('aria-label')).toBe('Decisão do professor: 4 — Bom.');
    });

    it('still reads a snapshot kept before the code existed, by falling back to its mention', () => {
        // Uma pauta guardada antes desta correção traz `scale_level_label` e
        // código nenhum. O histórico tem de continuar a dizer o que estava no
        // ecrã no dia em que foi guardado — não um travessão vazio.
        const props = baseProps();
        const student = props.sheet!.students[0];

        delete student.overall.scale_level_code;
        delete student.classification!.final_scale_level_code;
        delete student.classification!.proposed_scale_level_code;
        student.domains.forEach((domain) => {
            delete domain.scale_level_code;
        });

        const wrapper = mount(Show, { props });
        const carolinaRow = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'));

        expect(carolinaRow!.find('.font-bold').text()).toBe('Bom');
        expect(carolinaRow!.text()).toContain('Muito Bom');
    });

    it('hiding the quantitative toggle changes only what is rendered, never the props the component received', async () => {
        const props = baseProps();
        const wrapper = mount(Show, { props });

        const before = JSON.stringify(wrapper.props('sheet'));

        const quantitativeCheckbox = wrapper.findAll('input[type="checkbox"]')[0];
        await quantitativeCheckbox.setValue(false);

        const after = JSON.stringify(wrapper.props('sheet'));

        expect(after).toBe(before);
        // The percentage figure that only shows in quantitative mode is gone.
        expect(wrapper.text()).not.toContain('91,0%');
    });

    it('hiding domain detail collapses to the global column without touching the payload', async () => {
        const wrapper = mount(Show, { props: baseProps() });
        const before = JSON.stringify(wrapper.props('sheet'));

        const domainDetailCheckbox = wrapper.findAll('input[type="checkbox"]')[1];
        await domainDetailCheckbox.setValue(false);

        expect(JSON.stringify(wrapper.props('sheet'))).toBe(before);
        expect(wrapper.find('th').text()).not.toBe('Oralidade');
    });
});

/**
 * «Quant.» É UMA PERCENTAGEM EM TODA A LINHA — no global tal como em cada
 * domínio.
 *
 * A coluna mostrou durante algum tempo o VALOR NA ESCALA no global: um «3.000»
 * ou «4.000» em coluna com «47,5%», «62,0%» e «70,0%». Um cabeçalho, duas
 * unidades — e o único número que resume a linha era o que não se podia
 * comparar com nenhum dos outros. Pior: numa escala de bandas, esse valor é o
 * número do nível, que a coluna «Apreciação» ao lado já dizia melhor.
 *
 * São TRÊS COISAS DIFERENTES e cada uma tem a sua coluna: a percentagem global
 * calculada («Quant.»), a proposta qualitativa («Apreciação») e o nível
 * atribuído pelo professor («Nível atribuído»).
 */
describe('evaluation-sheets/Show — o quantitativo global', () => {
    function globalQuantitativeCell(wrapper: ReturnType<typeof mount>, name: string) {
        const row = wrapper.findAll('tbody tr').find((candidate) => candidate.text().includes(name));

        // A coluna do global é a que abre com um traço de 2 px — o mesmo que a
        // separa dos domínios no cabeçalho.
        return row!.findAll('td').find((cell) => cell.classes().includes('tabular-nums') && cell.classes().includes('border-l-2'));
    }

    it('mostra a percentagem global calculada, e nunca o valor na escala', () => {
        const wrapper = mount(Show, { props: baseProps() });
        const cell = globalQuantitativeCell(wrapper, 'Carolina Nunes');

        // 91% é o resultado global; «5.000» é o nível 5 da escala, e não uma
        // quantidade que se possa comparar com os 90,0% e os 93,1% ao lado.
        expect(cell!.text()).toContain('91,0%');
        expect(cell!.text()).not.toContain('5.000');
    });

    it('a coluna «Quant.» nunca escreve um número de nível, seja ele qual for', () => {
        // A asserção genérica, e não só a do «5.000» deste fixture: «1.000» a
        // «5.000» são níveis da Escala 1 a 5, e nenhum deles é um quantitativo.
        // Uma percentagem termina sempre em «%» — um valor de escala nunca.
        const wrapper = mount(Show, { props: baseProps() });
        const cell = globalQuantitativeCell(wrapper, 'Carolina Nunes');
        const text = cell!.text().trim();

        expect(text).not.toMatch(/[0-9]\.[0-9]{3}/);
        expect(text.endsWith('%')).toBe(true);
    });

    it('um aluno sem resultado nenhum continua com um travessão, e nunca um zero', () => {
        // §13.3: vazio não é zero. Diogo não tem elementos avaliados.
        const wrapper = mount(Show, { props: baseProps() });
        const cell = globalQuantitativeCell(wrapper, 'Diogo Ferreira');

        expect(cell!.text()).toContain('—');
        expect(cell!.text()).not.toContain('0,0%');
    });

    it('com os quantitativos desligados a percentagem global desaparece, e fica a apreciação', async () => {
        const wrapper = mount(Show, { props: baseProps() });
        const quantitativeCheckbox = wrapper.findAll('input[type="checkbox"]')[0];

        await quantitativeCheckbox.setValue(false);

        expect(wrapper.text()).not.toContain('91,0%');
        // O que o professor pediu foi uma pauta sem números — não uma pauta
        // sem apreciação. A menção global continua lá.
        expect(wrapper.text()).toContain('Muito Bom');
    });

    it('uma fotografia guardada lê a percentagem que guardou, e não uma recalculada', () => {
        // O histórico usa este mesmo componente, e por isso a mesma leitura.
        // Uma pauta guardada com 78% mostra 78%, mesmo que o nível guardado ao
        // lado seja outro — é o que estava no ecrã no dia em que foi tirada.
        const props = baseProps();
        const student = props.sheet!.students[0];

        student.overall.normalized_value = '78.000000';
        student.overall.scale_value = '4.000';

        const wrapper = mount(Show, { props });
        const cell = globalQuantitativeCell(wrapper, 'Carolina Nunes');

        expect(cell!.text()).toContain('78,0%');
        expect(cell!.text()).not.toContain('4.000');
    });

    it('numa escala de intervalo o valor na escala continua no ecrã — na apreciação', async () => {
        // O secundário classifica de 0 a 20: não há menção nenhuma a nomear, e
        // a proposta É o número. Ele sai da coluna «Quant.», que é uma
        // percentagem, mas não sai do ecrã.
        const props = baseProps();
        const student = props.sheet!.students[0];

        student.overall.scale_value = '16.400';
        student.overall.scale_level_id = null;
        student.overall.scale_level_code = null;
        student.overall.scale_level_label = null;

        const wrapper = mount(Show, { props });
        const row = wrapper.findAll('tbody tr').find((candidate) => candidate.text().includes('Carolina Nunes'));
        const cell = globalQuantitativeCell(wrapper, 'Carolina Nunes');

        expect(cell!.text()).toContain('91,0%');
        expect(cell!.text()).not.toContain('16.400');
        expect(row!.text()).toContain('16.400');
    });
});

/**
 * «Preparar fecho» — o botão abre uma LEITURA já recebida do servidor.
 *
 * Abrir e fechar o painel não pede nada ao servidor e não toca na pauta;
 * sem payload de preparação (sem pauta, sem alunos) o botão nem aparece.
 */
describe('evaluation-sheets/Show — preparar fecho', () => {
    function readiness(): EvaluationSheetReadiness {
        return {
            moment: { period_label: '1.º Semestre', kind_label: 'Semestre', is_closing: true },
            summary: { students_total: 2, students_with_notes: 1, students_ready: 1, attention_count: 2 },
            items: [
                { key: 'decisions', state: 'attention', label: '1 de 2 níveis atribuídos', detail: null, action: 'classifications' },
            ],
            students: [
                {
                    enrollment_ulid: 'enr-diogo',
                    class_number: 2,
                    name: 'Diogo Ferreira',
                    pending: [{ state: 'attention', label: 'Nível ainda não atribuído', action: 'classifications' }],
                },
            ],
        };
    }

    it('shows the button with the attention count, and only opens the panel on demand', async () => {
        const wrapper = mount(Show, { props: { ...baseProps(), readiness: readiness() } });

        const button = wrapper.findAll('button').find((candidate) => candidate.text().includes('Preparar fecho'));
        expect(button).toBeDefined();
        expect(button!.text()).toContain('2');
        expect(wrapper.text()).not.toContain('Preparação — Semestre: 1.º Semestre');

        await button!.trigger('click');

        expect(wrapper.text()).toContain('Preparação — Semestre: 1.º Semestre');
        expect(wrapper.text()).toContain('Nível ainda não atribuído');
    });

    it('conta situações a verificar por palavras, e não um número solto', () => {
        // «Preparar fecho [2]» PODIA SER QUALQUER COISA: um passo de um
        // assistente, um contador de pautas, um aviso. A palavra diz o que se
        // conta, e o texto acessível diz o que fazer com ele.
        const button = (count: number) => {
            const reading = readiness();
            reading.summary.attention_count = count;
            const wrapper = mount(Show, { props: { ...baseProps(), readiness: reading } });

            return wrapper.findAll('button').find((candidate) => candidate.text().includes('Preparar fecho'))!;
        };

        const many = button(2);
        expect(many.text()).toContain('2 situações a verificar');
        expect(many.text()).not.toContain('pontos');
        expect(many.attributes('aria-label')).toBe('Preparar fecho — 2 situações a verificar antes do fecho');
        expect(button(3).text()).toContain('3 situações a verificar');

        // O singular é singular.
        const single = button(1);
        expect(single.text()).toContain('1 situação a verificar');
        expect(single.text()).not.toContain('situações');
        expect(single.attributes('aria-label')).toBe('Preparar fecho — 1 situação a verificar antes do fecho');

        // E SEM PENDÊNCIAS NÃO SE ANUNCIA UM ZERO: anuncia-se o que o botão faz.
        const clean = button(0);
        expect(clean.text()).not.toContain('0');
        expect(clean.text()).not.toContain('a verificar');
        expect(clean.attributes('aria-label')).toBe('Preparar fecho — abrir a leitura de preparação desta pauta');
    });

    it('offers no button at all when there is nothing to prepare', () => {
        const wrapper = mount(Show, { props: { ...baseProps(), readiness: null } });

        expect(wrapper.findAll('button').some((candidate) => candidate.text().includes('Preparar fecho'))).toBe(false);
    });

    it('keeps the panel off the printed sheet', async () => {
        const wrapper = mount(Show, { props: { ...baseProps(), readiness: readiness() } });

        const button = wrapper.findAll('button').find((candidate) => candidate.text().includes('Preparar fecho'));
        await button!.trigger('click');

        const panel = wrapper.find('section[aria-label="Preparação do fecho do momento"]');
        expect(panel.exists()).toBe(true);
        expect(panel.classes()).toContain('print-hide');
    });
});

/**
 * Imprimir e exportar — a mesma pauta, duas regras OPOSTAS e deliberadas.
 *
 * O papel é WYSIWYG: sai o que está no ecrã, incluindo o que o professor
 * escolheu esconder. O CSV é um ficheiro de dados: leva sempre tudo, e por isso
 * o seu link nunca muda com os toggles — nem sequer chega a falar deles.
 */
describe('evaluation-sheets/Show — imprimir e exportar', () => {
    it('offers a CSV download whose address never changes with the toggles', async () => {
        const wrapper = mount(Show, { props: baseProps() });

        const link = wrapper.findAll('a').find((anchor) => anchor.text().includes('Exportar CSV'));
        expect(link).toBeDefined();

        const before = link!.attributes('href');
        expect(before).toBe('/classes/class-1/pauta-avaliacao/csv/period-1');

        // Desligar tudo o que se pode desligar não retira uma única coluna ao
        // ficheiro, porque o pedido é o mesmo pedido.
        for (const checkbox of wrapper.findAll('input[type="checkbox"]')) {
            await checkbox.setValue(false);
        }

        const after = wrapper.findAll('a').find((anchor) => anchor.text().includes('Exportar CSV'));
        expect(after!.attributes('href')).toBe(before);
    });

    it('offers the conventional CSV as a discreet alternative with ?formato=convencional', () => {
        const wrapper = mount(Show, { props: baseProps() });

        const primary = wrapper.findAll('a').find((anchor) => anchor.text().includes('Excel em português'));
        expect(primary!.attributes('href')).toBe('/classes/class-1/pauta-avaliacao/csv/period-1');

        const alt = wrapper.findAll('a').find((anchor) => anchor.text().includes('CSV convencional'));
        expect(alt).toBeDefined();
        expect(alt!.attributes('href')).toBe('/classes/class-1/pauta-avaliacao/csv/period-1?formato=convencional');
    });

    it('links to the grid for printing of the period being seen, keeping the moment, and leaves «Imprimir» as it was', () => {
        const wrapper = mount(Show, { props: baseProps() });

        const link = wrapper.findAll('a').find((anchor) => anchor.text().includes('Grelha para imprimir'));
        expect(link).toBeDefined();
        expect(link!.attributes('href')).toBe('/classes/class-1/pauta-avaliacao/impressao/period-1');
        // A link to another page, not a control of this one: it never touches the toggles.
        expect(link!.element.closest('.pauta-print')).toBeNull();

        // The page's own print is still the screen.
        const printButton = wrapper.findAll('button').find((button) => button.text() === 'Imprimir');
        expect(printButton).toBeDefined();
    });

    it('links «Preparar reunião» to the meeting package of the period and the moment on screen, as a plain download link', () => {
        const wrapper = mount(Show, { props: baseProps() });

        const link = wrapper.findAll('a').find((anchor) => anchor.text().includes('Preparar reunião'));
        expect(link).toBeDefined();
        // O momento final é o por omissão: um endereço limpo, como o da grelha para imprimir.
        expect(link!.attributes('href')).toBe('/classes/class-1/pauta-avaliacao/pacote-reuniao/period-1');
        // Um ficheiro e não uma visita Inertia, e explica o que leva.
        expect(link!.attributes('title')).toContain('ZIP');
        expect(link!.attributes('title')).toContain('Quadro Síntese');
        expect(link!.attributes('title')).toContain('Excel');
        expect(link!.attributes('title')).toContain('períodos anteriores');
        // Não sai no papel.
        expect(link!.element.closest('.print-hide')).not.toBeNull();
    });

    it('keeps the intermediate moment in the meeting package link', () => {
        const props = baseProps();
        props.periods = props.periods.map((period) => ({ ...period, selected: period.moment === 'interim' }));
        const wrapper = mount(Show, { props });

        const link = wrapper.findAll('a').find((anchor) => anchor.text().includes('Preparar reunião'));
        expect(link).toBeDefined();
        expect(link!.attributes('href')).toBe('/classes/class-1/pauta-avaliacao/pacote-reuniao/period-1?momento=interim');
    });

    it('prints from this very screen, and keeps the controls off the paper', () => {
        const wrapper = mount(Show, { props: baseProps() });

        const printButton = wrapper.findAll('button').find((button) => button.text().includes('Imprimir'));
        expect(printButton).toBeDefined();

        // Tudo o que é interativo está marcado para não sair impresso.
        const controls = wrapper.findAll('.print-hide');
        expect(controls.length).toBeGreaterThanOrEqual(3);

        // O botão de imprimir é ele próprio um controlo, e por isso está dentro
        // de um bloco que não vai ao papel.
        expect(printButton!.element.closest('.print-hide')).not.toBeNull();

        // E a grelha NÃO está: é precisamente o que se imprime.
        expect(wrapper.find('table').element.closest('.print-hide')).toBeNull();
        expect(wrapper.find('table').element.closest('.pauta-print')).not.toBeNull();
    });

    it('puts the grid inside the shared print hook, landscape and compact', () => {
        const wrapper = mount(Show, { props: baseProps() });

        const sheet = wrapper.find('table').element.closest('.document-print');

        expect(sheet).not.toBeNull();
        expect(sheet!.getAttribute('data-orientation')).toBe('landscape');
        expect(sheet!.getAttribute('data-compact')).toBe('true');
        expect(sheet!.classList.contains('pauta-print')).toBe(true);
    });

    it('the printed header names the class, the subject and the period in its own terminology', () => {
        const wrapper = mount(Show, { props: baseProps() });

        const header = wrapper.find('.pauta-print .print\\:block');
        expect(header.exists()).toBe(true);
        expect(header.text()).toContain('7.º A');
        expect(header.text()).toContain('Português');
        // «Semestre», vindo do período — nunca uma palavra fixa no código.
        expect(header.text()).toContain('Semestre');
        expect(header.text()).toContain('1.º Semestre');
        expect(header.text()).toContain('Impresso em');
    });
});

/**
 * A DECISÃO, A PARTIR DA PRÓPRIA PAUTA.
 *
 * A pauta é onde a informação toda já está: é onde o professor atribui. O que
 * estes testes fixam é a separação que não pode cair — a PROPOSTA continua a ser
 * proposta, a DECISÃO é do professor, e o ecrã nunca escreve nada por sua conta:
 * envia para o caminho canónico e espera.
 */
describe('evaluation-sheets/Show — atribuir e alterar', () => {
    // O painel é um portal: vive no `body`, fora da árvore do wrapper. Sem
    // limpar, o diálogo de um teste continuaria a responder às perguntas do
    // seguinte — e um `select` do teste anterior daria a resposta errada.
    beforeEach(() => {
        routerPost.mockReset();
        document.body.innerHTML = '';
    });

    it('offers «Atribuir» where nothing was decided and «Alterar» where something was', () => {
        const wrapper = mount(Show, { props: decidableProps() });
        const rows = wrapper.findAll('tbody tr');

        const diogo = rows.find((row) => row.text().includes('Diogo Ferreira'))!;
        const atribuir = diogo.findAll('button').find((button) => button.text() === 'Atribuir');
        expect(atribuir).toBeDefined();
        expect(atribuir!.attributes('aria-label')).toBe('Atribuir classificação a Diogo Ferreira');

        // Carolina já tem 4 decidido: o próprio valor é a ação de alterar, e o
        // nome da ação diz de quem é e o que lá está.
        const carolina = rows.find((row) => row.text().includes('Carolina Nunes'))!;
        const alterar = carolina.findAll('button').find((button) => button.attributes('aria-label')?.startsWith('Alterar'));
        expect(alterar).toBeDefined();
        expect(alterar!.attributes('aria-label')).toBe('Alterar a classificação de Carolina Nunes — atualmente 4');
        expect(alterar!.text()).toBe('4');
    });

    it('offers no action at all on a sheet the server did not address', () => {
        // Sem `enrollment_ulid`/`can_decide` não há para onde escrever — que é
        // exatamente o caso de uma pauta guardada.
        const wrapper = mount(Show, { props: baseProps() });

        expect(wrapper.findAll('button').filter((button) => button.text() === 'Atribuir')).toHaveLength(0);
        expect(
            wrapper.findAll('button').filter((button) => button.attributes('aria-label')?.startsWith('Alterar')),
        ).toHaveLength(0);
    });

    it('writes the decision through the canonical classifications endpoint, and nowhere else', async () => {
        const wrapper = mount(Show, { props: decidableProps() });
        const rows = wrapper.findAll('tbody tr');
        const diogo = rows.find((row) => row.text().includes('Diogo Ferreira'))!;

        await diogo.findAll('button').find((button) => button.text() === 'Atribuir')!.trigger('click');

        // O painel abriu com a proposta à vista e nada preenchido: uma proposta
        // pré-selecionada seria o sistema a decidir por omissão.
        const select = document.querySelector('select') as HTMLSelectElement | null;
        expect(select).not.toBeNull();

        select!.value = '3';
        select!.dispatchEvent(new Event('change'));
        await wrapper.vm.$nextTick();

        const save = [...document.querySelectorAll('button')].find((button) => button.textContent?.includes('Guardar decisão'));
        expect(save).toBeDefined();
        save!.click();
        await wrapper.vm.$nextTick();

        expect(routerPost).toHaveBeenCalledTimes(1);
        expect(routerPost.mock.calls[0][0]).toBe('/classes/class-1/classifications/period-1/enrollment-diogo/decide');
        expect(routerPost.mock.calls[0][1]).toEqual({ final_scale_level_id: 3, final_value: null });
    });

    it('opens the panel on the decision that stands, never on the proposal', async () => {
        const wrapper = mount(Show, { props: decidableProps() });
        const rows = wrapper.findAll('tbody tr');
        const carolina = rows.find((row) => row.text().includes('Carolina Nunes'))!;

        await carolina
            .findAll('button')
            .find((button) => button.attributes('aria-label')?.startsWith('Alterar'))!
            .trigger('click');

        // Carolina foi decidida em 4 e a proposta era 5. O seletor abre em 4.
        const select = document.querySelector('select') as HTMLSelectElement | null;
        expect(select).not.toBeNull();
        expect(select!.value).toBe('4');

        const panel = document.querySelector('[role="dialog"]');
        expect(panel).not.toBeNull();
        expect(panel!.textContent).toContain('Proposta do Lapispro');
        // A proposta continua a dizer-se pelo código, com a menção à ilharga.
        expect(panel!.textContent).toContain('5 — Muito Bom');
    });
});

/**
 * A AUTOAVALIAÇÃO NA PAUTA.
 *
 * Aparece porque é com ela ao lado que a decisão se toma; esconde-se porque a
 * pauta continua a ser do professor; e não existe de todo onde ninguém se
 * pronunciou, porque uma coluna vazia não informa ninguém.
 */
describe('evaluation-sheets/Show — autoavaliação', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
    });

    it('shows the self-assessment by default when there is one', () => {
        const wrapper = mount(Show, { props: selfAssessedProps() });

        const headers = wrapper.findAll('thead th').map((header) => header.text());
        expect(headers.some((header) => header.replace(/\s/g, '').includes('Autoavaliação'))).toBe(true);

        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;
        // A síntese é curta: o código do juízo global, com a menção no título.
        const cell = carolina
            .findAll('span')
            .find((span) => span.attributes('title') === 'Autoavaliação do aluno: 3 — Suficiente');
        expect(cell).toBeDefined();
        expect(cell!.text()).toBe('3');

        // E o que ela disse sobre um domínio, em expoente, dentro do domínio.
        const perDomain = carolina
            .findAll('sup')
            .find((sup) => sup.attributes('title')?.startsWith('Autoavaliação do aluno — Oralidade'));
        expect(perDomain).toBeDefined();
        expect(perDomain!.text()).toBe('A2');
    });

    it('has neither column nor toggle where nobody self-assessed', () => {
        const wrapper = mount(Show, { props: decidableProps() });

        const headers = wrapper.findAll('thead th').map((header) => header.text().replace(/\s/g, ''));
        expect(headers.some((header) => header.includes('Autoavaliação'))).toBe(false);

        const labels = wrapper.findAll('label').map((label) => label.text());
        expect(labels.some((label) => label.includes('Autoavaliação'))).toBe(false);
    });

    it('hides the column on request, without touching a single value', async () => {
        const props = selfAssessedProps();
        const before = JSON.stringify(props.sheet);
        const wrapper = mount(Show, { props });

        const toggle = wrapper
            .findAll('label')
            .find((label) => label.text().includes('Autoavaliação'))!
            .find('input');

        await toggle.setValue(false);

        const headers = wrapper.findAll('thead th').map((header) => header.text().replace(/\s/g, ''));
        expect(headers.some((header) => header.includes('Autoavaliação'))).toBe(false);

        // ESCONDER É ESCONDER. O payload recebido do servidor fica intacto — o
        // toggle não recalcula nada e nem sequer chega ao servidor.
        expect(JSON.stringify(props.sheet)).toBe(before);
    });

    it('puts what the student said inside the decision panel, labelled as theirs', async () => {
        const wrapper = mount(Show, { props: selfAssessedProps() });
        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;

        await carolina
            .findAll('button')
            .find((button) => button.attributes('aria-label')?.startsWith('Alterar'))!
            .trigger('click');

        const panel = document.querySelector('[role="dialog"]')!;
        expect(panel.textContent).toContain('Autoavaliação');
        // E dito como apoio, nunca como uma segunda nota.
        expect(panel.textContent).toContain('nunca determina a classificação');
    });
});

/**
 * A pauta com as duas moradas que uma decisão por domínio precisa: a do aluno e
 * a do domínio. Sem as duas não há ação a oferecer — e é isso que mantém uma
 * fotografia sem botões.
 */
function domainDecidableProps() {
    const props = decidableProps();

    props.sheet!.domains[0].domain_ulid = 'domain-oralidade';
    props.sheet!.domains[1].domain_ulid = 'domain-leitura';

    return props;
}

/**
 * O painel de um domínio, encontrado pelo que ele diz.
 *
 * Os diálogos são teleportados para o `body` e o jsdom é partilhado por todos
 * os testes deste ficheiro: `querySelector('[role="dialog"]')` devolveria o
 * primeiro que alguma vez foi aberto, não o que acabou de abrir.
 */
function openDomainPanel(): Element {
    const panels = Array.from(document.querySelectorAll('[role="dialog"]'));
    const panel = panels.reverse().find((candidate) => candidate.textContent?.includes('Quantitativo calculado'));

    if (panel === undefined) {
        throw new Error('O painel da apreciação por domínio não está aberto.');
    }

    return panel;
}

describe('evaluation-sheets/Show — a apreciação de cada domínio', () => {
    beforeEach(() => {
        routerPost.mockClear();
    });

    it('a apreciação de um domínio é o botão, e diz que é uma proposta', () => {
        const wrapper = mount(Show, { props: domainDecidableProps() });
        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;

        const cell = carolina
            .findAll('button')
            .find((button) => button.attributes('aria-label')?.includes('Oralidade'))!;

        expect(cell.text()).toBe('5');
        expect(cell.attributes('title')).toContain('Proposta do Lapispro');
        // O estilo não é informação para quem não o vê: a frase acompanha.
        expect(cell.attributes('aria-label')).toContain('Proposta do Lapispro');
    });

    it('uma proposta tacitamente aceite não se veste de pendência', () => {
        // ACEITAÇÃO TÁCITA (§2). Uma proposta por domínio que o professor não
        // alterou É a apreciação vigente. O itálico dizia-lhe «isto está por
        // decidir» — e multiplicava por trinta alunos × cinco domínios um
        // trabalho que não existe.
        const wrapper = mount(Show, { props: domainDecidableProps() });
        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;
        const cell = carolina
            .findAll('button')
            .find((button) => button.attributes('aria-label')?.includes('Oralidade'))!;

        expect(cell.classes()).not.toContain('italic');
        expect(cell.attributes('title')).toContain('vigente enquanto o professor não a alterar');
        expect(cell.attributes('title')).not.toContain('ainda não');

        // E não há marca de alteração onde ninguém alterou nada.
        expect(carolina.html()).not.toContain('>prof.</sup>');
    });

    it('o nível atribuído CONTINUA a mostrar a pendência que tem mesmo', () => {
        // A distinção é de natureza e não de grau: um domínio é uma leitura
        // qualitativa que acompanha o número; o nível atribuído é a decisão
        // formal do professor (§3.3), e enquanto ela não existe há mesmo algo
        // por fazer. O itálico e o botão «Atribuir» continuam lá.
        //
        // A Carolina do cenário já tem a classificação decidida; o que interessa
        // aqui é o estado ANTERIOR a essa decisão — proposta feita, decisão por
        // tomar.
        const props = domainDecidableProps();
        props.sheet!.students[0].classification = {
            status: 'proposed',
            proposed_value: '4',
            proposed_scale_level_id: 4,
            proposed_scale_level_code: '4',
            proposed_scale_level_label: 'Bom',
            final_value: null,
            final_scale_level_id: null,
            final_scale_level_code: null,
            final_scale_level_label: null,
            override_reason: null,
        };

        const wrapper = mount(Show, { props });
        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;

        expect(carolina.html()).toContain('italic');
        expect(carolina.text()).toContain('Atribuir');
    });

    it('escreve a decisão pelo endereço do aluno e do domínio, e nunca pelo da classificação', async () => {
        const wrapper = mount(Show, { props: domainDecidableProps() });
        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;

        await carolina
            .findAll('button')
            .find((button) => button.attributes('aria-label')?.includes('Oralidade'))!
            .trigger('click');

        // O painel deste domínio, e não um qualquer que tenha ficado no
        // documento de um teste anterior: os diálogos são teleportados para o
        // `body` e o jsdom é partilhado por todo o ficheiro.
        const panel = openDomainPanel();

        expect(panel.textContent).toContain('Oralidade — Carolina Nunes');
        // O painel mostra o quantitativo e a proposta como CONTEXTO, e nenhum
        // dos dois é um campo.
        expect(panel.textContent).toContain('Quantitativo calculado');
        expect(panel.textContent).toContain('Proposta do Lapispro');

        const suficiente = Array.from(panel.querySelectorAll('button')).find((button) =>
            button.textContent?.includes('Suficiente'),
        )! as HTMLButtonElement;
        suficiente.click();
        await wrapper.vm.$nextTick();

        expect(routerPost).toHaveBeenCalledTimes(1);
        expect(routerPost.mock.calls[0][0]).toBe(
            '/classes/class-1/pauta-avaliacao/period-1/dominios/enrollment-carolina/domain-oralidade',
        );
        expect(routerPost.mock.calls[0][1]).toEqual({ scale_level_id: 3 });
    });

    it('a decisão aparece a negrito e a proposta continua a ser dita', () => {
        const props = domainDecidableProps();
        props.sheet!.students[0].domains[0].decided_scale_level_id = 3;
        props.sheet!.students[0].domains[0].decided_scale_level_code = '3';
        props.sheet!.students[0].domains[0].decided_scale_level_label = 'Suficiente';

        const wrapper = mount(Show, { props });
        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;
        const cell = carolina
            .findAll('button')
            .find((button) => button.attributes('aria-label')?.includes('Oralidade'))!;

        expect(cell.text()).toBe('3');
        expect(cell.classes()).toContain('font-semibold');
        expect(cell.attributes('title')).toContain('Decisão do professor: 3 — Suficiente');
        // A proposta não desaparece: é ela que explica por que houve decisão.
        expect(cell.attributes('title')).toContain('Proposta do Lapispro: 5 — Muito Bom');

        // E A ALTERAÇÃO TEM MARCA QUE NÃO É SÓ O NEGRITO (§25). Numa pauta
        // guardada o anel do botão desaparece, e a espessura da letra ficaria a
        // ser a única informação de que alguém interveio.
        expect(carolina.html()).toContain('prof.');
    });

    it('«Usar a proposta do Lapispro» apaga a decisão em vez de guardar uma vazia', async () => {
        const props = domainDecidableProps();
        props.sheet!.students[0].domains[0].decided_scale_level_id = 3;
        props.sheet!.students[0].domains[0].decided_scale_level_code = '3';
        props.sheet!.students[0].domains[0].decided_scale_level_label = 'Suficiente';

        const wrapper = mount(Show, { props });
        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;

        await carolina
            .findAll('button')
            .find((button) => button.attributes('aria-label')?.includes('Oralidade'))!
            .trigger('click');

        const panel = openDomainPanel();
        const back = Array.from(panel.querySelectorAll('button')).find((button) =>
            button.textContent?.includes('Usar a proposta do Lapispro'),
        )! as HTMLButtonElement;
        back.click();
        await wrapper.vm.$nextTick();

        expect(routerPost.mock.calls[0][1]).toEqual({ scale_level_id: null });
    });

    it('uma pauta sem moradas não oferece ação nenhuma nos domínios', () => {
        // `decidableProps()` endereça os alunos mas não os domínios — que é o
        // que uma fotografia guardada faz.
        const wrapper = mount(Show, { props: decidableProps() });
        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;

        const actions = carolina
            .findAll('button')
            .filter((button) => button.attributes('aria-label')?.includes('apreciação'));

        expect(actions).toHaveLength(0);
    });
});

describe('evaluation-sheets/Show — valores quantitativos desligados', () => {
    async function withoutQuantitative(props: ReturnType<typeof domainDecidableProps>) {
        const wrapper = mount(Show, { props });

        const toggle = wrapper
            .findAll('label')
            .find((label) => label.text().includes('Valores quantitativos'))!
            .find('input');

        await toggle.setValue(false);

        return wrapper;
    }

    it('substitui os códigos pelas menções da escala, e nunca por um valor inventado', async () => {
        const wrapper = await withoutQuantitative(domainDecidableProps());
        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;

        // Domínio: «Muito Bom», não «5».
        const domainCell = carolina
            .findAll('button')
            .find((button) => button.attributes('aria-label')?.includes('Oralidade'))!;
        expect(domainCell.text()).toBe('Muito Bom');

        // Global e nível atribuído seguem a mesma regra.
        expect(carolina.find('.font-bold').text()).toBe('Bom');
        expect(carolina.text()).not.toMatch(/\b5\b/);
    });

    it('o código não se perde: fica no texto acessível de cada célula', async () => {
        const wrapper = await withoutQuantitative(domainDecidableProps());
        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;

        const domainCell = carolina
            .findAll('button')
            .find((button) => button.attributes('aria-label')?.includes('Oralidade'))!;

        expect(domainCell.attributes('title')).toContain('código 5');
        expect(carolina.find('.font-bold').attributes('title')).toContain('código 4');
    });

    it('esconder os quantitativos não toca no que o servidor enviou', async () => {
        const props = domainDecidableProps();
        const before = JSON.stringify(props.sheet);

        await withoutQuantitative(props);

        expect(JSON.stringify(props.sheet)).toBe(before);
    });
});

/**
 * O TÍTULO DE UMA PAUTA GUARDADA é uma escolha, e não um campo em branco (§20).
 *
 * A razão é o histórico: escrever o título à mão de cada vez é como uma turma
 * acaba com «1º semestre», «1.o Semestre» e «Semestre 1» a designarem o mesmo
 * momento, e um histórico assim não se lê nem se ordena.
 *
 * «Outro…» é o que torna a lista aceitável — uma pauta guardada para uma
 * reunião não é nenhum dos momentos estruturais — e o título continua a ser SÓ
 * um título: não muda o momento nem a data, que viajam nos seus próprios campos.
 */
describe('o título do momento ao guardar a pauta', () => {
    function propsWithSave() {
        return {
            ...baseProps(),
            saveDefaults: {
                period_ulid: 'period-1',
                moment_label: 'Intercalar 1.º Semestre',
                moment_titles: [
                    'Intercalar 1.º Semestre',
                    '1.º Semestre',
                    'Intercalar 2.º Semestre',
                    '2.º Semestre',
                ],
                effective_at: '2026-11-20',
                starts_on: '2026-09-14',
                ends_on: '2027-01-29',
            },
        };
    }

    async function openSaveForm(props: ReturnType<typeof propsWithSave>) {
        const wrapper = mount(Show, { props });
        const button = wrapper.findAll('button').find((candidate) => candidate.text().includes('Consolidar este momento'))!;
        await button.trigger('click');

        return wrapper;
    }

    it('oferece todos os momentos estruturais do ano, e mais «Outro…»', async () => {
        const wrapper = await openSaveForm(propsWithSave());
        const select = wrapper.find('#moment-title');

        expect(select.exists()).toBe(true);
        expect(select.findAll('option').map((option) => option.text())).toEqual([
            'Intercalar 1.º Semestre',
            '1.º Semestre',
            'Intercalar 2.º Semestre',
            '2.º Semestre',
            'Outro…',
        ]);
    });

    it('diz que guardar consolida o momento, preserva as duas leituras e não fecha a avaliação', async () => {
        const wrapper = await openSaveForm(propsWithSave());
        const note = wrapper.find('[data-testid="save-consolidates"]');

        expect(note.exists()).toBe(true);
        expect(note.text()).toContain('Consolidar fixa este momento');
        expect(note.text()).toContain('a do período e a acumulada do ano');
        expect(note.text()).toContain('Não fecha a avaliação');
        // Sem a palavra técnica na interface.
        expect(wrapper.text().toLowerCase()).not.toContain('snapshot');
    });

    it('abre no momento em que o professor está, e não em «Outro…»', async () => {
        const wrapper = await openSaveForm(propsWithSave());

        expect((wrapper.find('#moment-title').element as HTMLSelectElement).value).toBe('Intercalar 1.º Semestre');
        // Sem campo livre à vista: não há nada para escrever enquanto a escolha
        // for um dos momentos estruturais.
        expect(wrapper.find('#moment-label').exists()).toBe(false);
    });

    it('«Outro…» abre um campo livre, e abre-o vazio', async () => {
        const wrapper = await openSaveForm(propsWithSave());
        const select = wrapper.find('#moment-title');

        await select.setValue('__other__');

        const field = wrapper.find('#moment-label');
        expect(field.exists()).toBe(true);
        // Vazio, e não pré-preenchido com «Intercalar 1.º Semestre»: um campo
        // já preenchido convida a guardar exatamente o que se acabou de recusar.
        expect((field.element as HTMLInputElement).value).toBe('');
    });

    it('diz que o título não muda o momento que está a ser guardado', async () => {
        const wrapper = await openSaveForm(propsWithSave());

        expect(wrapper.text()).toContain('Não altera o momento que está a ser guardado');
    });

    // ---------------------------------------------- o intervalo próprio (E08)

    function propsWithYear() {
        const props = propsWithSave();

        return { ...props, saveDefaults: { ...props.saveDefaults, year_starts_on: '2026-09-14', year_ends_on: '2027-06-30' } };
    }

    it('só oferece «Definir intervalo de datas» a um título personalizado', async () => {
        const wrapper = await openSaveForm(propsWithYear());

        expect(wrapper.find('[data-testid="custom-interval"]').exists()).toBe(false);

        await wrapper.find('#moment-title').setValue('__other__');

        expect(wrapper.find('[data-testid="custom-interval"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="custom-interval"]').text()).toContain('Definir intervalo de datas');
        // Desligado: nem «De» nem «Até», e a data de referência pede-se como sempre.
        expect(wrapper.find('#interval-starts-on').exists()).toBe(false);
        expect(wrapper.find('#effective-at').exists()).toBe(true);
    });

    it('revela «De» e «Até» limitados ao ano letivo, explica as duas leituras e deixa de pedir a data duas vezes', async () => {
        const wrapper = await openSaveForm(propsWithYear());
        await wrapper.find('#moment-title').setValue('__other__');
        await wrapper.find('[data-testid="custom-interval-toggle"]').setValue(true);

        const from = wrapper.find('#interval-starts-on');
        const until = wrapper.find('#interval-ends-on');

        expect(from.exists()).toBe(true);
        expect(until.exists()).toBe(true);
        expect(from.attributes('min')).toBe('2026-09-14');
        expect(from.attributes('max')).toBe('2027-06-30');
        expect(until.attributes('max')).toBe('2027-06-30');
        expect(wrapper.find('[data-testid="custom-interval-help"]').text()).toBe(
            'A leitura circunscrita considera só os elementos aplicados entre estas datas. A leitura acumulada vai do início do ano até à data final.',
        );
        // A data de referência passa a ser a data final: o campo deixa de existir.
        expect(wrapper.find('#effective-at').exists()).toBe(false);
    });

    it('envia as duas datas e não a data de referência; sem intervalo envia só a data de referência', async () => {
        const wrapper = await openSaveForm(propsWithYear());
        await wrapper.find('#moment-title').setValue('__other__');
        await wrapper.find('#moment-label').setValue('Revisão de dezembro');
        await wrapper.find('[data-testid="custom-interval-toggle"]').setValue(true);
        await wrapper.find('#interval-starts-on').setValue('2026-11-03');
        await wrapper.find('#interval-ends-on').setValue('2026-12-12');

        formTransform.mockReset();
        await wrapper.find('form').trigger('submit');
        await wrapper.get('[data-testid="confirm-consolidate-yes"]').trigger('click');

        const sent = formTransform.mock.calls[0][0] as Record<string, unknown>;
        expect(sent).toMatchObject({ moment_label: 'Revisão de dezembro', interval_starts_on: '2026-11-03', interval_ends_on: '2026-12-12' });
        expect(sent).not.toHaveProperty('effective_at');
        expect(sent).not.toHaveProperty('consolidate_also');

        // Desmarcar volta ao comportamento de sempre.
        await wrapper.find('[data-testid="custom-interval-toggle"]').setValue(false);
        formTransform.mockReset();
        await wrapper.find('form').trigger('submit');
        await wrapper.get('[data-testid="confirm-consolidate-yes"]').trigger('click');

        const plain = formTransform.mock.calls[0][0] as Record<string, unknown>;
        expect(plain).toHaveProperty('effective_at');
        expect(plain).not.toHaveProperty('interval_starts_on');
        expect(plain).not.toHaveProperty('interval_ends_on');
    });

    it('escolher um título estrutural recolhe o intervalo', async () => {
        const wrapper = await openSaveForm(propsWithYear());
        await wrapper.find('#moment-title').setValue('__other__');
        await wrapper.find('[data-testid="custom-interval-toggle"]').setValue(true);
        await wrapper.find('#moment-title').setValue('1.º Semestre');

        expect(wrapper.find('[data-testid="custom-interval"]').exists()).toBe(false);
        expect(wrapper.find('#effective-at').exists()).toBe(true);
    });
});

/**
 * A COR E A SIGLA — as duas coisas que uma pauta mostra e que ninguém explicou
 * ao professor até aqui.
 *
 * A cor de uma apreciação vem da POSIÇÃO do nível na escala, e nunca do número
 * que ele calha ter (§24). E nunca é a única informação: o código continua
 * escrito e a frase inteira continua no texto acessível de cada célula (§25).
 *
 * O «A» em expoente é a autoavaliação do aluno naquele domínio. Um «A4» sem
 * explicação é uma sigla opaca, e o `title` só chega a quem passa o rato — por
 * isso a legenda está escrita e visível sempre que a autoavaliação estiver
 * ligada (§37).
 */
describe('a cor de uma apreciação e a sigla da autoavaliação', () => {
    it('pinta a apreciação pela posição do nível na escala', () => {
        const wrapper = mount(Show, { props: domainDecidableProps() });
        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;

        const domainCell = carolina
            .findAll('button')
            .find((button) => button.attributes('aria-label')?.includes('Oralidade'))!;

        // «5» é o nível mais alto da escala de 1 a 5 → verde. O que o decide é
        // a posição, não o número.
        expect(domainCell.classes().join(' ')).toContain('emerald');
    });

    it('não deixa a cor ser a única informação', () => {
        const wrapper = mount(Show, { props: domainDecidableProps() });
        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;

        const domainCell = carolina
            .findAll('button')
            .find((button) => button.attributes('aria-label')?.includes('Oralidade'))!;

        // O código está escrito, e a frase inteira — de quem é o juízo e qual é
        // — chega a quem não vê cor nenhuma.
        expect(domainCell.text()).toBe('5');
        expect(domainCell.attributes('aria-label')).toContain('Oralidade');
        expect(domainCell.attributes('title')).toContain('Muito Bom');
    });

    it('explica o «A» por escrito, e não só ao passar o rato', () => {
        const wrapper = mount(Show, { props: selfAssessedProps() });

        expect(wrapper.text()).toContain('são a');
        expect(wrapper.text()).toContain('autoavaliação do aluno');
        // E diz o que ela NÃO é, que é a parte que mais importa (§15).
        expect(wrapper.text()).toContain('não entra em cálculo nenhum');
    });

    it('não deixa a legenda do «A» quando a autoavaliação não está à vista', async () => {
        const wrapper = mount(Show, { props: selfAssessedProps() });

        const toggle = wrapper
            .findAll('label')
            .find((label) => label.text().includes('Autoavaliação'))!
            .find('input');

        await toggle.setValue(false);

        expect(wrapper.text()).not.toContain('autoavaliação do aluno');
    });
});

describe('evaluation-sheets/Show — autoavaliação com critérios anteriores', () => {
    const criteria = 'Avaliação final · versão 1 · Percentagem (0 a 100)';

    function propsWithOtherCriteria() {
        const props = selfAssessedProps();
        const student = props.sheet.students[0];

        student.self_assessment = { code: '70', label: '70%', display: '70%', sequence: null, is_negative: false, scale: 'Percentagem (0 a 100)', previous_criteria: true, criteria, earlier: false };
        student.domains[0].self_assessment = { code: '4', label: 'Bom', display: '4', sequence: 4, is_negative: false, previous_criteria: false, earlier: true };

        return props;
    }

    it('marca «(ant.)» na síntese e no domínio, dá o nome completo e explica a marca', () => {
        const wrapper = mount(Show, { props: propsWithOtherCriteria() });
        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;

        const global = carolina.get('td span[data-test="self-assessment-value"]');
        expect(global.text()).toBe('70% (ant.)');
        expect(global.attributes('aria-label')).toBe(`Autoavaliação do aluno: 70% (Percentagem (0 a 100)) — respondida com critérios anteriores: ${criteria}`);
        // Uma leitura de outra escala não toma a cor da escala de hoje.
        expect(global.classes().join(' ')).not.toMatch(/emerald|red-|blue-|amber-/);

        const perDomain = carolina.get('sup[data-test="self-assessment-value"]');
        expect(perDomain.text()).toBe('A4 (ant.)');
        expect(perDomain.attributes('aria-label')).toContain('A nova autoavaliação não tem proposta global');

        expect(wrapper.get('[data-test="self-assessment-legend"]').text()).toContain('(ant.) — autoavaliação respondida com critérios anteriores');
    });

    it('não põe legenda quando nenhuma leitura é anterior', () => {
        expect(mount(Show, { props: selfAssessedProps() }).find('[data-test="self-assessment-legend"]').exists()).toBe(false);
    });

    it('diz por extenso, no painel de decisão, o que é anterior', async () => {
        const wrapper = mount(Show, { props: propsWithOtherCriteria() });
        const carolina = wrapper.findAll('tbody tr').find((row) => row.text().includes('Carolina Nunes'))!;

        await carolina
            .findAll('button')
            .find((button) => button.attributes('aria-label')?.startsWith('Alterar'))!
            .trigger('click');

        // Os painéis de testes anteriores ficam no documento: lê-se o último.
        const panel = Array.from(document.querySelectorAll('[role="dialog"]')).at(-1)!;
        expect(panel.textContent).toContain('70% · critérios anteriores');
        expect(panel.textContent).toContain('A4 (ant.)');
        expect(panel.textContent).toContain('(ant.) — autoavaliação respondida com critérios anteriores');
    });
});

/**
 * IMPRIMIR NUMA PÁGINA (0.191.1).
 *
 * A folha compacta é uma segunda `<table>` do mesmo componente, escondida no
 * ecrã e mostrada no papel por CSS — que o jsdom não aplica. O que se fixa aqui
 * é o que o CSS vai encontrar: a tabela existe só em «Numa página», tem uma
 * célula por domínio com «78,0% · MB», siglas nos cabeçalhos, a apreciação sai
 * mesmo com o detalhe desligado no ecrã, e a escala medida chega ao
 * `PrintableDocument` com o aviso junto ao botão.
 */
describe('evaluation-sheets/Show — imprimir numa página', () => {
    afterEach(() => {
        localStorage.clear();
        vi.restoreAllMocks();
    });

    it('abre em «Numa página», lembra a escolha e sai dela com «Como no ecrã»', async () => {
        const wrapper = mount(Show, { props: baseProps() });
        await nextTick();

        expect(wrapper.find('.document-print').attributes('data-one-page')).toBe('true');
        expect(wrapper.find('[data-test="compact-sheet"]').exists()).toBe(true);

        await wrapper.find('#pauta-print-layout').setValue('screen');

        expect(wrapper.find('.document-print').attributes('data-one-page')).toBe('false');
        // Fora de «Numa página» a folha compacta nem se monta: o papel é o ecrã.
        expect(wrapper.find('[data-test="compact-sheet"]').exists()).toBe(false);
        expect(localStorage.getItem('lapis:print-layout:evaluation-sheet')).toBe('screen');
    });

    it('respeita a disposição lembrada neste browser', async () => {
        localStorage.setItem('lapis:print-layout:evaluation-sheet', 'screen');
        const wrapper = mount(Show, { props: baseProps() });
        await nextTick();

        expect(wrapper.find('.document-print').attributes('data-one-page')).toBe('false');
        expect((wrapper.find('#pauta-print-layout').element as HTMLSelectElement).value).toBe('screen');
    });

    it('a folha compacta tem uma célula por domínio («90,0% · MB») e siglas nos cabeçalhos', () => {
        const wrapper = mount(Show, { props: baseProps() });
        const compact = wrapper.find('[data-test="compact-sheet"]');

        expect(compact.findAll('thead th').map((th) => th.text())).toEqual(['Aluno', 'Oral.', 'Leit.', 'Global', 'Nível']);
        // O nome inteiro não se perde: fica no `title` e no `abbr` do cabeçalho.
        expect(compact.findAll('thead th')[1].attributes('title')).toBe('Oralidade');

        const carolina = compact.findAll('tbody tr')[0].findAll('td').map((td) => td.text());
        expect(carolina[0]).toContain('Carolina Nunes');
        expect(carolina[1]).toBe('90,0% · MB');
        expect(carolina[2]).toBe('93,1% · MB');
        expect(carolina[3]).toBe('91,0% · MB');
        // O nível atribuído é o código, como no ecrã — a decisão, a negrito.
        expect(carolina[4]).toBe('4');
        expect(compact.findAll('tbody tr')[0].findAll('td')[4].find('span').classes()).toContain('font-bold');

        // Diogo não tem nada: travessões, nunca «— · —» nem zeros. O global
        // leva o asterisco da cobertura (sem elementos), que no papel faz as
        // vezes do ícone do ecrã.
        const diogo = compact.findAll('tbody tr')[1].findAll('td').map((td) => td.text());
        expect(diogo[1]).toBe('—');
        expect(diogo[3]).toBe('—*');
        expect(diogo[4]).toBe('—');
    });

    it('a apreciação dos domínios sai no papel mesmo com o detalhe desligado no ecrã', async () => {
        const wrapper = mount(Show, { props: baseProps() });

        await wrapper.findAll('input[type="checkbox"]')[1].setValue(false);

        // No ecrã o detalhe desapareceu mesmo…
        expect(wrapper.find('.sheet-screen-table').text()).not.toContain('Oralidade');
        // …e no papel continua lá, porque foi para isto que a folha existe.
        const compact = wrapper.find('[data-test="compact-sheet"]');
        expect(compact.findAll('thead th').map((th) => th.text())).toContain('Oral.');
        expect(compact.findAll('tbody tr')[0].findAll('td')[1].text()).toBe('90,0% · MB');
    });

    it('sem quantitativos a célula fica só com a sigla', async () => {
        const wrapper = mount(Show, { props: baseProps() });

        await wrapper.findAll('input[type="checkbox"]')[0].setValue(false);

        const compact = wrapper.find('[data-test="compact-sheet"]');
        expect(compact.findAll('tbody tr')[0].findAll('td')[1].text()).toBe('MB');
        expect(compact.findAll('tbody tr')[0].findAll('td')[3].text()).toBe('MB');
    });

    it('a decisão do professor num domínio sai a negrito, e a legenda explica as siglas', () => {
        const props = baseProps();
        props.sheet.students[0].domains[0].decided_scale_level_id = 3;
        props.sheet.students[0].domains[0].decided_scale_level_code = '3';
        props.sheet.students[0].domains[0].decided_scale_level_label = 'Suficiente';
        const wrapper = mount(Show, { props });

        const cell = wrapper.find('[data-test="compact-sheet"]').findAll('tbody tr')[0].findAll('td')[1];
        expect(cell.text()).toBe('90,0% · S');
        expect(cell.find('span').classes()).toContain('font-semibold');

        const legend = wrapper.find('[data-abbreviations]').text().replace(/\s+/g, ' ');
        expect(legend).toContain('Oral. = Oralidade');
        expect(legend).toContain('Leit. = Leitura');
        expect(legend).toContain('MI = Muito Insuficiente');
        expect(legend).toContain('MB = Muito Bom');
        expect(legend).toContain('negrito = decisão do professor');
    });

    it('com autoavaliação, a folha tem a coluna «Autoav.» e a legenda do «A»', () => {
        const wrapper = mount(Show, { props: selfAssessedProps() });
        const compact = wrapper.find('[data-test="compact-sheet"]');

        expect(compact.findAll('thead th').map((th) => th.text())).toEqual(['Aluno', 'Oral.', 'Leit.', 'Global', 'Autoav.', 'Nível']);
        expect(compact.findAll('tbody tr')[0].findAll('td')[1].text()).toContain('A2');
        expect(wrapper.find('[data-abbreviations]').text().replace(/\s+/g, ' ')).toContain('autoavaliação do aluno');
    });

    it('o cabeçalho do papel, o parágrafo longo e a grelha estão marcados para o CSS da folha compacta', () => {
        const wrapper = mount(Show, { props: baseProps() });

        expect(wrapper.find('.pauta-print .pauta-paper-header').exists()).toBe(true);
        expect(wrapper.find('.pauta-print .pauta-screen-only').exists()).toBe(true);
        expect(wrapper.find('.pauta-print .document-print-fit [data-test="compact-sheet"]').exists()).toBe(true);
        expect(wrapper.find('.pauta-print .document-print-fit .sheet-screen-table').exists()).toBe(true);
    });

    it('no jsdom nada se mede: a escala publicada é 1 e não há aviso', async () => {
        const wrapper = mount(Show, { props: baseProps() });
        await nextTick();
        await nextTick();

        expect(wrapper.find('.document-print').attributes('style') ?? '').toContain('--document-print-zoom: 1');
        expect(wrapper.find('[data-fit-notice]').exists()).toBe(false);
    });

    it('com medidas, publica a escala no PrintableDocument e avisa junto ao botão, sem deixar rasto no ecrã', async () => {
        // A folha compacta mede 1200 px de largura (a folha útil tem ~1047) e
        // ocupa 700 px de altura entre um cabeçalho de 60 px e notas de 40 px.
        vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(1200);
        vi.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
            const isFit = this.classList.contains('document-print-fit');
            const rect = isFit ? { top: 60, bottom: 760, height: 700 } : { top: 0, bottom: 800, height: 800 };

            return { ...rect, left: 0, right: 1000, width: 1000, x: 0, y: rect.top, toJSON: () => ({}) } as DOMRect;
        });

        const wrapper = mount(Show, { props: baseProps() });
        await nextTick();
        await nextTick();

        const style = wrapper.find('.document-print').attributes('style') ?? '';
        const zoom = Number(/--document-print-zoom: ([0-9.]+)/.exec(style)?.[1]);
        expect(zoom).toBeLessThan(1);
        expect(zoom).toBeGreaterThanOrEqual(0.8);
        expect(wrapper.find('[data-fit-notice]').text()).toMatch(/Imprime-se a \d+ % para caber numa página\./);
        expect(wrapper.find('.document-print').classes()).not.toContain('pauta-measuring');
        expect(wrapper.find('[data-fit-notice]').element.closest('.print-hide')).not.toBeNull();
    });

    it('fora de «Numa página» não há escala nem aviso, por muito larga que a grelha seja', async () => {
        vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(1200);
        localStorage.setItem('lapis:print-layout:evaluation-sheet', 'screen');

        const wrapper = mount(Show, { props: baseProps() });
        await nextTick();
        await nextTick();

        expect(wrapper.find('.document-print').attributes('style') ?? '').toContain('--document-print-zoom: 1');
        expect(wrapper.find('[data-fit-notice]').exists()).toBe(false);
    });

    it('«Imprimir» mede primeiro e só depois chama o browser', async () => {
        const print = vi.spyOn(window, 'print').mockImplementation(() => undefined);
        const wrapper = mount(Show, { props: baseProps() });

        await wrapper.findAll('button').find((button) => button.text() === 'Imprimir')!.trigger('click');
        await nextTick();

        expect(print).toHaveBeenCalledTimes(1);
        // A medição correu antes e não deixou a classe de medição no ecrã.
        expect(wrapper.find('.document-print').classes()).not.toContain('pauta-measuring');
    });
});

/** A mesma pauta viva, agora com os elementos de avaliação de cada domínio. */
function elementsProps() {
    const props = baseProps();
    const [oralidade, leitura] = props.sheet.students[0].domains;
    const element = {
        applied_on: '2026-10-05',
        applied_on_label: '05/10/2026',
        points_earned: '18.0000',
        points_possible: '20.0000',
        item_count: 2,
        excluded_item_count: 0,
        reasons: [] as { reason: string; item_count: number }[],
    };

    (oralidade as { elements?: unknown }).elements = [
        {
            ...element,
            instrument_id: 1,
            title: 'Apresentação Oral e Texto de Opinião',
            counted: true,
            normalized_value: '90.000000',
            weight_percent: '100.000000',
        },
    ];
    (leitura as { elements?: unknown }).elements = [
        {
            ...element,
            instrument_id: 2,
            title: 'Teste de Compreensão Leitora',
            counted: true,
            normalized_value: '93.125000',
            points_earned: '14.9',
            points_possible: '16.0000',
            weight_percent: '80.000000',
        },
        {
            ...element,
            instrument_id: 3,
            title: 'Ficha de Leitura',
            counted: false,
            normalized_value: null,
            points_earned: null,
            points_possible: null,
            weight_percent: null,
            item_count: 0,
            excluded_item_count: 1,
            reasons: [{ reason: 'absent', item_count: 1 }],
        },
    ];

    return props;
}

function elementsToggle(wrapper: ReturnType<typeof mount>) {
    return wrapper
        .findAll('label')
        .find((label) => label.text().includes('Elementos de avaliação'))
        ?.find('input');
}

describe('evaluation-sheets/Show — elementos de avaliação', () => {
    afterEach(() => {
        localStorage.clear();
    });

    it('não oferece o interruptor numa pauta sem elementos', () => {
        const wrapper = mount(Show, { props: baseProps() });

        expect(
            wrapper
                .findAll('label')
                .some((label) =>
                    label.text().includes('Elementos de avaliação'),
                ),
        ).toBe(false);
        // Os testes que escolhem as caixas por índice continuam válidos.
        expect(wrapper.findAll('input[type="checkbox"]')).toHaveLength(3);
    });

    it('abre desligado e só mostra os elementos quando o professor os pede, sem tocar no payload', async () => {
        const props = elementsProps();
        const before = JSON.stringify(props.sheet);
        const wrapper = mount(Show, { props });
        const toggle = elementsToggle(wrapper)!;

        expect(toggle.exists()).toBe(true);
        expect((toggle.element as HTMLInputElement).checked).toBe(false);
        expect(wrapper.find('table.sheet-screen-table').text()).not.toContain(
            'Apresentação Oral',
        );

        await toggle.setValue(true);

        const text = wrapper.find('table.sheet-screen-table').text();
        expect(text).toContain('Apresentação Oral');
        expect(text).toContain('90,0%');
        expect(text).toContain('Ficha de Leitura');
        expect(text).toContain('Ausência');
        expect(wrapper.findAll('[data-test="domain-elements"]')).toHaveLength(
            2,
        );
        expect(JSON.stringify(props.sheet)).toBe(before);
    });

    it('a frase acessível de cada elemento diz os pontos e o peso', async () => {
        const wrapper = mount(Show, { props: elementsProps() });
        await elementsToggle(wrapper)!.setValue(true);

        const item = wrapper
            .findAll('[data-test="domain-elements"] li')
            .find((li) => li.text().includes('Teste de Compreensão'))!;
        const title = item.attributes('title')!;

        expect(title).toContain('93,1%');
        expect(title).toContain('14,9 de 16 pontos');
        expect(title).toContain('80,0% do domínio');
        expect(item.attributes('aria-label')).toBe(title);
    });

    it('desligar os valores quantitativos esconde também os elementos', async () => {
        const wrapper = mount(Show, { props: elementsProps() });
        await elementsToggle(wrapper)!.setValue(true);
        expect(wrapper.find('[data-test="domain-elements"]').exists()).toBe(
            true,
        );

        await wrapper.findAll('input[type="checkbox"]')[0].setValue(false);

        expect(wrapper.find('[data-test="domain-elements"]').exists()).toBe(
            false,
        );
    });

    it('avisa que a disposição numa página deixa os elementos fora do papel', async () => {
        const wrapper = mount(Show, { props: elementsProps() });
        await nextTick();
        expect(wrapper.find('[data-elements-print-notice]').exists()).toBe(
            false,
        );

        await elementsToggle(wrapper)!.setValue(true);
        expect(wrapper.find('[data-elements-print-notice]').exists()).toBe(
            true,
        );

        await wrapper.find('#pauta-print-layout').setValue('screen');
        expect(wrapper.find('[data-elements-print-notice]').exists()).toBe(
            false,
        );
    });

    it('a folha compacta não leva os elementos', async () => {
        const wrapper = mount(Show, { props: elementsProps() });
        await nextTick();
        await elementsToggle(wrapper)!.setValue(true);

        expect(
            wrapper.find('[data-test="compact-sheet"]').text(),
        ).not.toContain('Apresentação Oral');
    });
});

/**
 * SÓ PERCENTAGENS, E PORQUÊ. Uma escala sem menções (percentagem, 0 a 20) não
 * tem apreciação qualitativa a mostrar; a nota diz isso e aponta ao perfil,
 * com ligação só para quem o pode editar. Nunca sai no papel.
 */
describe('evaluation-sheets/Show — escala sem menções', () => {
    it('avisa, com ligação ao perfil, quando a escala não tem menções e o perfil é editável', () => {
        const props = baseProps();
        props.scaleBands = [];
        props.schoolClass = { ...props.schoolClass, scale_name: 'Percentagem (0 a 100)', profile_edit_url: '/assessment-profiles/profile-1/edit' };
        const wrapper = mount(Show, { props });

        const note = wrapper.find('[data-test="no-mentions-note"]');
        expect(note.exists()).toBe(true);
        expect(note.text()).toContain('Percentagem (0 a 100)');
        expect(note.text()).toContain('só percentagens');
        expect(note.find('a').attributes('href')).toBe('/assessment-profiles/profile-1/edit');
        expect(note.classes()).toContain('print-hide');
    });

    it('avisa sem ligação quando quem vê não pode editar o perfil', () => {
        const props = baseProps();
        props.scaleBands = [];
        props.schoolClass = { ...props.schoolClass, profile_edit_url: null };
        const wrapper = mount(Show, { props });

        const note = wrapper.find('[data-test="no-mentions-note"]');
        expect(note.exists()).toBe(true);
        expect(note.find('a').exists()).toBe(false);
    });

    it('não avisa quando a escala tem menções', () => {
        const wrapper = mount(Show, { props: baseProps() });

        expect(wrapper.find('[data-test="no-mentions-note"]').exists()).toBe(false);
    });
});


/**
 * Os momentos formais por consolidar (E08): um aviso discreto derivado do
 * servidor, e a ação «Consolidar» que abre o diálogo «Guardar» já preenchido.
 */
describe('evaluation-sheets/Show — momentos formais por consolidar', () => {
    const formal = {
        key: 'period_final:period-1',
        type: 'period_final' as const,
        type_label: 'Final de período',
        moment: 'final' as const,
        period_ulid: 'period-1',
        unit_label: '1.º Semestre',
        title: '1.º Semestre',
        state: 'to_consolidate' as const,
        state_label: 'Por consolidar',
        moment_ulid: null,
        href: '/classes/class-1/pauta-avaliacao/period-1?consolidar=period_final',
        starts_on: '2026-09-14',
        ends_on: '2027-01-29',
    };

    function propsWith(overrides: Record<string, unknown>) {
        return {
            ...baseProps(),
            saveDefaults: {
                period_ulid: 'period-1',
                moment_label: '1.º Semestre',
                moment_titles: ['Intercalar 1.º Semestre', '1.º Semestre'],
                effective_at: '2027-01-29',
                starts_on: '2026-09-14',
                ends_on: '2027-01-29',
            },
            ...overrides,
        };
    }

    it('não mostra nada quando não há nada por consolidar', () => {
        const wrapper = mount(Show, { props: propsWith({ formalMoments: [] }) });

        expect(wrapper.find('[data-testid="formal-moment-notice"]').exists()).toBe(false);
    });

    it('avisa que a unidade terminou e liga a «Consolidar»', () => {
        const wrapper = mount(Show, { props: propsWith({ formalMoments: [formal] }) });
        const notice = wrapper.find('[data-testid="formal-moment-notice"]');

        expect(notice.text()).toContain('O 1.º Semestre terminou e o momento final ainda não foi consolidado.');
        expect(notice.find('a').attributes('href')).toBe(formal.href);
        expect(notice.classes()).toContain('print-hide');
    });

    it('para o final do ano diz-o, e o diálogo abre já aberto no título estrutural do ano', () => {
        const title = 'Final do ano letivo 2026/2027';
        const wrapper = mount(Show, {
            props: propsWith({
                formalMoments: [{ ...formal, key: 'year_final:period-1', type: 'year_final', type_label: 'Final do ano letivo', title }],
                saveDefaults: {
                    period_ulid: 'period-1',
                    moment_label: title,
                    moment_titles: ['Intercalar 1.º Semestre', '1.º Semestre', title],
                    year_final_title: title,
                    consolidating: 'year_final',
                    effective_at: '2027-01-29',
                    starts_on: '2026-09-14',
                    ends_on: '2027-01-29',
                },
            }),
        });

        expect(wrapper.find('[data-testid="formal-moment-notice"]').text()).toContain(
            'O ano letivo terminou e o momento final do ano ainda não foi consolidado.',
        );
        expect((wrapper.find('#moment-title').element as HTMLSelectElement).value).toBe(title);
        expect(wrapper.find('#effective-at').exists()).toBe(true);
    });

    it('sem pedido de consolidação o diálogo continua fechado', () => {
        const wrapper = mount(Show, { props: propsWith({ formalMoments: [formal] }) });

        expect(wrapper.find('#moment-title').exists()).toBe(false);
    });
});

describe('guardar a pauta — consolidar também o outro final', () => {
    function propsLastUnit(companion: Record<string, string>) {
        return {
            ...baseProps(),
            moment: 'final' as const,
            saveDefaults: {
                period_ulid: 'period-2',
                moment_label: 'Final do ano letivo 2026/2027',
                moment_titles: ['2.º Semestre', 'Final do ano letivo 2026/2027'],
                companion_titles: companion,
                effective_at: '2027-06-16',
                starts_on: '2027-02-01',
                ends_on: '2027-06-16',
            },
        };
    }

    async function openSaveForm(props: ReturnType<typeof propsLastUnit>) {
        const wrapper = mount(Show, { props });
        await wrapper.findAll('button').find((candidate) => candidate.text().includes('Consolidar este momento'))!.trigger('click');

        return wrapper;
    }

    it('oferece a caixa, marcada por omissão, com o título do outro momento', async () => {
        const wrapper = await openSaveForm(propsLastUnit({ 'Final do ano letivo 2026/2027': '2.º Semestre' }));
        const box = wrapper.get('[data-testid="consolidate-also"]');

        expect(box.text()).toContain('Consolidar também «2.º Semestre»');
        expect((box.get('input').element as HTMLInputElement).checked).toBe(true);
    });

    it('não oferece a caixa quando o servidor não encontra um outro momento por consolidar', async () => {
        const wrapper = await openSaveForm(propsLastUnit({}));

        expect(wrapper.find('[data-testid="consolidate-also"]').exists()).toBe(false);
    });

    it('envia o pedido só enquanto a caixa está oferecida e marcada', async () => {
        formPost.mockReset();
        formTransform.mockReset();
        const wrapper = await openSaveForm(propsLastUnit({ 'Final do ano letivo 2026/2027': '2.º Semestre' }));

        await wrapper.get('form').trigger('submit');

        await wrapper.get('[data-testid="confirm-consolidate-yes"]').trigger('click');
        expect(formTransform.mock.calls[0][0]).toMatchObject({ consolidate_also: true });

        await wrapper.get('[data-testid="consolidate-also"] input').setValue(false);
        await wrapper.get('form').trigger('submit');
        await wrapper.get('[data-testid="confirm-consolidate-yes"]').trigger('click');
        expect(formTransform.mock.calls[1][0]).not.toHaveProperty('consolidate_also');
    });

    it('sem caixa oferecida o pedido não leva o booleano', async () => {
        formTransform.mockReset();
        const wrapper = await openSaveForm(propsLastUnit({}));

        await wrapper.get('form').trigger('submit');

        await wrapper.get('[data-testid="confirm-consolidate-yes"]').trigger('click');

        expect(formTransform.mock.calls[0][0]).not.toHaveProperty('consolidate_also');
    });
});

describe('guardar a pauta — final já consolidado, unidade por terminar e unidade por começar', () => {
    function propsWith(defaults: Record<string, unknown>) {
        return {
            ...baseProps(),
            moment: 'final' as const,
            saveDefaults: {
                period_ulid: 'period-1',
                moment_label: '1.º Semestre',
                moment_titles: ['Intercalar 1.º Semestre', '1.º Semestre'],
                final_title: '1.º Semestre',
                effective_at: '2026-12-04',
                starts_on: '2026-09-14',
                ends_on: '2027-01-29',
                ...defaults,
            },
        };
    }

    async function openSaveForm(props: ReturnType<typeof propsWith>) {
        const wrapper = mount(Show, { props });
        await wrapper.findAll('button').find((candidate) => candidate.text().includes('Consolidar este momento'))!.trigger('click');

        return wrapper;
    }

    it('avisa, com ligação ao histórico, quando o título escolhido já está consolidado', async () => {
        const wrapper = await openSaveForm(propsWith({ consolidated_titles: ['1.º Semestre'], final_closes: true }));
        const notice = wrapper.get('[data-testid="already-consolidated"]');

        expect(notice.text()).toContain('Este momento já está consolidado. Para o atualizar, retifique-o no histórico da pauta.');
        expect(notice.get('a').attributes('href')).toBe('/classes/class-1/pauta-avaliacao/historico');
        expect(notice.find('svg').classes()).toContain('lucide-triangle-alert');
        expect(notice.classes().join(' ')).not.toMatch(/amber-/);

        // Escolher outro título (a intercalar) tira o aviso.
        await wrapper.get('#moment-title').setValue('Intercalar 1.º Semestre');
        expect(wrapper.find('[data-testid="already-consolidated"]').exists()).toBe(false);
    });

    it('não avisa quando o título não está consolidado', async () => {
        const wrapper = await openSaveForm(propsWith({ consolidated_titles: [], final_closes: true }));

        expect(wrapper.find('[data-testid="already-consolidated"]').exists()).toBe(false);
    });

    it('numa unidade que ainda não terminou diz que consolida antecipadamente, sem bloquear', async () => {
        const wrapper = await openSaveForm(propsWith({ final_closes: false }));

        expect(wrapper.get('[data-testid="closing-early"]').text()).toContain(
            'A unidade ainda não terminou: está a consolidar o momento final antecipadamente.',
        );
        expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeUndefined();
    });

    it('numa unidade já terminada não mostra a nota de antecipação', async () => {
        const wrapper = await openSaveForm(propsWith({ final_closes: true }));

        expect(wrapper.find('[data-testid="closing-early"]').exists()).toBe(false);
    });

    it('um observador (canConsolidate a falso) não vê «Consolidar este momento» nem o formulário, só a nota', () => {
        const wrapper = mount(Show, { props: { ...propsWith({}), canConsolidate: false } });

        expect(wrapper.findAll('button').some((candidate) => candidate.text().includes('Consolidar este momento'))).toBe(false);
        expect(wrapper.find('form').exists()).toBe(false);
        expect(wrapper.get('[data-testid="observer-cannot-consolidate"]').text()).toBe(
            'Como observador desta turma pode consultar, mas não consolidar momentos de avaliação.',
        );
    });

    it('numa turma arquivada a nota diz que a turma está arquivada, e não «observador»', () => {
        const wrapper = mount(Show, { props: { ...propsWith({}), canConsolidate: false, classArchived: true } });

        expect(wrapper.get('[data-testid="observer-cannot-consolidate"]').text()).toBe(
            'Esta turma está arquivada: pode consultar e exportar, mas não guardar nem consolidar. Para isso, reative a turma.',
        );
    });

    it('um observador não vê a ação «Consolidar» dos avisos de momentos formais', () => {
        const formal = {
            key: 'period_final:p1',
            type: 'period_final',
            type_label: 'Final de período',
            moment: 'final',
            period_ulid: 'p1',
            unit_label: '1.º Semestre',
            title: '1.º Semestre',
            state: 'to_consolidate',
            state_label: 'Por consolidar',
            moment_ulid: null,
            href: '/classes/class-1/pauta-avaliacao/p1?consolidar=period_final',
            starts_on: '2026-09-14',
            ends_on: '2027-01-29',
        };
        const asTeacher = mount(Show, { props: { ...propsWith({}), formalMoments: [formal], canConsolidate: true } as never });
        const asObserver = mount(Show, { props: { ...propsWith({}), formalMoments: [formal], canConsolidate: false } as never });

        expect(asTeacher.get('[data-testid="formal-moment-notice"]').text()).toContain('Consolidar');
        expect(asObserver.get('[data-testid="formal-moment-notice"]').text()).not.toContain('Consolidar');
    });

    it('uma unidade que ainda não começou não oferece o formulário, só a nota', () => {
        const wrapper = mount(Show, { props: propsWith({ unit_started: false }) });

        expect(wrapper.findAll('button').some((candidate) => candidate.text().includes('Consolidar este momento'))).toBe(false);
        expect(wrapper.get('[data-testid="unit-not-started"]').text()).toBe('Esta unidade ainda não começou; não há nada para guardar.');
        expect(wrapper.find('form').exists()).toBe(false);
    });

    it('os botões do formulário têm alvos de 44 px', async () => {
        const wrapper = await openSaveForm(propsWith({ final_closes: true }));

        for (const button of wrapper.get('form').findAll('button')) {
            expect(button.classes()).toContain('min-h-11');
        }
    });
});

describe('evaluation-sheets/Show — ligações à classificação e à análise (E11)', () => {
    it('liga ao mesmo período nas Classificações e na Análise da turma', () => {
        const props = baseProps();
        const period = props.periods.find((p: { selected: boolean }) => p.selected)!;
        const wrapper = mount(Show, { props });

        expect(wrapper.find('[data-test="link-classifications"]').attributes('href')).toBe(`/classes/${props.schoolClass.ulid}/classifications/${period.ulid}`);
        expect(wrapper.find('[data-test="link-analysis"]').attributes('href')).toBe(`/classes/${props.schoolClass.ulid}/results/estatistica/${period.ulid}`);
    });
});

// N2 (revisão crítica): «Consolidar este momento» diz o que faz, e nada se envia sem uma confirmação que
// diga a consequência.
describe('consolidar a pauta — palavra e confirmação', () => {
    it('o primeiro «Consolidar…» só abre a confirmação, que diz que fica uma fotografia imutável', async () => {
        formPost.mockReset();
        formTransform.mockReset();
        const wrapper = mount(Show, {
            props: {
                ...baseProps(),
                moment: 'final' as const,
                saveDefaults: {
                    period_ulid: 'period-1',
                    moment_label: '1.º Semestre',
                    moment_titles: ['Intercalar 1.º Semestre', '1.º Semestre'],
                    final_title: '1.º Semestre',
                    effective_at: '2026-12-04',
                    starts_on: '2026-09-14',
                    ends_on: '2027-01-29',
                },
            } as never,
        });

        await wrapper.get('[data-testid="open-consolidate"]').trigger('click');
        await wrapper.get('form').trigger('submit');

        const confirmation = wrapper.get('[data-testid="confirm-consolidate"]');
        expect(confirmation.text()).toContain('Consolidar «1.º Semestre»?');
        expect(confirmation.text()).toContain('fotografia imutável');
        expect(confirmation.text()).toContain('retificação, com motivo');
        expect(formTransform).not.toHaveBeenCalled();

        await wrapper.get('[data-testid="confirm-consolidate-yes"]').trigger('click');
        expect(formTransform).toHaveBeenCalledTimes(1);
    });
});

// N3 (revisão crítica): sem proposta gerada, o «Atribuir» diz-o — e onde se gera — em vez de «—» ao lado da
// apreciação que a pauta mostra.
describe('atribuir — proposta ainda não gerada', () => {
    it('diz «Ainda não gerada» e aponta para «Gerar / atualizar propostas»', async () => {
        const props = decidableProps();
        // Sem linha de classificação, mas com média: a proposta ainda não foi gerada.
        props.sheet.students[1].classification = null;
        props.sheet.students[1].overall = { ...props.sheet.students[1].overall, normalized_value: '62.000000' };
        const wrapper = mount(Show, { props, attachTo: document.body });
        const diogo = wrapper.findAll('tbody tr').find((row) => row.text().includes('Diogo Ferreira'))!;

        await diogo.findAll('button').find((button) => button.text() === 'Atribuir')!.trigger('click');
        await wrapper.vm.$nextTick();

        // Diálogos de testes anteriores podem ter ficado no body (teleport): lê-se o último aberto.
        const proposals = [...document.querySelectorAll('[data-testid="decision-proposal"]')];
        const missing = [...document.querySelectorAll('[data-testid="decision-proposal-missing"]')];
        expect(proposals.at(-1)?.textContent?.trim()).toBe('Ainda não gerada');
        expect(missing.at(-1)?.textContent).toContain('Gerar / atualizar propostas');
        wrapper.unmount();
    });

    // M1 (revisão da #498): sem média não há nada para propor — e não se manda gerar.
    it('sem média diz «Sem resultado para propor», sem mandar gerar nada', async () => {
        const props = decidableProps();
        props.sheet.students[1].classification = null;
        props.sheet.students[1].overall = { ...props.sheet.students[1].overall, normalized_value: null };
        const wrapper = mount(Show, { props, attachTo: document.body });
        const diogo = wrapper.findAll('tbody tr').find((row) => row.text().includes('Diogo Ferreira'))!;

        await diogo.findAll('button').find((button) => button.text() === 'Atribuir')!.trigger('click');
        await wrapper.vm.$nextTick();

        const proposals = [...document.querySelectorAll('[data-testid="decision-proposal"]')];
        expect(proposals.at(-1)?.textContent?.trim()).toBe('Sem resultado para propor');
        wrapper.unmount();
    });
});

// M3 (revisão da #498): a confirmação diz TODOS os momentos que a operação consolida, e volta ao princípio
// quando o formulário fecha; «Sim» respeita um momento já consolidado.
describe('consolidar — todos os momentos e a confirmação certa', () => {
    const lastUnit = (consolidated: string[] = []) => ({
        ...baseProps(),
        moment: 'final' as const,
        saveDefaults: {
            period_ulid: 'period-2',
            moment_label: 'Final do ano letivo 2026/2027',
            moment_titles: ['2.º Semestre', 'Final do ano letivo 2026/2027'],
            companion_titles: { 'Final do ano letivo 2026/2027': '2.º Semestre' },
            consolidated_titles: consolidated,
            effective_at: '2027-06-16',
            starts_on: '2027-02-01',
            ends_on: '2027-06-16',
        },
    });

    async function confirmationOf(props: ReturnType<typeof lastUnit>) {
        const wrapper = mount(Show, { props: props as never, attachTo: document.body });
        await wrapper.get('[data-testid="open-consolidate"]').trigger('click');

        return wrapper;
    }

    it('com a caixa marcada, nomeia «X» e «Y» e diz a consequência de cada um', async () => {
        const focus = vi.spyOn(HTMLButtonElement.prototype, 'focus');
        const wrapper = await confirmationOf(lastUnit());
        await wrapper.get('form').trigger('submit');
        await flushPromises();

        const panel = wrapper.get('[data-testid="confirm-consolidate"]');
        expect(panel.text()).toContain('Consolidar «Final do ano letivo 2026/2027» e «2.º Semestre»?');
        expect(panel.findAll('[data-testid="confirm-consolidate-moments"] li')).toHaveLength(2);
        expect(panel.classes()).toContain('bg-sky-50');
        // O botão que tinha o foco desaparece: o foco vai para «Sim, consolidar».
        expect(focus.mock.contexts).toContain(wrapper.get('[data-testid="confirm-consolidate-yes"]').element);
        focus.mockRestore();
        wrapper.unmount();
    });

    it('sem a caixa, só o momento escolhido', async () => {
        const wrapper = await confirmationOf(lastUnit());
        await wrapper.get('[data-testid="consolidate-also"] input').setValue(false);
        await wrapper.get('form').trigger('submit');

        expect(wrapper.findAll('[data-testid="confirm-consolidate-moments"] li')).toHaveLength(1);
        wrapper.unmount();
    });

    it('fechar o formulário apaga a confirmação', async () => {
        const wrapper = await confirmationOf(lastUnit());
        await wrapper.get('form').trigger('submit');
        await wrapper.get('[data-testid="open-consolidate"]').trigger('click');
        await wrapper.get('[data-testid="open-consolidate"]').trigger('click');

        expect(wrapper.find('[data-testid="confirm-consolidate"]').exists()).toBe(false);
        wrapper.unmount();
    });
});

describe('evaluation-sheets/Show — contraste dos cabeçalhos de domínio', () => {
    it('usa a cor do domínio com opacidade menor no tema escuro (axe color-contrast)', () => {
        const header = mount(Show, { props: baseProps() })
            .findAll('th')
            .find((candidate) => candidate.text() === 'Oralidade' && candidate.attributes('colspan') !== undefined)!;

        expect(header.attributes('style')).toContain('--domain-color: #DCEAFB');
        expect(header.classes()).toEqual(expect.arrayContaining(['bg-(--domain-color)/40', 'dark:bg-(--domain-color)/25']));
    });
});
