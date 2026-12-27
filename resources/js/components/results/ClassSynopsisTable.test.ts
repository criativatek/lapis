import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it } from 'vitest';
import { defineComponent, h } from 'vue';
import { ACCUMULATED, ACCUMULATED_LONG, CONTINUOUS } from '@/lib/readings';
import type { ScaleBand, Synopsis } from '@/lib/synopsis';
import ClassSynopsisTable from './ClassSynopsisTable.vue';

/**
 * AS DUAS LEITURAS DO ANO, no ecrã que as mostra juntas.
 *
 * A regra de produto que estes testes defendem: a **avaliação contínua** é o
 * indicador FORMAL — é dela que sai a proposta de nível — e o **desempenho
 * acumulado** é uma leitura complementar. Não se chamam o mesmo, não têm o mesmo
 * destaque, e as intercalares não entram na primeira.
 */

// `Link` é o único componente de `@inertiajs/vue3` que esta grelha usa, e é
// substituído por uma âncora no `mount` abaixo.

const bands: ScaleBand[] = [
    { code: '1', label: 'Muito Insuficiente', sequence: 1, is_negative: true },
    { code: '2', label: 'Insuficiente', sequence: 2, is_negative: true },
    { code: '3', label: 'Suficiente', sequence: 3, is_negative: false },
    { code: '4', label: 'Bom', sequence: 4, is_negative: false },
    { code: '5', label: 'Muito Bom', sequence: 5, is_negative: false },
];

function synopsis(): Synopsis {
    return {
        moments: [
            {
                key: 'p1-interim',
                period_id: 1,
                period_ulid: 'p1',
                period_label: '1.º Semestre',
                kind: 'interim',
                label: 'Intercalar 1.º Semestre',
                moment_label: 'Momento intercalar do 1.º Semestre',
                kind_label: 'Semestre',
                is_formal: false,
                source: 'none',
                snapshot: null,
            },
            {
                key: 'p1-final',
                period_id: 1,
                period_ulid: 'p1',
                period_label: '1.º Semestre',
                kind: 'final',
                label: '1.º Semestre',
                moment_label: 'Semestre — 1.º Semestre',
                kind_label: 'Semestre',
                is_formal: true,
                source: 'live',
                snapshot: null,
            },
        ],
        domains: [{ domain_id: 1, name: 'Leitura', sequence: 0, color: '#DCEAFB', weight_percent: '25.0000' }],
        students: [
            {
                enrollment_id: 10,
                enrollment_ulid: 'enr-1',
                class_number: 1,
                name: 'Carolina Nunes',
                moments: [
                    { moment_key: 'p1-interim', available: false, overall: null, domains: [], self_assessment: null, trend: null },
                    {
                        moment_key: 'p1-final',
                        available: true,
                        overall: {
                            normalized_value: '91.302083',
                            scale_value: '5',
                            has_coverage_warning: false,
                            current: {
                                origin: 'proposed',
                                code: '5',
                                label: 'Muito Bom',
                                text: '5',
                                sequence: 5,
                                is_negative: false,
                            },
                        },
                        domains: [
                            {
                                domain_id: 1,
                                available: true,
                                normalized_value: '91.302083',
                                proposed: { code: '5', label: 'Muito Bom' },
                                decided: null,
                                current: {
                                    origin: 'proposed',
                                    code: '5',
                                    label: 'Muito Bom',
                                    text: '5',
                                    sequence: 5,
                                    is_negative: false,
                                },
                                trend: null,
                                has_coverage_warning: false,
                                // O QUE A ALUNA DISSE SOBRE ESTE DOMÍNIO. Vive
                                // ao lado do que a prova diz, e não entra em
                                // cálculo nenhum.
                                self_assessment: { code: '3', label: 'Suficiente', sequence: 3, is_negative: false },
                            },
                        ],
                        self_assessment: null,
                        trend: null,
                    },
                ],
                continuous: {
                    units: [],
                    counted_units: 2,
                    normalized_value: '89.4010415000',
                    proposal: { value: '4', state: 'resolved', is_percentage: false },
                    level: { code: '4', label: 'Bom', sequence: 4, is_negative: false },
                    decision: null,
                },
                // A mesma leitura, domínio a domínio. Esta grelha não a mostra —
                // quem a mostra é a vista «Por domínio» —, mas ela viaja no
                // mesmo modelo de leitura.
                continuous_domains: {
                    1: {
                        units: [],
                        counted_units: 2,
                        normalized_value: '62.4234690000',
                        proposal: { value: '3', state: 'resolved', is_percentage: false },
                        level: { code: '3', label: 'Suficiente', sequence: 3, is_negative: false },
                        decision: null,
                    },
                },
                elements: [],
            },
        ],
        continuous: {
            units: [
                { period_id: 1, label: '1.º Semestre', kind_label: 'Semestre', weight_percent: '1' },
                { period_id: 2, label: '2.º Semestre', kind_label: 'Semestre', weight_percent: '1' },
            ],
            // Peso 1 nas duas unidades é a IGUALDADE POR OMISSÃO, e não uma
            // declaração da escola. A distinção existe porque o ecrã escreve
            // frases diferentes num caso e no outro.
            weights_declared: false,
        },
        elements: [],
        periods: [{ id: 1, ulid: 'p1', label: '1.º Semestre', kind_label: 'Semestre', sequence: 1 }],
    };
}

const wrappers: ReturnType<typeof mount>[] = [];

function render(showQuantitative = true, data: Synopsis = synopsis()) {
    const wrapper = mount(ClassSynopsisTable, {
        props: {
            classUlid: 'class-1',
            scaleBands: bands,
            canViewStudentProgress: true,
            showQuantitative,
            synopsis: data,
        },
        global: {
            stubs: {
                Link: defineComponent({
                    inheritAttrs: false,
                    setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
                }),
            },
        },
    });

    wrappers.push(wrapper);

    return wrapper;
}

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

describe('as duas leituras do ano', () => {
    it('chama a coluna formal pelo nome canónico, e nunca «Acumulado»', () => {
        const header = render().find('thead').text();

        expect(header).toContain('Leitura anual');
        expect(header.toLowerCase()).toContain(CONTINUOUS.toLowerCase());
        // «Acumulado» sozinho deixou de bastar a partir do momento em que as
        // duas leituras aparecem no mesmo produto.
        expect(header).not.toContain('Acumulado');
        expect(header).not.toContain(ACCUMULATED);
        expect(header).not.toContain(ACCUMULATED_LONG);
    });

    it('explica a coluna formal sem depender de quem lê saber a regra', () => {
        const column = render().find('thead th[scope=colgroup]:last-of-type');

        const explanation = column.attributes('title') ?? '';

        expect(explanation).toContain('Média dos resultados formais');
        // A frase diz o que fica de fora, que é a metade da regra que se perde.
        expect(explanation).toContain('intercalares não entram');
        // E nomeia as unidades desta turma, para não ficar genérica.
        expect(explanation).toContain('1.º Semestre e 2.º Semestre');
        // A explicação chega a quem não usa rato.
        expect(column.attributes('aria-label')).toBe(explanation);
    });

    it('dá à coluna formal um destaque que nenhum momento tem', () => {
        const wrapper = render();
        const headers = wrapper.findAll('thead th[scope=colgroup]');
        const formal = headers[headers.length - 1];

        // O azul do produto fica reservado ao indicador formal; os momentos —
        // o caminho — ficam em tons neutros. Se partilhassem a tinta, as duas
        // coisas teriam o mesmo peso e a hierarquia deixaria de existir.
        expect(formal.classes().join(' ')).toContain('bg-primary/15');

        headers.slice(0, -1).forEach((moment) => {
            expect(moment.classes().join(' ')).not.toContain('bg-primary');
        });
    });

    it('a proposta que mostra é a da média contínua, e diz de onde vem', () => {
        const row = render().find('tbody tr');
        const proposal = row.findAll('td').find((cell) => cell.text().trim() === '4');

        expect(proposal).toBeDefined();
        expect(proposal!.find('span').attributes('title')).toContain('Proposta do Lapispro para a avaliação contínua');
    });

    it('a autoavaliação diz-se por extenso, e não em código', async () => {
        const wrapper = render();

        // O detalhe por domínio abre-se pelo cabeçalho do momento FORMAL, que é
        // o segundo da cronologia: primeiro o intercalar, depois o que fecha.
        const header = wrapper.findAll('thead button')[1];
        expect(header).toBeDefined();
        await header.trigger('click');

        const marker = wrapper.find('sup');

        // «A3» OBRIGAVA A DECIFRAR: o «A» podia ser um nível, uma alínea ou um
        // aviso, e a legenda que o explicava está no fundo da página, longe de
        // quem está a ler a célula. «Auto 3» diz-se sozinho.
        expect(marker.text()).toBe('Auto 3');
        expect(marker.text()).not.toBe('A3');

        // E A ABREVIATURA NUNCA É A ÚNICA INFORMAÇÃO (§25): a frase inteira,
        // com o domínio e a menção, vai no texto acessível.
        expect(marker.attributes('aria-label')).toContain('Autoavaliação do aluno');
        expect(marker.attributes('aria-label')).toContain('Suficiente');
    });

    it('um momento intercalar por guardar não inventa números', () => {
        const row = render().find('tbody tr');

        expect(row.text()).toContain('—');
        // E a coluna formal continua a ter a sua média, que não depende dele.
        expect(row.text()).toContain('89,4 %');
    });
});

describe('ClassSynopsisTable — autoavaliação com critérios anteriores', () => {
    const criteria = 'Avaliação final · versão 1 · Percentagem (0 a 100)';

    // O detalhe por domínio abre-se pelo cabeçalho do momento formal.
    async function mountTable(data: Synopsis) {
        const wrapper = render(true, data);

        await wrapper.findAll('thead button')[1]!.trigger('click');

        return wrapper;
    }

    function withSelfAssessment(reading: Record<string, unknown>) {
        const data = synopsis();
        data.students[0]!.moments[1]!.domains[0]!.self_assessment = reading as never;

        return data;
    }

    it('marca «(ant.)» e explica-a numa legenda quando a resposta tem critérios anteriores', async () => {
        const wrapper = await mountTable(withSelfAssessment({ code: '70', label: '70%', display: '70%', sequence: null, is_negative: false, scale: 'Percentagem (0 a 100)', previous_criteria: true, criteria, earlier: false }));

        const mark = wrapper.get('sup[data-test="self-assessment-value"]');

        expect(mark.text()).toBe('Auto 70% (ant.)');
        expect(mark.attributes('aria-label')).toContain(`respondida com critérios anteriores: ${criteria}`);
        expect(wrapper.get('[data-test="self-assessment-legend"]').text()).toContain('(ant.) — autoavaliação respondida com critérios anteriores');
    });

    it('trata uma proposta anterior como tal', async () => {
        const wrapper = await mountTable(withSelfAssessment({ code: '4', label: 'Bom', display: '4', sequence: 4, is_negative: false, previous_criteria: false, earlier: true }));

        expect(wrapper.get('sup[data-test="self-assessment-value"]').text()).toBe('Auto 4 (ant.)');
        expect(wrapper.get('sup[data-test="self-assessment-value"]').attributes('aria-label')).toContain('A nova autoavaliação não tem proposta global');
    });

    it('não mostra marca nem legenda quando a resposta é dos critérios atuais ou não tem display (pauta antiga)', async () => {
        const wrapper = await mountTable(withSelfAssessment({ code: '3', label: 'Suficiente', sequence: 3, is_negative: false }));

        expect(wrapper.get('sup[data-test="self-assessment-value"]').text()).toBe('Auto 3');
        expect(wrapper.find('[data-test="self-assessment-legend"]').exists()).toBe(false);
    });
});

describe('ClassSynopsisTable — domínio retirado da versão atual (9.6)', () => {
    function withRemovedDomain(): Synopsis {
        const data = synopsis();
        data.elements = [
            {
                instrument_id: 7,
                ulid: 'e7',
                title: 'Ficha de atitudes',
                type: null,
                purpose_label: 'Formativa',
                applied_on: '2026-10-05',
                academic_period_id: 1,
                status_label: 'Corrigido',
                counts_toward_classification: true,
                weight: null,
                total_points: '20',
                domains: [{ domain_id: 99, name: 'Atitudes — versão 1 do perfil; fora do cálculo do período' }],
            },
        ];
        data.students[0].elements = [
            {
                instrument_id: 7,
                applicable: true,
                normalized_value: null,
                state_label: 'Realizado',
                level: null,
                removed_domains: [{ domain_id: 99, name: 'Atitudes — versão 1 do perfil; fora do cálculo do período', points_earned: '17.0000', points_possible: '20.0000', normalized_value: '85.000000' }],
            },
        ];

        return data;
    }

    it('mostra os pontos e a percentagem registados, marcados como fora do cálculo do período, e nenhum nível', async () => {
        const wrapper = render(true, withRemovedDomain());
        await wrapper.get('button[aria-label^="Abrir os elementos de avaliação"]').trigger('click');

        const reading = wrapper.get('[data-testid="removed-domain-reading"]');

        expect(reading.text()).toContain('fora do cálculo do período');
        expect(reading.text().replace(/\s/g, ' ')).toContain('17/20 pts · 85,0 %');
    });

    it('sem a coluna dos números, os pontos continuam à vista', async () => {
        const wrapper = render(false, withRemovedDomain());
        await wrapper.get('button[aria-label^="Abrir os elementos de avaliação"]').trigger('click');

        expect(wrapper.get('[data-testid="removed-domain-reading"]').text()).toContain('17/20 pts');
        expect(wrapper.get('[data-testid="removed-domain-reading"]').text()).not.toContain('%');
    });
});

describe('a intercalar guardada com a exportação para o Inovar', () => {
    function withInovarInterim(origin: 'snapshot' | 'inovar_export'): Synopsis {
        const data = synopsis();
        data.moments[0] = {
            ...data.moments[0],
            source: 'snapshot',
            snapshot: { ulid: 's1', moment_label: 'Momento intercalar', effective_at: '2026-11-20', kept_at: '2026-11-21', origin },
        };

        return data;
    }

    it('diz de onde veio, sem deixar de ser uma fotografia informativa', () => {
        const wrapper = render(true, withInovarInterim('inovar_export'));

        expect(wrapper.get('[data-testid="moment-origin"]').text()).toBe('guardada com a exportação para o Inovar');
        expect(wrapper.get('button[aria-label*="Não entra na avaliação contínua"]').attributes('title')).toContain('guardada com a exportação para o Inovar');
    });

    it('a fotografia do próprio produto não leva a etiqueta', () => {
        const wrapper = render(true, withInovarInterim('snapshot'));

        expect(wrapper.find('[data-testid="moment-origin"]').exists()).toBe(false);
    });
});

describe('o momento formal exportado para o Inovar', () => {
    function withExports(formal: Synopsis['moments'][number]['inovar_export'], interimOrigin?: 'snapshot' | 'inovar_export'): Synopsis {
        const data = synopsis();
        data.moments[0] = {
            ...data.moments[0],
            source: 'snapshot',
            snapshot: { ulid: 's1', moment_label: 'Momento intercalar', effective_at: '2026-11-20', kept_at: '2026-11-21', origin: interimOrigin ?? 'snapshot' },
            inovar_export: interimOrigin === 'inovar_export' ? { ulid: 'x0', exported_at: '2026-11-21', effective_at: '2026-11-20' } : null,
        };
        // Mesmo com uma fotografia da origem «inovar_export», o formal é VIVO.
        data.moments[1] = {
            ...data.moments[1],
            source: 'live',
            snapshot: formal ? { ulid: 's2', moment_label: 'Final', effective_at: '2027-01-26', kept_at: formal.exported_at, origin: 'inovar_export' } : null,
            inovar_export: formal,
        };

        return data;
    }

    const exported = { ulid: 'x1', exported_at: '2027-01-27', effective_at: '2027-01-26' };

    it('diz «valores atuais · exportada a …» e nunca «guardada»', () => {
        const wrapper = render(true, withExports(exported));

        expect(wrapper.get('[data-testid="moment-export"]').text()).toBe('valores atuais · exportada a 27/01/2027');
        expect(wrapper.find('[data-testid="moment-origin"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('guardada com a exportação');
    });

    it('o título do formal explica que os valores podem ter mudado depois', () => {
        const wrapper = render(true, withExports(exported));
        const title = wrapper.get('button[aria-label*="resultado formal"]').attributes('title');

        expect(title).toContain('Exportada para o Inovar a 27/01/2027');
        expect(title).toContain('podem ter mudado depois');
    });

    it('sem exportação, o formal não leva rótulo nenhum', () => {
        const wrapper = render(true, withExports(null));

        expect(wrapper.find('[data-testid="moment-export"]').exists()).toBe(false);
    });

    it('o intercalar mantém o rótulo «guardada com a exportação» e não o dos valores atuais', () => {
        const wrapper = render(true, withExports(null, 'inovar_export'));

        expect(wrapper.get('[data-testid="moment-origin"]').text()).toBe('guardada com a exportação para o Inovar');
        expect(wrapper.find('[data-testid="moment-export"]').exists()).toBe(false);
    });
});
