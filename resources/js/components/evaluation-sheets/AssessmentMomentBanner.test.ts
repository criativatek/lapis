import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { AssessmentMomentBanner as Banner } from '@/types';
import AssessmentMomentBanner from './AssessmentMomentBanner.vue';

vi.mock('@inertiajs/vue3', () => ({
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
}));

/**
 * A faixa de uma pauta guardada aberta e a etiqueta de uma avaliação
 * intercalar dizem a que momento pertencem, em que versão, e — se foi
 * substituída — ligam à válida e mostram o motivo.
 */

function banner(overrides: Partial<Banner> = {}): Banner {
    return {
        ulid: 'm1',
        kind: 'period_final',
        kind_label: 'Final — 1.º Semestre',
        title: '1.º Semestre',
        period_label: '1.º Semestre',
        reference_date: '2026-12-15',
        interval_starts_on: '2026-09-14',
        interval_ends_on: '2027-01-29',
        confirmed_at: '2026-12-15T10:00:00+00:00',
        confirmed_by: 'Ana Martins',
        origin: 'evaluation_sheet',
        origin_label: 'Pauta guardada',
        version: 1,
        status: 'valid',
        status_label: 'válida',
        is_valid: true,
        is_annulled: false,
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
        reading: 'period',
        reading_label: 'Leitura circunscrita ao período',
        other_reading: { ulid: 'acc-1', scope_label: 'Acumulado' },
        valid_version: null,
        superseded_by: null,
        ...overrides,
    };
}

describe('AssessmentMomentBanner', () => {
    it('a ligação à outra leitura diz «leitura acumulada» e «circunscrita», e nunca «leitura acumulado»', () => {
        const withLabel = mount(AssessmentMomentBanner, {
            props: { classUlid: 'c1', moment: banner({ other_reading: { ulid: 'acc-1', scope_label: 'Acumulado', reading_label: 'Leitura acumulada do ano' } }) },
        });
        expect(withLabel.text()).toContain('Ver a leitura acumulada do ano');

        const interval = mount(AssessmentMomentBanner, {
            props: { classUlid: 'c1', moment: banner({ other_reading: { ulid: 'p-1', scope_label: 'Período', reading_label: 'Leitura circunscrita ao intervalo' } }) },
        });
        expect(interval.text()).toContain('Ver a leitura circunscrita ao intervalo');
        expect(interval.text()).not.toContain('leitura período');
    });

    it('numa pauta válida diz o momento, a leitura e liga à outra leitura', () => {
        const wrapper = mount(AssessmentMomentBanner, { props: { classUlid: 'c1', moment: banner() } });

        expect(wrapper.text()).toContain('Momento: 1.º Semestre · Final — 1.º Semestre · Versão 1 — válida');
        expect(wrapper.text()).toContain('leitura circunscrita ao período');
        expect(wrapper.find('a[href="/classes/c1/pauta-avaliacao/historico/acc-1"]').exists()).toBe(true);
        expect(wrapper.text()).not.toContain('substituída');
    });

    it('numa versão substituída di-lo, mostra o motivo e liga à versão válida', () => {
        const wrapper = mount(AssessmentMomentBanner, {
            props: {
                classUlid: 'c1',
                moment: banner({
                    status: 'superseded',
                    status_label: 'substituída',
                    is_valid: false,
                    valid_version: { ulid: 'm2', version: 2, sheet_ulid: 'per-2', interim_ulid: null },
                    superseded_by: { version: 2, reason: 'Corrigi uma nota.', confirmed_at: '2026-12-16T10:00:00+00:00', confirmed_by: 'Ana Martins' },
                }),
            },
        });

        expect(wrapper.text()).toContain('Versão 1 — substituída');
        expect(wrapper.text()).toContain('Esta versão foi substituída');
        expect(wrapper.text()).toContain('Motivo: Corrigi uma nota.');
        expect(wrapper.find('a[href="/classes/c1/pauta-avaliacao/historico/per-2"]').text()).toContain('versão 2 (válida)');
    });

    it('um momento anulado di-lo, com quem, quando e porquê, e que continua consultável', () => {
        const annulled = banner({
            version: 2,
            status: 'annulled',
            status_label: 'anulada',
            is_valid: false,
            is_annulled: true,
            annulled_at: '2026-12-17T10:00:00+00:00',
            annulled_by: 'Ana Martins',
            annulment_reason: 'Guardado por engano, não vale.',
        });
        const wrapper = mount(AssessmentMomentBanner, { props: { classUlid: 'c1', moment: annulled } });

        expect(wrapper.text()).toContain('Versão 2 — anulada');
        expect(wrapper.find('[data-testid="moment-annulled-text"]').text()).toContain('anulado por Ana Martins');
        expect(wrapper.find('[data-testid="moment-annulled-text"]').text()).toContain('Motivo: Guardado por engano, não vale.');
        expect(wrapper.find('[data-testid="moment-annulled-text"]').text()).toContain('continua consultável');
        expect(wrapper.find('[data-testid="moment-banner"]').classes()).toContain('border-red-300');
        expect(wrapper.text()).not.toContain('(válida)');

        const tag = mount(AssessmentMomentBanner, { props: { classUlid: 'c1', variant: 'tag', moment: annulled } });
        expect(tag.find('[data-testid="moment-tag"]').text()).toContain('Anulado por Ana Martins');
    });

    it('numa versão substituída de uma cadeia anulada di-lo e não liga a nenhuma versão válida', () => {
        const wrapper = mount(AssessmentMomentBanner, {
            props: {
                classUlid: 'c1',
                moment: banner({
                    status: 'superseded',
                    status_label: 'substituída',
                    is_valid: false,
                    chain_annulment: { version: 2, reason: 'Guardado por engano.', annulled_at: '2026-12-17T10:00:00+00:00', annulled_by: 'Ana Martins' },
                }),
            },
        });

        expect(wrapper.find('[data-testid="moment-chain-annulled-text"]').text()).toContain('o momento foi depois anulado');
        expect(wrapper.find('[data-testid="moment-chain-annulled-text"]').text()).toContain('Guardado por engano.');
        expect(wrapper.text()).not.toContain('(válida)');
    });

    it('na intercalar é uma etiqueta discreta, com ligação à intercalar válida', () => {
        const wrapper = mount(AssessmentMomentBanner, {
            props: {
                classUlid: 'c1',
                variant: 'tag',
                moment: banner({
                    status: 'superseded',
                    status_label: 'substituída',
                    is_valid: false,
                    valid_version: { ulid: 'm2', version: 2, sheet_ulid: null, interim_ulid: 'int-2' },
                    superseded_by: { version: 2, reason: null, confirmed_at: '2026-12-16T10:00:00+00:00', confirmed_by: null },
                }),
            },
        });

        expect(wrapper.find('[data-testid="moment-tag"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Momento · Versão 1 — substituída');
        expect(wrapper.find('a[href="/classes/c1/avaliacoes-intercalares/int-2"]').exists()).toBe(true);
    });

    it('num momento de intervalo próprio diz o intervalo e a leitura com as datas', () => {
        const wrapper = mount(AssessmentMomentBanner, {
            props: {
                classUlid: 'c1',
                moment: banner({
                    kind: 'custom',
                    kind_label: 'Personalizado',
                    title: 'Revisão de dezembro',
                    has_custom_interval: true,
                    interval_label: '3 nov – 12 dez 2026',
                    reading: 'accumulated',
                    reading_label: 'Leitura acumulada do ano (até 12 dez 2026)',
                }),
            },
        });

        expect(wrapper.find('[data-testid="moment-interval"]').text()).toBe('Intervalo personalizado: 3 nov – 12 dez 2026');
        expect(wrapper.text()).toContain('leitura acumulada do ano (até 12 dez 2026)');
    });

    it('sem intervalo próprio não diz nada dele', () => {
        const wrapper = mount(AssessmentMomentBanner, { props: { classUlid: 'c1', moment: banner() } });

        expect(wrapper.find('[data-testid="moment-interval"]').exists()).toBe(false);
    });

    it('numa pauta de um registo anterior à consolidação diz-o e não parte sem a outra leitura', () => {
        const note =
            'Guardado antes da consolidação histórica: só existe a leitura do período; os critérios da altura não ficaram registados.';
        const wrapper = mount(AssessmentMomentBanner, {
            props: {
                classUlid: 'c1',
                moment: banner({ origin: 'legacy_conversion', is_legacy: true, legacy_note: note, other_reading: null }),
            },
        });

        expect(wrapper.find('[data-testid="moment-legacy-note"]').text()).toBe(note);
        expect(wrapper.text()).toContain('leitura circunscrita ao período');
        expect(wrapper.find('a').exists()).toBe(false);
    });

    it('na etiqueta de uma intercalar convertida diz o mesmo', () => {
        const wrapper = mount(AssessmentMomentBanner, {
            props: {
                classUlid: 'c1',
                variant: 'tag',
                moment: banner({ is_legacy: true, legacy_note: 'Guardado antes da consolidação histórica: só existe a fotografia da altura.' }),
            },
        });

        expect(wrapper.find('[data-testid="moment-legacy-note"]').text()).toContain('só existe a fotografia da altura');
    });
});
