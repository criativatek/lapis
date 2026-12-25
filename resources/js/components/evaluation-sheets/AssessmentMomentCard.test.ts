import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { AssessmentMomentChain, AssessmentMomentVersion, EvaluationSheetHistoryEntry } from '@/types';
import AssessmentMomentCard from './AssessmentMomentCard.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { post: vi.fn() },
}));

/**
 * O cartão de um momento: num momento de intervalo próprio diz o intervalo e
 * chama às duas leituras o que elas são — nunca «período» e «acumulado».
 */

function reading(overrides: Partial<EvaluationSheetHistoryEntry>): EvaluationSheetHistoryEntry {
    return {
        ulid: 'r1',
        moment_label: 'Revisão de dezembro',
        period_label: '1.º Semestre',
        period_kind_label: 'Semestre',
        scope: 'period',
        scope_label: 'Período',
        effective_at: '2026-12-12',
        exported_at: '2026-12-15T10:00:00+00:00',
        author: 'Ana Martins',
        status_label: 'Guardado',
        adapter: 'snapshot',
        has_file: false,
        warning_count: 0,
        warnings: [],
        ...overrides,
    };
}

function chain(version: Partial<AssessmentMomentVersion>): AssessmentMomentChain {
    return {
        key: 'm1',
        versions: [
            {
                ulid: 'm1',
                kind: 'custom',
                kind_label: 'Personalizado',
                title: 'Revisão de dezembro',
                period_label: '1.º Semestre',
                reference_date: '2026-12-12',
                interval_starts_on: '2026-11-03',
                interval_ends_on: '2026-12-12',
                confirmed_at: '2026-12-15T10:00:00+00:00',
                confirmed_by: 'Ana Martins',
                origin: 'evaluation_sheet',
                origin_label: 'Pauta guardada',
                version: 1,
                status: 'valid',
                status_label: 'válida',
                is_valid: true,
                is_annulled: false,
                has_synthesis: false,
                original_author: 'Ana Martins',
                rectified_by: null,
                rectified_at: null,
                annulled_at: null,
                annulled_by: null,
                annulment_reason: null,
                criteria_changes: [],
                criteria_comparable: null,
                superseded_at: null,
                rectification_reason: null,
                readings: [],
                interim: null,
                ...version,
            },
        ],
    };
}

describe('AssessmentMomentCard', () => {
    it('critérios diferentes: o aviso de «não diretamente comparáveis» tem ícone, como na comparação de pautas', () => {
        const wrapper = mount(AssessmentMomentCard, {
            props: {
                classUlid: 'c1',
                chain: chain({ criteria_comparable: false, criteria_changes: [{ code: 'weights', label: 'pesos dos domínios' }] }),
            },
        });

        const notice = wrapper.get('[data-testid="moment-criteria"]');
        expect(notice.text()).toContain('não são diretamente comparáveis');
        expect(notice.find('svg').classes()).toContain('lucide-triangle-alert');
        expect(notice.find('svg').attributes('aria-hidden')).toBe('true');
    });

    it('uma versão convertida substituída por uma retificação continua a dizer «Histórico anterior à consolidação»', () => {
        const base = chain({ readings: [reading({ ulid: 'p2' })], version: 2, ulid: 'm2', rectified_by: 'Ana Martins', rectified_at: '2026-12-20T10:00:00+00:00' });
        const wrapper = mount(AssessmentMomentCard, {
            props: {
                classUlid: 'c1',
                chain: {
                    key: 'm1',
                    versions: [
                        base.versions[0],
                        { ...chain({ readings: [reading({ ulid: 'p1' })], status: 'superseded', is_valid: false, is_legacy: true }).versions[0], ulid: 'm1', status_label: 'substituída' },
                    ],
                },
            },
        });

        expect(wrapper.get('[data-testid="moment-superseded"]').text()).toContain('Histórico anterior à consolidação');
        expect(wrapper.find('[data-testid="moment-legacy-badge"]').exists()).toBe(false);
    });

    it('as ligações das leituras têm alvos de 44 px', () => {
        const wrapper = mount(AssessmentMomentCard, {
            props: { classUlid: 'c1', chain: chain({ readings: [reading({ ulid: 'p1' })] }) },
        });

        expect(wrapper.get('ul a').classes()).toContain('min-h-11');
    });

    it('num momento de intervalo próprio diz o intervalo e nomeia as duas leituras', () => {
        const wrapper = mount(AssessmentMomentCard, {
            props: {
                classUlid: 'c1',
                chain: chain({
                    has_custom_interval: true,
                    interval_label: '3 nov – 12 dez 2026',
                    readings: [
                        reading({ ulid: 'p1', has_custom_interval: true, reading_label: 'Leitura circunscrita ao intervalo' }),
                        reading({
                            ulid: 'a1',
                            scope: 'accumulated',
                            scope_label: 'Acumulado',
                            has_custom_interval: true,
                            reading_label: 'Leitura acumulada do ano (até 12 dez 2026)',
                        }),
                    ],
                }),
            },
        });

        expect(wrapper.find('[data-testid="moment-interval"]').text()).toBe('Intervalo personalizado: 3 nov – 12 dez 2026');
        const links = wrapper.findAll('a[href^="/classes/c1/pauta-avaliacao/historico/"]').map((link) => link.text());
        expect(links).toContain('Leitura circunscrita ao intervalo');
        expect(links).toContain('Leitura acumulada do ano (até 12 dez 2026)');
        expect(wrapper.text()).not.toContain('Só o período');
    });

    it('num momento da unidade nada muda: as leituras continuam «Período» e «Acumulado»', () => {
        const wrapper = mount(AssessmentMomentCard, {
            props: {
                classUlid: 'c1',
                chain: chain({
                    kind: 'period_final',
                    kind_label: 'Final — 1.º Semestre',
                    readings: [reading({ ulid: 'p1' }), reading({ ulid: 'a1', scope: 'accumulated', scope_label: 'Acumulado' })],
                }),
            },
        });

        expect(wrapper.find('[data-testid="moment-interval"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Período');
        expect(wrapper.text()).toContain('Só o período');
        expect(wrapper.text()).toContain('O ano até esta data');
    });

    it('um registo anterior à consolidação diz-o, com a nota do que falta, e só mostra a leitura que existe', () => {
        const note =
            'Guardado antes da consolidação histórica: só existe a leitura do período; os critérios da altura não ficaram registados.';
        const wrapper = mount(AssessmentMomentCard, {
            props: {
                classUlid: 'c1',
                chain: chain({
                    origin: 'legacy_conversion',
                    origin_label: 'Histórico anterior à consolidação',
                    is_legacy: true,
                    legacy_note: note,
                    readings: [reading({ ulid: 'p1' })],
                }),
            },
        });

        expect(wrapper.find('[data-testid="moment-legacy-badge"]').text()).toBe('Histórico anterior à consolidação');
        expect(wrapper.find('[data-testid="moment-legacy-note"]').text()).toBe(note);
        expect(wrapper.text()).toContain('Só o período');
        expect(wrapper.text()).not.toContain('O ano até esta data');
        // Retificar continua permitido, e avisa que a versão nova leva as duas leituras de hoje.
        expect(wrapper.find('[data-testid="moment-rectify-button"]').exists()).toBe(true);
    });

    it('um momento nativo não tem etiqueta nem nota de histórico anterior', () => {
        const wrapper = mount(AssessmentMomentCard, {
            props: { classUlid: 'c1', chain: chain({ readings: [reading({ ulid: 'p1' })] }) },
        });

        expect(wrapper.find('[data-testid="moment-legacy-badge"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="moment-legacy-note"]').exists()).toBe(false);
    });

    it('o final do ano com avaliação contínua guardada leva à criação do relatório de fim de ano, sem segundo fluxo', () => {
        const wrapper = mount(AssessmentMomentCard, {
            props: { classUlid: 'c1', chain: chain({ kind: 'year_final', kind_label: 'Final do ano', has_synthesis: true, ulid: 'my1' }) },
        });

        const link = wrapper.get('[data-testid="moment-year-end-report-link"]');
        expect(link.text()).toBe('Relatório de fim de ano');
        expect(link.attributes('href')).toBe('/reports/novo?type=class&class=c1&momento=my1');
        expect(link.classes()).toContain('min-h-11');
    });

    it('só o final do ano com avaliação contínua tem a ligação do relatório de fim de ano', () => {
        const withoutSynthesis = mount(AssessmentMomentCard, {
            props: { classUlid: 'c1', chain: chain({ kind: 'year_final', has_synthesis: false }) },
        });
        const periodFinal = mount(AssessmentMomentCard, {
            props: { classUlid: 'c1', chain: chain({ kind: 'period_final', has_synthesis: true }) },
        });

        expect(withoutSynthesis.find('[data-testid="moment-year-end-report-link"]').exists()).toBe(false);
        expect(periodFinal.find('[data-testid="moment-year-end-report-link"]').exists()).toBe(false);
    });
});
