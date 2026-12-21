import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { AssessmentMomentChain, AssessmentMomentVersion, EvaluationSheetHistoryEntry, FormalMoment } from '@/types';
import History from './History.vue';

const mocks = vi.hoisted(() => ({ post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({ inheritAttrs: false, setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()) }),
    router: { post: mocks.post },
}));

// O diálogo real teleporta para fora da árvore; aqui renderiza-se inline, e só enquanto está aberto.
vi.mock('@/components/ui/dialog', () => {
    const passthrough = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });

    return {
        Dialog: defineComponent({
            props: { open: { type: Boolean, default: false } },
            setup: (props, { slots }) => () => (props.open ? h('div', { 'data-dialog': '' }, slots.default?.()) : null),
        }),
        DialogContent: passthrough,
        DialogDescription: passthrough,
        DialogFooter: passthrough,
        DialogHeader: passthrough,
        DialogTitle: passthrough,
    };
});

/**
 * O histórico da Pauta lista MOMENTOS: a versão válida primeiro, as
 * substituídas por baixo e marcadas, as duas leituras de cada um, o motivo da
 * retificação e a ação «Retificar». As pautas anteriores à consolidação ficam
 * numa secção própria.
 */

function entry(ulid: string, scope: 'period' | 'accumulated'): EvaluationSheetHistoryEntry {
    return {
        ulid,
        moment_label: '1.º Semestre',
        period_label: '1.º Semestre',
        period_kind_label: 'Semestre',
        scope,
        scope_label: scope === 'period' ? 'Período' : 'Acumulado',
        effective_at: '2026-12-15',
        exported_at: '2026-12-15T10:00:00+00:00',
        author: 'Ana Martins',
        status_label: 'Guardado',
        adapter: 'snapshot',
        has_file: false,
        warning_count: 0,
        warnings: [],
    };
}

function version(overrides: Partial<AssessmentMomentVersion> & Pick<AssessmentMomentVersion, 'ulid' | 'version'>): AssessmentMomentVersion {
    const valid = overrides.is_valid ?? true;

    return {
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
        status: valid ? 'valid' : 'superseded',
        status_label: valid ? 'válida' : 'substituída',
        is_valid: valid,
        is_annulled: false,
        original_author: 'Ana Martins',
        rectified_by: null,
        rectified_at: null,
        annulled_at: null,
        annulled_by: null,
        annulment_reason: null,
        criteria_changes: [],
        criteria_comparable: null,
        superseded_at: valid ? null : '2026-12-16T10:00:00+00:00',
        rectification_reason: null,
        readings: [entry(`${overrides.ulid}-p`, 'period'), entry(`${overrides.ulid}-a`, 'accumulated')],
        interim: null,
        ...overrides,
    };
}

function chain(): AssessmentMomentChain {
    return {
        key: 'm2',
        versions: [
            version({
                ulid: 'm2',
                version: 2,
                rectified_by: 'Ana Martins',
                rectified_at: '2026-12-16T10:00:00+00:00',
                rectification_reason: 'Corrigi a classificação da Carolina.',
            }),
            version({ ulid: 'm1', version: 1, is_valid: false }),
        ],
    };
}

const wrappers: ReturnType<typeof mount>[] = [];

function mountHistory(props: { moments?: AssessmentMomentChain[]; entries?: EvaluationSheetHistoryEntry[]; formalMoments?: FormalMoment[] } = {}) {
    const wrapper = mount(History, {
        props: {
            schoolClass: { ulid: 'c1', label: '7.º A', subject: 'Português' },
            moments: props.moments ?? [],
            formalMoments: props.formalMoments,
            entries: props.entries ?? [],
        },
    });
    wrappers.push(wrapper);

    return wrapper;
}

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    mocks.post.mockReset();
});

describe('History — momentos', () => {
    it('mostra a versão válida primeiro, a substituída marcada e o motivo', () => {
        const wrapper = mountHistory({ moments: [chain()] });

        const text = wrapper.text();

        expect(text).toContain('Versão 2 — válida');
        expect(text).toContain('Versão 1 — substituída');
        expect(text.indexOf('Versão 2 — válida')).toBeLessThan(text.indexOf('Versão 1 — substituída'));
        expect(text).toContain('Final — 1.º Semestre');
        expect(text).toContain('Retificado por Ana Martins em');
        expect(text).toContain('Corrigi a classificação da Carolina.');
        expect(wrapper.find('[data-testid="moment-superseded"]').text()).toContain('Versões anteriores');
    });

    it('liga cada leitura (período e acumulado) à sua pauta guardada', () => {
        const wrapper = mountHistory({ moments: [chain()] });

        const hrefs = wrapper.findAll('a').map((link) => link.attributes('href'));

        expect(hrefs).toContain('/classes/c1/pauta-avaliacao/historico/m2-p');
        expect(hrefs).toContain('/classes/c1/pauta-avaliacao/historico/m2-a');
        // E as da versão substituída continuam acessíveis.
        expect(hrefs).toContain('/classes/c1/pauta-avaliacao/historico/m1-p');
    });

    it('um momento de fotografia intercalar liga à página da intercalar', () => {
        const interim = version({
            ulid: 'mi',
            version: 1,
            kind: 'interim',
            kind_label: 'Intercalar',
            origin: 'interim_assessment',
            origin_label: 'Avaliação intercalar',
            readings: null,
            interim: { ulid: 'int-1', name: 'Intercalar de novembro' },
        });

        const wrapper = mountHistory({ moments: [{ key: 'mi', versions: [interim] }] });

        expect(wrapper.find('a[href="/classes/c1/avaliacoes-intercalares/int-1"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Intercalar');
    });

    it('as pautas anteriores à consolidação ficam numa secção própria e continuam listadas', () => {
        const wrapper = mountHistory({ moments: [chain()], entries: [entry('old-1', 'period')] });

        expect(wrapper.text()).toContain('Histórico anterior à consolidação — registos originais');
        expect(wrapper.find('a[href="/classes/c1/pauta-avaliacao/historico/old-1"]').exists()).toBe(true);
    });

    it('oferece o CSV para Excel em português e, à parte, o CSV convencional', () => {
        const wrapper = mountHistory({ entries: [entry('old-1', 'period')] });

        const hrefs = wrapper.findAll('a').map((link) => link.attributes('href'));

        expect(hrefs).toContain('/classes/c1/pauta-avaliacao/historico/old-1/csv');
        expect(hrefs).toContain('/classes/c1/pauta-avaliacao/historico/old-1/csv?formato=convencional');
        expect(wrapper.text()).toContain('CSV (Excel em português)');
        expect(wrapper.text()).toContain('CSV convencional (separador vírgula)');
    });

    it('sem momentos nem pautas mostra o estado vazio', () => {
        const wrapper = mountHistory();

        expect(wrapper.text()).toContain('Ainda não há pautas guardadas nesta turma.');
    });

    it('retificar pede o motivo e só envia com pelo menos 10 caracteres, para a versão válida', async () => {
        const wrapper = mountHistory({ moments: [chain()] });

        await wrapper.find('[data-testid="moment-rectify-button"]').trigger('click');
        await flushPromises();

        const submit = wrapper.find('[data-testid="moment-rectify-submit"]');
        expect(submit.attributes('disabled')).toBeDefined();

        await wrapper.find('[data-testid="moment-rectify-reason"]').setValue('curto');
        expect(wrapper.find('[data-testid="moment-rectify-submit"]').attributes('disabled')).toBeDefined();

        await wrapper.find('[data-testid="moment-rectify-reason"]').setValue('Corrigi uma nota lançada por engano.');
        expect(wrapper.find('[data-testid="moment-rectify-submit"]').attributes('disabled')).toBeUndefined();

        await wrapper.find('form').trigger('submit');

        expect(mocks.post).toHaveBeenCalledTimes(1);
        expect(mocks.post.mock.calls[0][0]).toBe('/classes/c1/momentos/m2/retificar');
        expect(mocks.post.mock.calls[0][1]).toEqual({ reason: 'Corrigi uma nota lançada por engano.' });
    });

    it('mostra a recusa do servidor no diálogo', async () => {
        const wrapper = mountHistory({ moments: [chain()] });

        await wrapper.find('[data-testid="moment-rectify-button"]').trigger('click');
        await wrapper.find('[data-testid="moment-rectify-reason"]').setValue('Motivo suficientemente longo.');
        await wrapper.find('form').trigger('submit');

        const options = mocks.post.mock.calls[0][2] as { onError: (errors: Record<string, string>) => void };
        options.onError({ reason: 'Nada mudou desde a consolidação deste momento, por isso não há nada a retificar.' });
        await flushPromises();

        expect(wrapper.text()).toContain('Nada mudou desde a consolidação');
    });
});

describe('History — autoria, critérios e anulação', () => {
    function rectifiedChain(): AssessmentMomentChain {
        return {
            key: 'm2',
            versions: [
                version({
                    ulid: 'm2',
                    version: 2,
                    confirmed_by: 'Rui Pinto',
                    rectified_by: 'Rui Pinto',
                    rectified_at: '2026-12-16T10:00:00+00:00',
                    rectification_reason: 'Corrigi uma nota lançada pela colega.',
                    criteria_comparable: false,
                    criteria_changes: [
                        { code: 'rounding', label: 'arredondamento' },
                        { code: 'absences', label: 'tratamento de ausências' },
                    ],
                }),
                version({ ulid: 'm1', version: 1, is_valid: false }),
            ],
        };
    }

    it('diz o autor original e quem retificou, e o motivo', () => {
        const wrapper = mountHistory({ moments: [rectifiedChain()] });

        expect(wrapper.find('[data-testid="moment-original-author"]').text()).toBe('Ana Martins');
        expect(wrapper.find('[data-testid="moment-rectified"]').text()).toContain('Retificado por Rui Pinto em');
        expect(wrapper.find('[data-testid="moment-rectified"]').text()).toContain('Corrigi uma nota lançada pela colega.');
        // A versão 1 continua a dizer quem a consolidou.
        expect(wrapper.find('[data-testid="moment-superseded"]').text()).toContain('consolidada por Ana Martins');
    });

    it('sem autor original (restauro) diz «Autor original não identificado»', () => {
        const orphan = version({ ulid: 'm1', version: 1, confirmed_by: null, original_author: null });
        const wrapper = mountHistory({ moments: [{ key: 'm1', versions: [orphan] }] });

        expect(wrapper.find('[data-testid="moment-original-author"]').text()).toBe('Autor original não identificado');
    });

    it('avisa que os critérios mudaram e que os resultados não são diretamente comparáveis', () => {
        const wrapper = mountHistory({ moments: [rectifiedChain()] });

        expect(wrapper.find('[data-testid="moment-criteria"]').text()).toBe(
            'Critérios diferentes dos da versão anterior: arredondamento, tratamento de ausências. Os resultados das duas versões não são diretamente comparáveis.',
        );
    });

    it('com os mesmos critérios (ou sem registo deles) não avisa', () => {
        const same = { key: 'm2', versions: [version({ ulid: 'm2', version: 2, criteria_comparable: true })] };
        const unknown = { key: 'm3', versions: [version({ ulid: 'm3', version: 2, criteria_comparable: null })] };

        expect(mountHistory({ moments: [same] }).find('[data-testid="moment-criteria"]').exists()).toBe(false);
        expect(mountHistory({ moments: [unknown] }).find('[data-testid="moment-criteria"]').exists()).toBe(false);
    });

    it('anular pede o motivo e só envia com pelo menos 10 caracteres, para a versão válida', async () => {
        const wrapper = mountHistory({ moments: [chain()] });

        expect(wrapper.find('[data-testid="moment-annul-button"]').classes()).toContain('min-h-11');

        await wrapper.find('[data-testid="moment-annul-button"]').trigger('click');
        await flushPromises();

        expect(wrapper.find('[data-testid="moment-annul-submit"]').attributes('disabled')).toBeDefined();

        await wrapper.find('[data-testid="moment-annul-reason"]').setValue('curto');
        expect(wrapper.find('[data-testid="moment-annul-submit"]').attributes('disabled')).toBeDefined();

        await wrapper.find('[data-testid="moment-annul-reason"]').setValue('Guardado por engano, não vale.');
        expect(wrapper.find('[data-testid="moment-annul-submit"]').attributes('disabled')).toBeUndefined();

        await wrapper.find('form').trigger('submit');

        expect(mocks.post).toHaveBeenCalledTimes(1);
        expect(mocks.post.mock.calls[0][0]).toBe('/classes/c1/momentos/m2/anular');
        expect(mocks.post.mock.calls[0][1]).toEqual({ reason: 'Guardado por engano, não vale.' });

        const options = mocks.post.mock.calls[0][2] as { onError: (errors: Record<string, string>) => void };
        options.onError({ reason: 'Este momento já foi anulado.' });
        await flushPromises();

        expect(wrapper.text()).toContain('Este momento já foi anulado.');
    });

    it('um momento anulado distingue-se, diz quem, quando e porquê, mantém as versões e já não se retifica nem se anula', () => {
        const annulled = version({
            ulid: 'm2',
            version: 2,
            is_valid: false,
            is_annulled: true,
            status: 'annulled',
            status_label: 'anulada',
            superseded_at: null,
            rectified_by: 'Rui Pinto',
            rectified_at: '2026-12-16T10:00:00+00:00',
            rectification_reason: 'Corrigi uma nota.',
            annulled_at: '2026-12-17T10:00:00+00:00',
            annulled_by: 'Ana Martins',
            annulment_reason: 'Guardado por engano, não vale',
        });
        const wrapper = mountHistory({ moments: [{ key: 'm2', versions: [annulled, version({ ulid: 'm1', version: 1, is_valid: false })] }] });

        expect(wrapper.text()).toContain('Versão 2 — anulada');
        expect(wrapper.find('[data-testid="moment-annulled"]').text()).toContain('Anulado por Ana Martins');
        expect(wrapper.find('[data-testid="moment-annulled"]').text()).toContain('Guardado por engano, não vale');
        expect(wrapper.find('[data-testid="moment-annulled"]').text()).toContain('continua consultável');
        expect(wrapper.find('[data-testid="moment-card"]').classes()).toContain('border-red-300');
        // Conteúdo e versões anteriores preservados e consultáveis.
        expect(wrapper.find('a[href="/classes/c1/pauta-avaliacao/historico/m2-p"]').exists()).toBe(true);
        expect(wrapper.find('a[href="/classes/c1/pauta-avaliacao/historico/m1-p"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="moment-superseded"]').text()).toContain('Versão 1 — substituída');
        // Sem ações.
        expect(wrapper.find('[data-testid="moment-rectify-button"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="moment-annul-button"]').exists()).toBe(false);
    });
});

describe('History — momentos formais', () => {
    const formal: FormalMoment = {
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
        href: '/classes/c1/pauta-avaliacao/p1?consolidar=period_final',
        starts_on: '2026-09-14',
        ends_on: '2027-01-29',
    };

    it('mostra o bloco «Momentos formais» com a ligação à Pauta certa', () => {
        const wrapper = mountHistory({ formalMoments: [formal] });
        const block = wrapper.find('[data-testid="formal-moments"]');

        expect(block.text()).toContain('Momentos formais');
        expect(block.text()).toContain('Por consolidar');
        expect(block.find('a').attributes('href')).toBe('/classes/c1/pauta-avaliacao/p1?consolidar=period_final');
    });

    it('sem a prop (páginas anteriores) não desenha o bloco', () => {
        const wrapper = mountHistory();

        expect(wrapper.find('[data-testid="formal-moments"]').exists()).toBe(false);
    });

    describe('Pauta do Inovar restaurada sem a folha Excel', () => {
        const restored = { ...entry('inovar-1', 'period'), adapter: 'inovar', status_label: 'Exportada para o Inovar', inovar_file_unavailable: true };

        it('diz que a folha não está disponível, nas pautas anteriores à consolidação, e não oferece a grelha do Inovar', () => {
            const wrapper = mountHistory({ entries: [restored] });
            const note = wrapper.find('[data-test="inovar-file-unavailable"]');

            expect(note.text()).toContain('Exportada para o Inovar. A folha Excel gerada na altura não está disponível');
            expect(note.text()).toContain('podem ser exportados em Excel do Lapispro');
            expect(wrapper.text()).not.toContain('Grelha do Inovar');
            // O Excel do Lapispro, lido do payload, continua à mão.
            expect(wrapper.find('a[href$="/inovar-1/xlsx"]').exists()).toBe(true);
        });

        it('diz o mesmo nas leituras de um momento', () => {
            const wrapper = mountHistory({
                moments: [{ key: 'm1', versions: [version({ ulid: 'm1', version: 1, readings: [restored] })] }],
            });

            expect(wrapper.find('[data-test="inovar-file-unavailable"]').exists()).toBe(true);
            expect(wrapper.text()).not.toContain('Grelha do Inovar');
        });

        it('uma pauta apenas guardada, ou com ficheiro, não leva o aviso', () => {
            const wrapper = mountHistory({ entries: [entry('a', 'period'), { ...entry('b', 'period'), adapter: 'inovar', has_file: true, inovar_file_unavailable: false }] });

            expect(wrapper.find('[data-test="inovar-file-unavailable"]').exists()).toBe(false);
            expect(wrapper.text()).toContain('Grelha do Inovar');
        });
    });
});

describe('History — avaliação contínua do final do ano', () => {
    it('um final do ano com síntese liga à página de consulta', () => {
        const year = version({
            ulid: 'my',
            version: 1,
            kind: 'year_final',
            kind_label: 'Final do ano letivo',
            has_synthesis: true,
            is_valid: false,
        });
        const wrapper = mountHistory({ moments: [{ key: 'my', versions: [{ ...year, is_valid: true, status: 'valid', status_label: 'válida' }] }] });

        const link = wrapper.get('[data-testid="moment-synthesis-link"]');

        expect(link.text()).toContain('Avaliação contínua (Quadro Síntese)');
        expect(link.attributes('href')).toBe('/classes/c1/momentos/my/avaliacao-continua');
        expect(wrapper.find('[data-testid="moment-no-synthesis"]').exists()).toBe(false);
    });

    it('um final do ano sem síntese diz que a avaliação contínua não ficou registada, sem ligação', () => {
        const year = version({ ulid: 'my', version: 1, kind: 'year_final', kind_label: 'Final do ano letivo', has_synthesis: false });
        const wrapper = mountHistory({ moments: [{ key: 'my', versions: [year] }] });

        expect(wrapper.find('[data-testid="moment-synthesis-link"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="moment-no-synthesis"]').text()).toContain('não ficou registada');
    });

    it('os outros tipos de momento não dizem nada da síntese', () => {
        const wrapper = mountHistory({ moments: [chain()] });

        expect(wrapper.find('[data-testid="moment-synthesis-link"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="moment-no-synthesis"]').exists()).toBe(false);
    });

    it('uma versão substituída com síntese continua consultável', () => {
        const old = version({ ulid: 'my1', version: 1, kind: 'year_final', is_valid: false, has_synthesis: true });
        const current = version({ ulid: 'my2', version: 2, kind: 'year_final', has_synthesis: true });
        const wrapper = mountHistory({ moments: [{ key: 'my2', versions: [current, old] }] });

        const hrefs = wrapper.findAll('a').map((link) => link.attributes('href'));

        expect(hrefs).toContain('/classes/c1/momentos/my2/avaliacao-continua');
        expect(hrefs).toContain('/classes/c1/momentos/my1/avaliacao-continua');
    });
});

describe('History — observadores', () => {
    it('com canManageMoments a falso não há «Retificar», «Anular» nem «Consolidar», mas o histórico lê-se', () => {
        const toConsolidate: FormalMoment = {
            key: 'period_final:p2',
            type: 'period_final',
            type_label: 'Final de período',
            moment: 'final',
            period_ulid: 'p2',
            unit_label: '2.º Semestre',
            title: '2.º Semestre',
            state: 'to_consolidate',
            state_label: 'Por consolidar',
            moment_ulid: null,
            href: '/classes/c1/pauta-avaliacao/p2?consolidar=period_final',
            starts_on: '2027-02-01',
            ends_on: '2027-06-16',
        };
        const wrapper = mount(History, {
            props: {
                schoolClass: { ulid: 'c1', label: '7.º A', subject: 'Português' },
                moments: [chain()],
                formalMoments: [toConsolidate],
                entries: [],
                canManageMoments: false,
            },
        });
        wrappers.push(wrapper);

        expect(wrapper.find('[data-testid="moment-rectify-button"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="moment-annul-button"]').exists()).toBe(false);
        expect(wrapper.findAll('a').some((link) => link.text() === 'Consolidar')).toBe(false);
        expect(wrapper.text()).toContain('Versão 2 — válida');
    });

    it('com canManageMoments a verdadeiro mantém as ações', () => {
        const wrapper = mount(History, {
            props: {
                schoolClass: { ulid: 'c1', label: '7.º A', subject: 'Português' },
                moments: [chain()],
                entries: [],
                canManageMoments: true,
            },
        });
        wrappers.push(wrapper);

        expect(wrapper.find('[data-testid="moment-rectify-button"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="moment-annul-button"]').exists()).toBe(true);
    });
});
