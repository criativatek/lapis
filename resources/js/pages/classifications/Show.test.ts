import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import type { RectificationState } from '@/lib/rectification';
import type { SelfAssessmentReading } from '@/lib/selfAssessmentReading';
import Show from './Show.vue';

const routerPost = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { get: vi.fn(), post: routerPost },
    usePage: () => ({ props: { errors: {} } }),
    useForm: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            errors: {},
            processing: false,
            clearErrors: vi.fn(),
            transform: vi.fn(),
            post: vi.fn(),
        }),
}));

/**
 * «Nível atribuído» — a decisão escrita só como valor lê-se na escala em que foi
 * tomada.
 *
 * O caso de produção: uma turma passou de «Percentagem (0 a 100)» a «Escala 1 a
 * 5», e a única decisão publicada é um 65. Aparecia «65» numa coluna de nível.
 * É 65 %, e diz-se de que escala veio. Os outros casos não mudam: um nível é o
 * seu código, um valor em escala de intervalo é o número, sem «%».
 */

type DecisionOverrides = {
    code: string;
    label: string | null;
    scale_level_id: number | null;
    is_percentage?: boolean;
    scale_name?: string | null;
};

function mountWith(decision: DecisionOverrides | null, classifiesByLevel: boolean) {
    return mount(Show, {
        props: {
            schoolClass: {
                ulid: 'cls-1',
                label: '7.º A',
                subject: 'Português',
                has_profile: true,
                scale_name: classifiesByLevel ? 'Escala 1 a 5' : 'Escala 0 a 20',
                decision_label: classifiesByLevel ? 'Nível atribuído' : 'Classificação atribuída',
                classifies_by_level: classifiesByLevel,
                levels: [],
                min_value: null,
                max_value: null,
            },
            periods: [{ ulid: 'per-1', label: '1.º Semestre', selected: true }],
            rows: [
                {
                    enrollment_ulid: 'enr-1',
                    name: 'Carolina Nunes',
                    photo_url: null,
                    class_number: 1,
                    weighted_average: '78.000000',
                    self_assessment: null,
                    classification: {
                        ulid: 'cla-1',
                        status: 'published',
                        status_label: 'Publicada',
                        proposal: { value: '4', state: 'resolved', is_percentage: false },
                        proposed_scale_level_id: 4,
                        decision,
                        overridden: false,
                        observation: null,
                        can_confirm: false,
                        can_change: false,
                        is_published: true,
                    },
                },
            ],
        },
    });
}

function decisionCell(wrapper: ReturnType<typeof mountWith>) {
    const cell = wrapper.find('span.ink-settle');

    expect(cell.exists()).toBe(true);

    return cell;
}

describe('classifications/Show — a média do período', () => {
    it('lê-se com vírgula e truncada a uma casa, nunca com ponto', () => {
        const wrapper = mountWith(null, true);

        expect(wrapper.text()).toContain('78,0%');
        expect(wrapper.text()).not.toContain('78.0%');
    });
});

describe('classifications/Show — a decisão lê-se na escala em que foi tomada', () => {
    it('um valor decidido em percentagem lê-se «65%» e nunca «65» numa coluna de nível', () => {
        const wrapper = mountWith(
            { code: '65.000', label: null, scale_level_id: null, is_percentage: true, scale_name: 'Percentagem (0 a 100)' },
            true,
        );

        const cell = decisionCell(wrapper);

        expect(cell.text()).toBe('65%');
        expect(cell.text()).not.toBe('65');
        expect(cell.text()).not.toContain('65.000');
    });

    it('diz de que escala veio quando difere da da turma hoje', () => {
        const wrapper = mountWith(
            { code: '65.000', label: null, scale_level_id: null, is_percentage: true, scale_name: 'Percentagem (0 a 100)' },
            true,
        );

        expect(decisionCell(wrapper).attributes('title')).toBe(
            '65% — Decidida na escala «Percentagem (0 a 100)» (versão anterior do perfil)',
        );
    });

    it('uma turma que nunca migrou lê 65 % sem nota de escala', () => {
        const wrapper = mountWith({ code: '65.000', label: null, scale_level_id: null, is_percentage: true, scale_name: null }, false);

        const cell = decisionCell(wrapper);

        expect(cell.text()).toBe('65%');
        expect(cell.attributes('title')).toBe('65%');
    });

    it('um valor numa escala de intervalo continua a ser só o número, sem «%»', () => {
        const wrapper = mountWith({ code: '16.000', label: null, scale_level_id: null, is_percentage: false, scale_name: null }, false);

        const cell = decisionCell(wrapper);

        expect(cell.text()).toBe('16');
        expect(cell.text()).not.toContain('%');
        expect(cell.attributes('title')).toBe('16');
    });

    it('um nível continua a ser o seu código, com a menção no título', () => {
        const wrapper = mountWith({ code: '4', label: 'Bom', scale_level_id: 4, is_percentage: false, scale_name: null }, true);

        const cell = decisionCell(wrapper);

        expect(cell.text()).toBe('4');
        expect(cell.attributes('title')).toBe('4 — Bom');
    });

    it('um payload sem as chaves novas (servidor antigo) lê-se como antes', () => {
        const wrapper = mountWith({ code: '16.000', label: null, scale_level_id: null }, false);

        expect(decisionCell(wrapper).text()).toBe('16');
    });
});

describe('classifications/Show — autoavaliação com critérios anteriores', () => {
    function mountWithSelfAssessment(selfAssessment: SelfAssessmentReading) {
        return mount(Show, {
            props: {
                schoolClass: { ulid: 'cls-1', label: '7.º A', subject: 'Português', has_profile: true, scale_name: 'Escala 1 a 5', decision_label: 'Nível atribuído', classifies_by_level: true, levels: [], min_value: null, max_value: null },
                periods: [{ ulid: 'per-1', label: '1.º Semestre', selected: true }],
                rows: [{ enrollment_ulid: 'enr-1', name: 'Carolina Nunes', photo_url: null, class_number: 1, weighted_average: '78.000000', self_assessment: selfAssessment, classification: null }],
            },
        });
    }

    it('marca «(ant.)» e explica a marca', () => {
        const wrapper = mountWithSelfAssessment({ code: '70', label: '70%', display: '70%', sequence: null, is_negative: false, scale: 'Percentagem (0 a 100)', previous_criteria: true, criteria: 'Avaliação final · versão 1 · Percentagem (0 a 100)', earlier: false });

        expect(wrapper.get('[data-test="self-assessment-value"]').text()).toBe('70% (ant.)');
        expect(wrapper.get('[data-test="self-assessment-legend"]').text()).toContain('critérios anteriores');
    });

    it('não põe legenda numa resposta dos critérios atuais', () => {
        const wrapper = mountWithSelfAssessment({ code: '4', label: 'Bom', sequence: 4, is_negative: false });

        expect(wrapper.get('[data-test="self-assessment-value"]').text()).toBe('4');
        expect(wrapper.find('[data-test="self-assessment-legend"]').exists()).toBe(false);
    });
});

describe('classifications/Show — retificar uma classificação publicada', () => {
    function mountPublished(rectification: RectificationState | null, rectificationReasons = [{ value: 'entry_error', label: 'Erro de lançamento', requires_note: false }]) {
        return mount(Show, {
            props: {
                schoolClass: { ulid: 'cls-1', label: '7.º A', subject: 'Português', has_profile: true, scale_name: 'Escala 1 a 5', decision_label: 'Nível atribuído', classifies_by_level: true, levels: [{ id: 4, code: '4', label: 'Bom' }], min_value: null, max_value: null },
                periods: [{ ulid: 'per-1', label: '1.º Semestre', selected: true }],
                rectificationReasons,
                rows: [
                    {
                        enrollment_ulid: 'enr-1',
                        name: 'Carolina Nunes',
                        photo_url: null,
                        class_number: 1,
                        weighted_average: '78.000000',
                        self_assessment: null,
                        classification: {
                            ulid: 'cla-1',
                            status: 'published',
                            status_label: 'Publicada',
                            proposal: { value: '4', state: 'resolved', is_percentage: false },
                            proposed_scale_level_id: 4,
                            decision: { code: '4', label: 'Bom', scale_level_id: 4, is_percentage: false, scale_name: null },
                            overridden: false,
                            observation: null,
                            can_confirm: false,
                            can_change: false,
                            is_published: true,
                            rectification,
                        },
                    },
                ],
            },
        });
    }

    const allowed = { allowed: true, needs_confirmation: false, blocked_reason: null, lock_version: 3, count: 0 };

    it('mostra «Retificar» numa linha publicada que o servidor permite', () => {
        const wrapper = mountPublished(allowed);

        expect(wrapper.get('[data-testid="rectify-button"]').text()).toContain('Retificar');
        expect(wrapper.find('[data-testid="rectified-marker"]').exists()).toBe(false);
    });

    it('com retificações mostra o marcador, e sem permissão nem motivo não há botão', () => {
        const wrapper = mountPublished({ ...allowed, allowed: false, count: 2 });

        expect(wrapper.find('[data-testid="rectify-button"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="rectified-marker"]').attributes('aria-label')).toBe('Classificação retificada');
        expect(wrapper.html()).not.toContain('esponsável');
    });

    it('um payload sem «rectification» (servidor antigo) não desenha o botão', () => {
        expect(mountPublished(null).find('[data-testid="rectify-button"]').exists()).toBe(false);
    });
});

describe('classifications/Show — publicar e o momento final', () => {
    function mountConfirmed(finalMoment: { state: 'consolidated' | 'automatic' | 'optional'; unit_label: string } | null | undefined) {
        return mount(Show, {
            props: {
                schoolClass: { ulid: 'cls-1', label: '7.º A', subject: 'Português', has_profile: true, scale_name: 'Escala 1 a 5', decision_label: 'Nível atribuído', classifies_by_level: true, levels: [{ id: 4, code: '4', label: 'Bom' }], min_value: null, max_value: null },
                periods: [{ ulid: 'per-1', label: '1.º Semestre', selected: true }],
                finalMoment,
                rows: [
                    {
                        enrollment_ulid: 'enr-1',
                        name: 'Carolina Nunes',
                        photo_url: null,
                        class_number: 1,
                        weighted_average: '78.000000',
                        self_assessment: null,
                        classification: {
                            ulid: 'cla-1',
                            status: 'confirmed',
                            status_label: 'Confirmada',
                            proposal: { value: '4', state: 'resolved', is_percentage: false },
                            proposed_scale_level_id: 4,
                            decision: { code: '4', label: 'Bom', scale_level_id: 4, is_percentage: false, scale_name: null },
                            overridden: false,
                            observation: null,
                            can_confirm: false,
                            can_change: true,
                            is_published: false,
                        },
                    },
                ],
            },
        });
    }

    function publishButton(wrapper: ReturnType<typeof mountConfirmed>) {
        return wrapper.findAll('button').find((button) => button.text().includes('Publicar confirmadas'))!;
    }

    /** Publicar pede confirmação: o pedido só sai pelo «Publicar» do diálogo. */
    async function publishAndConfirm(wrapper: ReturnType<typeof mountConfirmed>): Promise<void> {
        await publishButton(wrapper).trigger('click');
        await flushPromises();
        (document.body.querySelector('[data-testid="publish-confirm"]') as HTMLElement).click();
        await flushPromises();
    }

    it('a meio da unidade oferece a caixa, desmarcada, com o texto claro', () => {
        const wrapper = mountConfirmed({ state: 'optional', unit_label: '1.º Semestre' });
        const box = wrapper.get('[data-testid="consolidate-final"]');

        expect((box.element as HTMLInputElement).checked).toBe(false);
        expect(wrapper.text()).toContain('Consolidar já o momento final de «1.º Semestre»');
        expect(wrapper.text()).toContain('A unidade ainda não terminou.');
    });

    it('um observador (finalMoment nulo) não vê a caixa nem o texto de consolidar', () => {
        const wrapper = mountConfirmed(null);

        expect(wrapper.find('[data-testid="consolidate-final"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Consolidar já o momento final');
    });

    it('só envia o pedido de consolidação quando a caixa está marcada', async () => {
        routerPost.mockReset();
        const wrapper = mountConfirmed({ state: 'optional', unit_label: '1.º Semestre' });

        await publishAndConfirm(wrapper);
        expect(routerPost.mock.calls[0][1]).toEqual({});

        await wrapper.get('[data-testid="consolidate-final"]').setValue(true);
        await publishAndConfirm(wrapper);
        expect(routerPost.mock.calls[1][1]).toEqual({ consolidate_final: true });
    });

    it.each(['automatic', 'consolidated'] as const)('com o estado «%s» não há caixa nem pedido extra', async (state) => {
        routerPost.mockReset();
        const wrapper = mountConfirmed({ state, unit_label: '1.º Semestre' });

        expect(wrapper.find('[data-testid="consolidate-final"]').exists()).toBe(false);

        await publishAndConfirm(wrapper);
        expect(routerPost.mock.calls[0][1]).toEqual({});
    });

    it('sem a prop (servidor antigo) não há caixa', () => {
        expect(mountConfirmed(undefined).find('[data-testid="consolidate-final"]').exists()).toBe(false);
    });

    it('«Publicar confirmadas» pede confirmação, diz quantas e o que acontece, e «Cancelar» não publica nada', async () => {
        routerPost.mockReset();
        const wrapper = mountConfirmed(null);

        await publishButton(wrapper).trigger('click');
        await flushPromises();

        expect(routerPost).not.toHaveBeenCalled();
        const dialog = document.body.querySelector('[data-testid="publish-dialog"]')!;
        expect(dialog.textContent).toContain('Publicar 1 classificação?');
        expect(dialog.textContent).toContain('A classificação confirmada de «1.º Semestre» passa a publicada, exceto se o aluno tiver elementos de avaliação em revisão.');
        expect(dialog.textContent).toContain('só se altera por retificação');

        (document.body.querySelector('[data-testid="publish-cancel"]') as HTMLElement).click();
        await flushPromises();
        expect(routerPost).not.toHaveBeenCalled();
    });

    it('com a unidade terminada, o diálogo diz que publicar consolida o momento final', async () => {
        document.body.innerHTML = '';
        const wrapper = mountConfirmed({ state: 'automatic', unit_label: '1.º Semestre' });

        await publishButton(wrapper).trigger('click');
        await flushPromises();

        const text = document.body.querySelector('[data-testid="publish-consequences"]')!.textContent;
        expect(text).toContain('O momento final de «1.º Semestre» fica consolidado.');
        expect(text).toContain('elementos de avaliação em revisão');
    });
});

describe('classifications/Show — ligações à pauta e à análise (E11)', () => {
    it('liga ao mesmo período na Pauta e na Análise da turma', () => {
        const wrapper = mountWith(null, true);

        expect(wrapper.find('[data-test="link-pauta"]').attributes('href')).toBe('/classes/cls-1/pauta-avaliacao/per-1');
        expect(wrapper.find('[data-test="link-analysis"]').attributes('href')).toBe('/classes/cls-1/results/estatistica/per-1');
    });
});

describe('classifications/Show — a última unidade do ano diz-se', () => {
    function mountFinal(isFinalUnit: boolean, stale = false, proposalFromContinuous = false) {
        return mount(Show, {
            props: {
                schoolClass: {
                    ulid: 'cls-1',
                    label: '7.º A',
                    subject: 'Português',
                    has_profile: true,
                    scale_name: 'Escala 1 a 5',
                    decision_label: 'Nível atribuído',
                    classifies_by_level: true,
                    levels: [],
                    min_value: null,
                    max_value: null,
                },
                periods: [
                    { ulid: 'per-1', label: '1.º Semestre', selected: false },
                    { ulid: 'per-2', label: '2.º Semestre', selected: true },
                ],
                isFinalUnit,
                proposalFromContinuous,
                rows: [
                    {
                        enrollment_ulid: 'enr-1',
                        name: 'Carolina Nunes',
                        photo_url: null,
                        class_number: 1,
                        weighted_average: '25.000000',
                        self_assessment: null,
                        classification: {
                            ulid: 'cla-1',
                            status: 'proposed',
                            status_label: 'Proposta',
                            proposal: { value: '3', state: 'resolved', is_percentage: false },
                            proposed_scale_level_id: 3,
                            proposal_is_stale: stale,
                            decision: null,
                            overridden: false,
                            observation: null,
                            can_confirm: true,
                            can_change: true,
                            is_published: false,
                        },
                    },
                ],
            },
        });
    }

    it('na última unidade chama «Proposta calculada» e «Classificação final», e explica a origem', () => {
        const wrapper = mountFinal(true);
        const headers = wrapper.findAll('th').map((th) => th.text());

        expect(headers).toContain('Proposta calculada');
        expect(headers).toContain('Classificação final');
        expect(wrapper.get('[data-test="final-unit-notice"]').text()).toContain('avaliação contínua do ano');
        expect(wrapper.text()).not.toContain('é esse resultado lido na escala');
    });

    it('nas outras unidades nada muda', () => {
        const wrapper = mountFinal(false);
        const headers = wrapper.findAll('th').map((th) => th.text());

        expect(headers).toContain('Proposta');
        expect(headers).toContain('Nível atribuído');
        expect(wrapper.find('[data-test="final-unit-notice"]').exists()).toBe(false);
    });

    it('numa unidade intermédia com unidade anterior a proposta vem da avaliação contínua até ela', () => {
        const wrapper = mountFinal(false, false, true);
        const headers = wrapper.findAll('th').map((th) => th.text());

        expect(headers).toContain('Proposta calculada');
        expect(headers).toContain('Nível atribuído');
        expect(wrapper.get('[data-test="final-unit-notice"]').text()).toContain('avaliação contínua até ao 2.º Semestre');
    });

    it('numa unidade intermédia a proposta desatualizada diz porquê', () => {
        const title = mountFinal(false, true, true).get('[data-test="stale-proposal"]').attributes('title');

        expect(title).toContain('A proposta passou a resultar da avaliação contínua até este período');
    });

    it('avisa que a proposta guardada está desatualizada', () => {
        expect(mountFinal(true, true).get('[data-test="stale-proposal"]').text()).toContain('Desatualizada');
        expect(mountFinal(true, false).find('[data-test="stale-proposal"]').exists()).toBe(false);
    });
});

describe('classifications/Show — quem faltou a tudo (D-6)', () => {
    function mountAbsent(weightedAverage: string | null, fullAbsence: 'absent' | 'absent_justified' | undefined) {
        const wrapper = mountWith(null, true);
        const rows = (wrapper.props('rows') as Array<Record<string, unknown>>).map((row) => ({
            ...row,
            weighted_average: weightedAverage,
            ...(fullAbsence ? { full_absence: fullAbsence } : {}),
            classification: null,
        }));

        return wrapper.setProps({ rows } as never).then(() => wrapper);
    }

    it('com as faltas a zero, diz «Faltou · 0,0%» e não só «0,0%»', async () => {
        const wrapper = await mountAbsent('0.000000', 'absent');

        expect(wrapper.text()).toContain('Faltou · 0,0%');
    });

    it('com as faltas excluídas, diz «Faltou» em vez de um traço mudo', async () => {
        const wrapper = await mountAbsent(null, 'absent_justified');

        expect(wrapper.text()).toContain('Faltou');
    });

    it('sem falta integral, o número fica como estava', async () => {
        const wrapper = await mountAbsent('0.000000', undefined);

        expect(wrapper.text()).toContain('0,0%');
        expect(wrapper.text()).not.toContain('Faltou');
    });
});

// N3 e M1 (revisão da #498): sem linha de classificação, «Proposta por gerar» quando há média e «Sem resultado
// para propor» quando não há — nunca mandar gerar uma proposta que não pode existir.
describe('classifications/Show — sem proposta', () => {
    async function withoutClassification(weightedAverage: string | null) {
        const wrapper = mountWith(null, true);
        const [row] = wrapper.props('rows') as Array<Record<string, unknown>>;
        await wrapper.setProps({ rows: [{ ...row, weighted_average: weightedAverage, classification: null }] as never });

        return wrapper;
    }

    it('com média, a proposta está por gerar', async () => {
        const wrapper = await withoutClassification('78.000000');

        expect(wrapper.get('[data-testid="proposal-to-generate"]').text()).toBe('Proposta por gerar');
        expect(wrapper.find('[data-testid="no-result-to-propose"]').exists()).toBe(false);
    });

    it('sem média, não há resultado para propor', async () => {
        const wrapper = await withoutClassification(null);

        expect(wrapper.get('[data-testid="no-result-to-propose"]').text()).toBe('Sem resultado para propor');
        expect(wrapper.find('[data-testid="proposal-to-generate"]').exists()).toBe(false);
    });
});
