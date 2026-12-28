import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { SelfAssessmentReading } from '@/lib/selfAssessmentReading';
import Show from './Show.vue';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { get: vi.fn(), post: vi.fn() },
    usePage: () => ({ props: { errors: {}, ...page.props } }),
    useForm: (data: Record<string, unknown>) => reactive({ ...data, errors: {}, processing: false, clearErrors: vi.fn(), transform: vi.fn(), post: vi.fn() }),
}));

/**
 * A coluna «Autoavaliação» de Resultados: o valor que o aluno propôs, na escala em
 * que o propôs. Uma leitura de outros critérios nunca toma a cor da escala de hoje.
 */

const criteria = 'Avaliação final · versão 1 · Percentagem (0 a 100)';

function mountWith(selfAssessment: SelfAssessmentReading, classification: Record<string, unknown> | null = null) {
    return mount(Show, {
        props: {
            schoolClass: { ulid: 'cls-1', label: '7.º A', subject: 'Português', has_profile: true, scale_name: 'Escala 1 a 5' },
            periods: [{ ulid: 'per-1', label: '1.º Semestre', selected: true }],
            domains: [],
            weightedAverageLabel: 'Média Ponderada',
            isFirstPeriod: true,
            scaleBands: [
                { label: 'Fraco', sequence: 1, is_negative: true },
                { label: 'Bom', sequence: 2, is_negative: false },
                { label: 'Muito Bom', sequence: 3, is_negative: false },
            ],
            decision: { label: 'Nível atribuído', classifies_by_level: true, levels: [], min_value: null, max_value: null },
            ai: { available: false, reason: 'plan', has_enough_evidence: true, minimum_students: 3, action: '/x' },
            aiAnalysis: null,
            aiAnalysisError: null,
            rows: [
                {
                    enrollment_ulid: 'enr-1',
                    name: 'Carolina Nunes',
                    photo_url: null,
                    class_number: 1,
                    overall: '78.000000',
                    proposal: { value: '4', state: 'resolved', is_percentage: false },
                    has_value: true,
                    coverage_warning: false,
                    coverage: { absences: [], no_elements: false, excluded_domain_ids: [] },
                    domains: [],
                    evolution: null,
                    accumulated: null,
                    self_assessment: selfAssessment,
                    classification: classification as never,
                },
            ],
        },
    });
}

describe('results/Show — autoavaliação', () => {
    it('mostra o valor do aluno com a cor da banda quando é dos critérios atuais, sem legenda', () => {
        const wrapper = mountWith({ code: '3', label: 'Muito Bom', display: '3', sequence: 3, is_negative: false, previous_criteria: false, earlier: false });
        const value = wrapper.get('[data-test="self-assessment-value"]');

        expect(value.text()).toBe('3');
        expect(value.classes().join(' ')).toContain('emerald');
        expect(wrapper.find('[data-test="self-assessment-legend"]').exists()).toBe(false);
    });

    it('marca «(ant.)», não dá cor e explica a marca quando foi respondida com critérios anteriores', () => {
        const wrapper = mountWith({ code: '70', label: '70%', display: '70%', sequence: null, is_negative: false, scale: 'Percentagem (0 a 100)', previous_criteria: true, criteria, earlier: false });
        const value = wrapper.get('[data-test="self-assessment-value"]');

        expect(value.text()).toBe('70% (ant.)');
        expect(value.attributes('aria-label')).toBe(`Autoavaliação do aluno: 70% (Percentagem (0 a 100)) — respondida com critérios anteriores: ${criteria}`);
        expect(value.classes().join(' ')).not.toMatch(/emerald|red-|blue-|amber-/);
        expect(wrapper.get('[data-test="self-assessment-legend"]').text()).toContain('(ant.) — ');
    });

    it('marca como anterior a proposta de uma autoavaliação anterior, mesmo na escala de hoje', () => {
        const wrapper = mountWith({ code: '3', label: 'Muito Bom', display: '3', sequence: 3, is_negative: false, previous_criteria: false, criteria: null, earlier: true });
        const value = wrapper.get('[data-test="self-assessment-value"]');

        expect(value.text()).toBe('3 (ant.)');
        expect(value.attributes('aria-label')).toContain('A nova autoavaliação não tem proposta global. Proposta anterior: 3');
        expect(value.classes().join(' ')).not.toContain('emerald');
    });

    it('escreve «—» quando o aluno não respondeu', () => {
        const wrapper = mountWith(null);

        expect(wrapper.find('[data-test="self-assessment-value"]').exists()).toBe(false);
        expect(wrapper.find('td span[title="O aluno não respondeu à autoavaliação global deste período."]').text()).toBe('—');
    });
});

describe('results/Show — ligações à pauta e às classificações (E11)', () => {
    it('liga ao mesmo período na Pauta e nas Classificações', () => {
        const wrapper = mountWith(null);

        expect(wrapper.find('[data-test="link-pauta"]').attributes('href')).toBe('/classes/cls-1/pauta-avaliacao/per-1');
        expect(wrapper.find('a[href="/classes/cls-1/classifications/per-1"]').exists()).toBe(true);
    });

    it('liga ao panorama dos registos da turma', () => {
        const link = mountWith(null).find('[data-test="link-records"]');

        expect(link.attributes('href')).toBe('/records?tab=panorama&class=cls-1');
        expect(link.text()).toContain('Registos da turma');
    });
});

describe('results/Show — «Usar proposta» só a quem pode avaliar', () => {
    const proposed = { ulid: 'c1', status: 'proposed', can_confirm: true, can_change: true, decision: null };

    it('oferece «Usar proposta» quando se pode avaliar', () => {
        page.props = {};

        expect(mountWith(null, proposed).find('button[title="Adotar a proposta do Lapispro"]').exists()).toBe(true);
    });

    it('não a oferece a quem só consulta (observador, turma arquivada)', () => {
        page.props = { classAccess: { ulid: 'cls-1', observer: true, archived: false, canUpdate: false, canManageRoster: false, canAssess: false, canWriteRecords: false, canRestore: false } };

        expect(mountWith(null, proposed).find('button[title="Adotar a proposta do Lapispro"]').exists()).toBe(false);
        page.props = {};
    });
});

describe('results/Show — a última unidade do ano diz-se', () => {
    function mountFinal(isFinalUnit: boolean, stale = false, proposalFromContinuous = false) {
        return mount(Show, {
            props: {
                schoolClass: { ulid: 'cls-1', label: '7.º A', subject: 'Português', has_profile: true, scale_name: 'Escala 1 a 5' },
                periods: [
                    { ulid: 'per-1', label: '1.º Semestre', selected: false },
                    { ulid: 'per-2', label: '2.º Semestre', selected: true },
                ],
                domains: [],
                weightedAverageLabel: 'Média Ponderada',
                isFirstPeriod: false,
                isFinalUnit,
                proposalFromContinuous,
                scaleBands: [{ label: 'Bom', sequence: 2, is_negative: false }],
                decision: { label: 'Nível atribuído', classifies_by_level: true, levels: [], min_value: null, max_value: null },
                ai: { available: false, reason: 'plan', has_enough_evidence: true, minimum_students: 3, action: '/x' },
                aiAnalysis: null,
                aiAnalysisError: null,
                rows: [
                    {
                        enrollment_ulid: 'enr-1',
                        name: 'Carolina Nunes',
                        photo_url: null,
                        class_number: 1,
                        overall: '25.000000',
                        proposal: { value: '3', state: 'resolved', is_percentage: false },
                        proposal_is_stale: stale,
                        has_value: true,
                        coverage_warning: false,
                        coverage: { absences: [], no_elements: false, excluded_domain_ids: [] },
                        domains: [],
                        evolution: null,
                        accumulated: null,
                        self_assessment: null,
                        classification: { ulid: 'c1', status: 'proposed', can_confirm: true, can_change: true, is_published: false, proposed: null, final: null, differs_from_proposal: false },
                    },
                ],
            },
        });
    }

    it('na última unidade chama «Proposta calculada» e «Classificação final», e explica a origem da proposta', () => {
        page.props = {};
        const wrapper = mountFinal(true);
        const headers = wrapper.findAll('th').map((th) => th.text());

        expect(headers).toContain('Proposta calculada');
        expect(headers).toContain('Classificação final');
        expect(headers).not.toContain('Proposta');

        const notice = wrapper.get('[data-test="final-unit-notice"]').text();

        expect(notice).toContain('última unidade do ano');
        expect(notice).toContain('avaliação contínua do ano');
        expect(wrapper.get('[data-test="final-unit-help"]').attributes('href')).toContain('assessment.continuity');
    });

    it('a legenda da última unidade já não diz que a proposta é só o resultado do período', () => {
        page.props = {};
        const legend = mountFinal(true).text();

        expect(legend).toContain('avaliação contínua do ano');
        expect(legend).not.toContain('Proposta traduz esse resultado');
    });

    it('nas outras unidades nada muda: «Proposta», «Nível atribuído» e sem caixa', () => {
        page.props = {};
        const wrapper = mountFinal(false);
        const headers = wrapper.findAll('th').map((th) => th.text());

        expect(headers).toContain('Proposta');
        expect(headers).toContain('Nível atribuído');
        expect(wrapper.find('[data-test="final-unit-notice"]').exists()).toBe(false);
    });

    it('numa unidade intermédia com unidade anterior a proposta também vem da avaliação contínua até ela', () => {
        page.props = {};
        const wrapper = mountFinal(false, false, true);
        const headers = wrapper.findAll('th').map((th) => th.text());

        expect(headers).toContain('Proposta calculada');
        expect(headers).toContain('Nível atribuído');
        expect(headers).not.toContain('Classificação final');

        const notice = wrapper.get('[data-test="final-unit-notice"]').text();

        expect(notice).toContain('Proposta calculada a partir da avaliação contínua até ao 2.º Semestre');
        expect(notice).not.toContain('última unidade do ano');
        expect(wrapper.text()).toContain('avaliação contínua até este período');
    });

    it('numa unidade intermédia a proposta desatualizada diz porquê', () => {
        page.props = {};
        const title = mountFinal(false, true, true).get('[data-test="stale-proposal"]').attributes('title');

        expect(title).toContain('A proposta passou a resultar da avaliação contínua até este período');
        expect(mountFinal(true, true, true).get('[data-test="stale-proposal"]').attributes('title')).not.toContain('passou a resultar');
    });

    it('avisa que a proposta guardada está desatualizada, antes de «Usar proposta»', () => {
        page.props = {};

        expect(mountFinal(true, true).get('[data-test="stale-proposal"]').text()).toContain('Desatualizada');
        expect(mountFinal(true, false).find('[data-test="stale-proposal"]').exists()).toBe(false);
    });
});

describe('results/Show — vazio com o passo seguinte', () => {
    it('sem alunos, encaminha para a turma', async () => {
        const wrapper = mountWith({ code: '3', label: 'Bom', display: '3', sequence: 2, is_negative: false, previous_criteria: false, earlier: false });
        await wrapper.setProps({ rows: [] });

        expect(wrapper.get('[data-test="class-reading-empty"] a').attributes('href')).toBe('/classes/cls-1');
    });
});

// D-6 (DEC-RESP-20261225-L): a grelha de Resultados diz «Faltou» como a Pauta e o Quadro Síntese; o número
// fica o do motor.
describe('results/Show — «Faltou»', () => {
    const selfAssessment = { code: '3', label: 'Muito Bom', display: '3', sequence: 3, is_negative: false, previous_criteria: false, earlier: false } as SelfAssessmentReading;

    async function withRow(row: Record<string, unknown>) {
        page.props = {};
        const wrapper = mountWith(selfAssessment);
        const base = (wrapper.props('rows') as Record<string, unknown>[])[0];
        await wrapper.setProps({ domains: [{ id: 7, name: 'Leitura' }], rows: [{ ...base, ...row }] as never });

        return wrapper;
    }

    it('com as faltas a contar como zero diz «Faltou · 0%», no global e no domínio', async () => {
        const wrapper = await withRow({
            overall: '0.000000',
            full_absence: 'absent',
            domains: [{ domain_id: 7, value: '0.000000', full_absence: 'absent', warning: false, coverage: { absences: [], no_elements: false, excluded_domain_ids: [] }, evolution: null }],
        });

        expect(wrapper.get('[data-testid="overall-value"]').text()).toBe('Faltou · 0,0%');
        expect(wrapper.get('tbody tr').text()).toContain('Faltou · 0,0%');
    });

    it('sem as faltas a contar diz só «Faltou», e não «—»', async () => {
        const wrapper = await withRow({ overall: null, has_value: false, full_absence: 'absent_justified', domains: [] });

        expect(wrapper.get('[data-testid="overall-value"]').text()).toBe('Faltou');
    });

    it('quem não faltou fica como estava', async () => {
        const wrapper = await withRow({});

        expect(wrapper.get('[data-testid="overall-value"]').text()).toBe('78,0%');
    });
});

describe('results/Show — quem faltou a tudo (D-6)', () => {
    it('diz «Faltou · 0,0%» na Média Ponderada e nos domínios, sem mudar o número', async () => {
        const wrapper = mountWith(null as never);
        const [row] = wrapper.props('rows') as Array<Record<string, unknown>>;

        await wrapper.setProps({
            domains: [{ id: 7, name: 'Leitura' }],
            rows: [
                {
                    ...row,
                    overall: '0.000000',
                    full_absence: 'absent',
                    domains: [{ domain_id: 7, value: '0.000000', full_absence: 'absent', warning: false, coverage: { absences: [], no_elements: false, excluded_domain_ids: [] }, evolution: null }],
                },
            ] as never,
        });

        const cells = wrapper.findAll('tbody td').map((cell) => cell.text());
        expect(cells.filter((text) => text.includes('Faltou · 0,0%'))).toHaveLength(2);
    });

    it('com as faltas excluídas, diz «Faltou» em vez de um traço mudo', async () => {
        const wrapper = mountWith(null as never);
        const [row] = wrapper.props('rows') as Array<Record<string, unknown>>;

        await wrapper.setProps({ rows: [{ ...row, overall: null, has_value: false, full_absence: 'absent_justified' }] as never });

        expect(wrapper.find('tbody').text()).toContain('Faltou');
    });
});

describe('results/Show — via pessoal de IA', () => {
    it('diz o motivo pessoal em vez de «não está configurada»', () => {
        const wrapper = mount(Show, {
            props: {
                schoolClass: { ulid: 'cls-1', label: '7.º A', subject: 'Português', has_profile: true, scale_name: 'Escala 1 a 5' },
                periods: [{ ulid: 'per-1', label: '1.º Semestre', selected: true }],
                domains: [],
                weightedAverageLabel: 'Média Ponderada',
                isFirstPeriod: true,
                scaleBands: [],
                decision: { label: 'Nível atribuído', classifies_by_level: true, levels: [], min_value: null, max_value: null },
                ai: { available: false, reason: 'personal_preference_unavailable', has_enough_evidence: true, minimum_students: 3, action: '/x' },
                aiAnalysis: null,
                aiAnalysisError: null,
                rows: [
                    {
                        enrollment_ulid: 'enr-1',
                        name: 'Carolina Nunes',
                        photo_url: null,
                        class_number: 1,
                        overall: '78.000000',
                        proposal: { value: '4', state: 'resolved', is_percentage: false },
                        has_value: true,
                        coverage_warning: false,
                        coverage: { absences: [], no_elements: false, excluded_domain_ids: [] },
                        domains: [],
                        evolution: null,
                        accumulated: null,
                        self_assessment: null,
                        classification: null,
                    },
                ],
            },
        });

        expect(wrapper.text()).toContain('A sua preferência é usar a sua conta OpenRouter');
        expect(wrapper.text()).not.toContain('não está configurada nesta instalação');
    });
});

