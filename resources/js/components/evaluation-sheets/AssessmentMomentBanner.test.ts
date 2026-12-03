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
});
