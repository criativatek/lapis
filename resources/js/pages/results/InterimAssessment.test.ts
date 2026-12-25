import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import InterimAssessment from './InterimAssessment.vue';

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));

/**
 * IMPRIMIR UMA AVALIAÇÃO INTERCALAR (0.191.2).
 *
 * O papel não é o ecrã: é um documento próprio, invisível no ecrã, só com o
 * mapa daquela data em siglas. O jsdom não pagina nem mede, por isso o que se
 * fixa aqui é o contrato: o documento existe e está marcado para o papel, o
 * cabeçalho diz o que é e de quando, cada célula lê-se «78,0% · B», a menção
 * «3 · S», a cobertura parcial leva asterisco e nota, a legenda explica as
 * siglas, e a escala medida chega ao PrintableDocument com o aviso no ecrã.
 */

const BAND = (code: string, label: string, sequence: number) => ({
    scale_level_id: sequence,
    code_snapshot: code,
    label_snapshot: label,
    sequence,
    is_negative: sequence <= 2,
});

function props() {
    return {
        schoolClass: { ulid: 'class-1', label: '8.º F', subject: 'Português' },
        decision: { label: 'Nível atribuído', classifies_by_level: true },
        canExportToInovar: false,
        periodUlid: 'period-1',
        interim: {
            ulid: 'interim-1',
            name: 'Intercalar de novembro',
            reference_date: '2026-11-06',
            reference_date_label: '06/11/2026',
            note: null,
            created_at: '2026-11-06T10:00:00+00:00',
            snapshot_version: 1,
            is_intact: true,
        },
        snapshot: {
            version: 1,
            reference_date: '2026-11-06',
            class: { label_snapshot: '8.º F', subject_label_snapshot: 'Português' },
            period: { label_snapshot: '1.º Semestre' },
            scale: {
                name_snapshot: 'Escala 1 a 5',
                bands: [
                    { label_snapshot: 'Muito Insuficiente', sequence: 1, is_negative: true },
                    { label_snapshot: 'Insuficiente', sequence: 2, is_negative: true },
                    { label_snapshot: 'Suficiente', sequence: 3, is_negative: false },
                    { label_snapshot: 'Bom', sequence: 4, is_negative: false },
                    { label_snapshot: 'Muito Bom', sequence: 5, is_negative: false },
                ],
            },
            domains: [
                { domain_id: 1, label_snapshot: 'Oralidade' },
                { domain_id: 2, label_snapshot: 'Educação Literária' },
            ],
            summary: {
                students_total: 2,
                students_with_result: 2,
                students_without_result: 0,
                class_average: '70.000000',
                accumulated_average: '70.000000',
                partial_coverage_count: 1,
                most_common_band: null,
            },
            distribution: [],
            domain_statistics: [],
            students: [
                {
                    enrollment_id: 10,
                    name_snapshot: 'Carolina Nunes',
                    class_number: 1,
                    weighted_average: '78.000000',
                    accumulated_average: '78.000000',
                    coverage_warning: false,
                    band: BAND('4', 'Bom', 4),
                    domains: [
                        { domain_id: 1, label_snapshot: 'Oralidade', weighted_average: '78.000000', mention: BAND('4', 'Bom', 4) },
                        { domain_id: 2, label_snapshot: 'Educação Literária', weighted_average: '62.500000', mention: BAND('3', 'Suficiente', 3) },
                    ],
                },
                {
                    enrollment_id: 11,
                    name_snapshot: 'Diogo Ferreira',
                    class_number: 2,
                    weighted_average: '55.000000',
                    accumulated_average: '55.000000',
                    coverage_warning: true,
                    band: BAND('3', 'Suficiente', 3),
                    domains: [
                        { domain_id: 1, label_snapshot: 'Oralidade', weighted_average: '55.000000', mention: BAND('3', 'Suficiente', 3) },
                        { domain_id: 2, label_snapshot: 'Educação Literária', weighted_average: null, mention: null },
                    ],
                },
            ],
        },
    };
}

describe('results/InterimAssessment — imprimir', () => {
    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('tem um «Imprimir» na barra de ações e um documento só para o papel, horizontal e compacto', () => {
        const wrapper = mount(InterimAssessment, { props: props() });

        const button = wrapper.findAll('button').find((candidate) => candidate.text() === 'Imprimir');
        expect(button).toBeDefined();

        const document = wrapper.find('[data-test="print-document"]');
        expect(document.classes()).toContain('document-print');
        expect(document.classes()).toContain('hidden');
        expect(document.classes()).toContain('print:block');
        expect(document.attributes('data-orientation')).toBe('landscape');
        expect(document.attributes('data-compact')).toBe('true');
        // O mapa do ecrã fica fora do documento: o papel é outra coisa.
        expect(document.find('.overflow-x-auto').exists()).toBe(false);
    });

    it('o cabeçalho diz o que é, de que turma, de que data, e quando foi impresso', () => {
        const wrapper = mount(InterimAssessment, { props: props() });
        const header = wrapper.find('[data-test="print-document"] .interim-print-header').text().replace(/\s+/g, ' ');

        expect(header).toContain('Avaliação intercalar — 8.º F');
        expect(header).toContain('Português · 1.º Semestre');
        expect(header).toContain('Referência: 06/11/2026');
        expect(header).toContain('Impresso em');
    });

    it('uma célula por domínio «78,0% · B», a menção «4 · B», siglas nos cabeçalhos com o nome inteiro no title', () => {
        const wrapper = mount(InterimAssessment, { props: props() });
        const table = wrapper.find('[data-test="print-table"]');

        expect(table.findAll('thead th').map((th) => th.text())).toEqual(['Aluno', 'Oral.', 'Edu. Lit.', 'Menção']);
        expect(table.findAll('thead th')[2].attributes('title')).toBe('Educação Literária');

        const carolina = table.findAll('tbody tr')[0].findAll('td').map((td) => td.text());
        expect(carolina[0]).toContain('Carolina Nunes');
        expect(carolina[1]).toBe('78,0% · B');
        expect(carolina[2]).toBe('62,5% · S');
        expect(carolina[3]).toBe('4 · B');
    });

    it('no ecrã, cada célula de domínio escreve a sigla da menção e tem o nome no title: um nível negativo não se confunde com uma célula vazia (D-4)', () => {
        const base = props();
        base.snapshot.students[1].domains[0].mention = BAND('2', 'Insuficiente', 2);
        const wrapper = mount(InterimAssessment, { props: base });
        const cells = wrapper.findAll('[data-test="interim-domain-cell"]');

        // Carolina: Oralidade «Bom», Educação Literária «Suficiente».
        expect(cells[0].text()).toBe('78,0% · B');
        expect(cells[0].attributes('title')).toBe('Bom');

        // Segundo aluno: Oralidade negativa, Educação Literária sem nada.
        const negative = cells[2];
        const empty = cells[3];
        expect(negative.text()).toMatch(/^55,0% · \S+$/);
        expect(negative.attributes('title')).toBe('Insuficiente');
        expect(empty.text()).toBe('—');
        expect(empty.attributes('title')).toBe('Sem resultado');
    });

    it('a cobertura parcial leva asterisco na menção e nota na legenda; sem valor fica um travessão', () => {
        const wrapper = mount(InterimAssessment, { props: props() });
        const table = wrapper.find('[data-test="print-table"]');

        const diogo = table.findAll('tbody tr')[1].findAll('td').map((td) => td.text());
        expect(diogo[2]).toBe('—');
        expect(diogo[3]).toBe('3 · S*');

        const legend = wrapper.find('[data-abbreviations]').text().replace(/\s+/g, ' ');
        expect(legend).toContain('Oral. = Oralidade');
        expect(legend).toContain('Edu. Lit. = Educação Literária');
        expect(legend).toContain('MI = Muito Insuficiente');
        expect(legend).toContain('MB = Muito Bom');
        expect(legend).toContain('* = informação parcial nesta data');
    });

    it('sem cobertura parcial em ninguém, a legenda não explica um asterisco que não existe', () => {
        const data = props();
        data.snapshot.students[1].coverage_warning = false;
        const wrapper = mount(InterimAssessment, { props: data });

        expect(wrapper.find('[data-abbreviations]').text()).not.toContain('informação parcial');
    });

    it('no jsdom nada se mede: a escala publicada é 1 e não há aviso', async () => {
        const wrapper = mount(InterimAssessment, { props: props() });
        await nextTick();
        await nextTick();

        expect(wrapper.find('.document-print').attributes('style') ?? '').toContain('--document-print-zoom: 1');
        expect(wrapper.find('[data-fit-notice]').exists()).toBe(false);
    });

    it('com medidas, publica a escala no PrintableDocument e avisa no ecrã, sem deixar rasto', async () => {
        vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(1200);
        vi.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
            const isFit = this.classList.contains('document-print-fit');
            const rect = isFit ? { top: 60, bottom: 760, height: 700 } : { top: 0, bottom: 800, height: 800 };

            return { ...rect, left: 0, right: 1000, width: 1000, x: 0, y: rect.top, toJSON: () => ({}) } as DOMRect;
        });

        const wrapper = mount(InterimAssessment, { props: props() });
        await nextTick();
        await nextTick();

        const style = wrapper.find('.document-print').attributes('style') ?? '';
        const zoom = Number(/--document-print-zoom: ([0-9.]+)/.exec(style)?.[1]);
        expect(zoom).toBeLessThan(1);
        expect(zoom).toBeGreaterThanOrEqual(0.8);
        expect(wrapper.find('[data-fit-notice]').text()).toMatch(/Imprime-se a \d+ % para caber numa página\./);
        expect(wrapper.find('.document-print').classes()).not.toContain('interim-measuring');
        // O aviso é do ecrã: está fora do documento impresso.
        expect(wrapper.find('[data-fit-notice]').element.closest('.document-print')).toBeNull();
    });

    it('«Imprimir» mede e chama o browser', async () => {
        const print = vi.spyOn(window, 'print').mockImplementation(() => undefined);
        const wrapper = mount(InterimAssessment, { props: props() });

        await wrapper.findAll('button').find((candidate) => candidate.text() === 'Imprimir')!.trigger('click');
        await nextTick();

        expect(print).toHaveBeenCalledTimes(1);
    });
});

describe('results/InterimAssessment — momento de consolidação', () => {
    afterEach(() => {
        vi.restoreAllMocks();
    });

    const moment = {
        ulid: 'm1',
        kind: 'interim' as const,
        kind_label: 'Intercalar',
        title: 'Intercalar de novembro',
        period_label: '1.º Semestre',
        reference_date: '2026-11-06',
        interval_starts_on: '2026-09-14',
        interval_ends_on: '2027-01-29',
        confirmed_at: '2026-11-06T10:00:00+00:00',
        confirmed_by: 'Ana Martins',
        origin: 'interim_assessment',
        origin_label: 'Avaliação intercalar',
        version: 1,
        status: 'superseded' as const,
        status_label: 'substituída',
        is_valid: false,
        is_annulled: false,
        original_author: 'Ana Martins',
        rectified_by: null,
        rectified_at: null,
        annulled_at: null,
        annulled_by: null,
        annulment_reason: null,
        criteria_changes: [],
        criteria_comparable: null,
        superseded_at: '2026-11-07T10:00:00+00:00',
        rectification_reason: null,
        valid_version: { ulid: 'm2', version: 2, sheet_ulid: null, interim_ulid: 'interim-2' },
        superseded_by: { version: 2, reason: 'Nota corrigida depois.', confirmed_at: '2026-11-07T10:00:00+00:00', confirmed_by: 'Ana Martins' },
    };

    it('sem momento (guardada antes da consolidação) não mostra etiqueta', () => {
        const wrapper = mount(InterimAssessment, { props: props() });

        expect(wrapper.find('[data-testid="moment-tag"]').exists()).toBe(false);
    });

    it('uma versão substituída di-lo, mostra o motivo e liga à intercalar válida', () => {
        const wrapper = mount(InterimAssessment, { props: { ...props(), moment } });
        const tag = wrapper.find('[data-testid="moment-tag"]');

        expect(tag.text()).toContain('Versão 1 — substituída');
        expect(tag.text()).toContain('Motivo: Nota corrigida depois.');
        expect(tag.find('a').attributes('href')).toBe('/classes/class-1/avaliacoes-intercalares/interim-2');
    });

    it('com momento válido a ação é «Anular», com motivo, e não «Eliminar»', async () => {
        const { router } = await import('@inertiajs/vue3');
        const valid = { ...moment, status: 'valid' as const, status_label: 'válida', is_valid: true, valid_version: null, superseded_by: null };
        const wrapper = mount(InterimAssessment, { props: { ...props(), moment: valid }, attachTo: document.body });

        expect(wrapper.findAll('button').some((candidate) => candidate.text() === 'Eliminar')).toBe(false);

        await wrapper.find('[data-testid="interim-annul-button"]').trigger('click');
        await nextTick();

        const reason = document.body.querySelector('[data-testid="moment-annul-reason"]') as HTMLTextAreaElement;
        expect(reason).not.toBeNull();
        reason.value = 'Guardada por engano, não vale.';
        reason.dispatchEvent(new Event('input'));
        await nextTick();
        (document.body.querySelector('form') as HTMLFormElement).dispatchEvent(new Event('submit'));
        await nextTick();

        expect(vi.mocked(router.post).mock.calls.at(-1)?.[0]).toBe('/classes/class-1/momentos/m1/anular');
        expect(vi.mocked(router.post).mock.calls.at(-1)?.[1]).toEqual({ reason: 'Guardada por engano, não vale.' });

        wrapper.unmount();
    });

    it('um observador (canManageMoments a falso) não vê «Anular», mas continua a ver a fotografia', () => {
        const valid = { ...moment, status: 'valid' as const, status_label: 'válida', is_valid: true, valid_version: null, superseded_by: null };
        const wrapper = mount(InterimAssessment, { props: { ...props(), moment: valid, canManageMoments: false } });

        expect(wrapper.find('[data-testid="interim-annul-button"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Avaliação intercalar');
    });

    it('um momento substituído ou anulado não tem nem «Eliminar» nem «Anular»', () => {
        const wrapper = mount(InterimAssessment, { props: { ...props(), moment } });

        expect(wrapper.findAll('button').some((candidate) => ['Eliminar', 'Anular'].includes(candidate.text()))).toBe(false);
    });

    it('mostra a recusa do servidor quando a fotografia pertence a uma cadeia de retificação', async () => {
        const { router } = await import('@inertiajs/vue3');
        vi.spyOn(window, 'confirm').mockReturnValue(true);
        const wrapper = mount(InterimAssessment, { props: props() });

        await wrapper.findAll('button').find((candidate) => candidate.text() === 'Eliminar')!.trigger('click');

        const options = vi.mocked(router.delete).mock.calls[0][1] as { onError: (errors: Record<string, string>) => void };
        options.onError({ delete: 'Esta avaliação intercalar pertence a um momento que foi retificado.' });
        await nextTick();

        expect(wrapper.find('[role="alert"]').text()).toContain('pertence a um momento que foi retificado');
    });
});
