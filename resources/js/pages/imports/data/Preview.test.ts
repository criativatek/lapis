import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Preview from './Preview.vue';

// The errors a confirmation comes back with — set per test, cleared after.
const { formErrors, forms } = vi.hoisted(() => ({
    formErrors: {} as Record<string, string>,
    forms: [] as Record<string, unknown>[],
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { 'data-href': props.href }, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            processing: false,
            errors: formErrors,
            post: vi.fn(),
            delete: vi.fn(),
            transform: vi.fn(),
        });

        forms.push(form);

        return form;
    },
}));

const wrappers: VueWrapper[] = [];

const SENTENCE = 'Campos obrigatórios em falta ou inválidos.';

function tally(partial: Partial<Record<string, number>> = {}) {
    return {
        new: 0,
        existing: 0,
        conflict: 0,
        invalid: 0,
        unsupported: 0,
        ...partial,
    };
}

function mountPreview() {
    const wrapper = mount(Preview, {
        props: {
            dataImport: {
                ulid: '01J0000000000000000000000A',
                status: 'pending',
                status_label: 'Por confirmar',
                original_filename: 'backup.zip',
                source_schema_version: 13,
                source_app_version: '0.157.0',
                source_generated_at: null,
                source_organization: null,
                summary: null,
                failure_reason: null,
            },
            destination: { name: 'Org fictícia', type: 'personal' },
            plan: {
                rows: {
                    student_item_scores: [
                        { classification: 'new', reason: null },
                        { classification: 'invalid', reason: SENTENCE },
                    ],
                    item_domain_allocations: [
                        { classification: 'invalid', reason: SENTENCE },
                    ],
                    self_assessment_responses: [
                        { classification: 'invalid', reason: SENTENCE },
                    ],
                    profile_version_domains: [
                        { classification: 'invalid', reason: SENTENCE },
                    ],
                    cancelled_lesson_occurrences: [
                        { classification: 'invalid', reason: SENTENCE },
                    ],
                },
                counts: {
                    student_item_scores: tally({ new: 1, invalid: 1 }),
                    item_domain_allocations: tally({ invalid: 1 }),
                    self_assessment_responses: tally({ invalid: 1 }),
                    profile_version_domains: tally({ invalid: 1 }),
                    cancelled_lesson_occurrences: tally({ invalid: 1 }),
                },
                can_confirm: true,
            },
        },
    });

    wrappers.push(wrapper);

    return wrapper;
}

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
    forms.splice(0);
    Object.keys(formErrors).forEach((key) => delete formErrors[key]);
});

function mountFollowupPreview(summary: Record<string, unknown> | null = null) {
    const wrapper = mount(Preview, {
        props: {
            dataImport: {
                ulid: '01J0000000000000000000000B',
                status: summary === null ? 'pending' : 'imported',
                status_label: summary === null ? 'Por confirmar' : 'Importado',
                original_filename: 'backup.zip',
                source_schema_version: 15,
                source_app_version: '0.164.0',
                source_generated_at: null,
                source_organization: null,
                summary,
                failure_reason: null,
            },
            destination: { name: 'Org fictícia', type: 'personal' },
            plan: {
                rows: {
                    record_followup_cases: [
                        {
                            classification: 'new',
                            reason: null,
                            label: 'Atrasos · 7.º Z · 1.º Período',
                        },
                        {
                            classification: 'conflict',
                            reason: 'No destino, este acompanhamento tem outra informação de alerta. O destino é mantido.',
                            label: 'Faltas de material · 7.º Z · 1.º Período',
                        },
                    ],
                    record_followup_confirmations: [
                        {
                            classification: 'new',
                            reason: null,
                            label: 'Atrasos · 7.º Z · 1.º Período',
                            notice: 'A autoria desta marcação fica por associar.',
                            warning:
                                'Esta marcação abrange ocorrências cujos registos não existem neste restauro.',
                        },
                    ],
                },
                counts: {
                    record_followup_cases: tally({ new: 1, conflict: 1 }),
                    record_followup_confirmations: tally({ new: 1 }),
                },
                can_confirm: true,
            },
        },
    });

    wrappers.push(wrapper);

    return wrapper;
}

describe('imports/data/Preview — retificações sem autor original', () => {
    function mountRectifications(
        rows: {
            classification: 'new';
            reason: null;
            rectifier_unidentified: boolean;
        }[],
    ) {
        const wrapper = mount(Preview, {
            props: {
                dataImport: {
                    ulid: '01J0000000000000000000000C',
                    status: 'pending',
                    status_label: 'Por confirmar',
                    original_filename: 'backup.zip',
                    source_schema_version: 20,
                    source_app_version: '0.180.0',
                    source_generated_at: null,
                    source_organization: null,
                    summary: null,
                    failure_reason: null,
                },
                destination: { name: 'Org fictícia', type: 'personal' },
                plan: {
                    rows: { classifications: rows },
                    counts: { classifications: tally({ new: rows.length }) },
                    can_confirm: true,
                },
            },
        });
        wrappers.push(wrapper);

        return wrapper;
    }

    it('diz quantas retificações ficam sem autor, sem nomear ninguém', () => {
        const text = mountRectifications([
            {
                classification: 'new',
                reason: null,
                rectifier_unidentified: true,
            },
            {
                classification: 'new',
                reason: null,
                rectifier_unidentified: true,
            },
            {
                classification: 'new',
                reason: null,
                rectifier_unidentified: false,
            },
        ]).text();

        expect(text).toContain('2 retificações');
        expect(text).toContain('ficam com «Autor original não identificado»');
        expect(text).toContain('nenhuma é atribuída à conta que importa');
    });

    it('sem retificações anónimas não mostra o aviso', () => {
        const text = mountRectifications([
            {
                classification: 'new',
                reason: null,
                rectifier_unidentified: false,
            },
        ]).text();

        expect(text).not.toContain('Autor original não identificado');
    });
});

describe('imports/data/Preview — turmas novas numa instituição', () => {
    function mountFor(type: string) {
        const wrapper = mount(Preview, {
            props: {
                dataImport: {
                    ulid: '01J0000000000000000000000D',
                    status: 'pending',
                    status_label: 'Por confirmar',
                    original_filename: 'backup.zip',
                    source_schema_version: 62,
                    source_app_version: '0.335.24',
                    source_generated_at: null,
                    source_organization: null,
                    summary: null,
                    failure_reason: null,
                },
                destination: { name: 'Org fictícia', type },
                plan: {
                    rows: { classes: [{ classification: 'new', reason: null, label: '7.º F' }] },
                    counts: { classes: tally({ new: 1 }) },
                    can_confirm: true,
                },
            },
        });
        wrappers.push(wrapper);

        return wrapper;
    }

    it('diz que ficam sem professor até serem atribuídas, e só numa instituição', () => {
        expect(mountFor('institutional').get('[data-test="unassigned-classes"]').text()).toBe('As turmas novas ficam sem professor até o responsável as atribuir.');
        expect(mountFor('personal').find('[data-test="unassigned-classes"]').exists()).toBe(false);
    });
});

describe('imports/data/Preview — apreciação rápida não reposta', () => {
    it('diz no resultado quantas apreciações rápidas ficaram por repor', () => {
        const text = mountFollowupPreview({ quick_ratings_not_restored: 2 }).text();

        expect(text).toContain('Apreciações rápidas (a escala não está disponível)');
        expect(text).toContain('2 não repostas');
    });
});

describe('imports/data/Preview — acompanhamento dos registos (v15)', () => {
    it('mostra os dois domínios, o conflito com a frase do plano e o restauro incompleto à parte da autoria', () => {
        const wrapper = mountFollowupPreview();
        const text = wrapper.text();

        expect(text).toContain('Casos de acompanhamento dos registos');
        expect(text).toContain('Marcações «Registado no Inovar»');
        expect(text).toContain('Faltas de material · 7.º Z · 1.º Período');
        expect(text).toContain('outra informação de alerta');

        const warnings = wrapper.find('[data-test="restore-warnings"]');
        expect(warnings.text()).toContain('Restauro incompleto');
        expect(warnings.text()).toContain('1 registo');
        expect(warnings.text()).not.toContain('registo(s)');
        expect(warnings.text()).not.toContain('autoria');
        expect(text).toContain('Autoria original');
    });

    it('resume o que foi criado e quantas marcações ficaram incompletas', () => {
        const text = mountFollowupPreview({
            record_followup_cases_created: 2,
            record_followup_confirmations_created: 3,
            record_followup_confirmations_incomplete: 1,
        }).text();

        expect(text).toContain('Casos de acompanhamento dos registos');
        expect(text).toContain(
            'Marcações restauradas sem todas as ocorrências',
        );
        // Plural certo e neutro: «2 registos criados», nunca «2 criados» com um nome feminino.
        expect(text).toContain('2 registos criados');
    });
});

describe('imports/data/Preview — recusas de linhas filhas', () => {
    it('lista cada recusa em «Pontos a rever» com o nome do domínio e a frase do validador', () => {
        const text = mountPreview().text();

        expect(text).toContain('Pontos a rever');
        expect(text).toContain('Pontuações');
        expect(text).toContain('Alocações de itens a domínios');
        expect(text).toContain('Respostas de autoavaliação');
        expect(text).toContain('Pesos dos domínios nos perfis');
        expect(text).toContain('Aulas canceladas');
        expect(text.split(SENTENCE)).toHaveLength(6);
    });

    it('nunca mostra um traço solto no lugar do nome de um domínio escondido da tabela', () => {
        const items = mountPreview().findAll('li');
        const issues = items.filter((li) => li.text().includes(SENTENCE));

        expect(issues).toHaveLength(5);
        issues.forEach((li) => expect(li.text().startsWith('—')).toBe(false));
    });

    it('diz porque é que a confirmação não importou — por exemplo, restauros suspensos durante a recuperação', () => {
        const message =
            'O restauro de cópias de segurança está temporariamente suspenso, enquanto a autoavaliação está só de leitura. Nada foi importado; a cópia carregada fica guardada e pode ser confirmada mais tarde.';
        formErrors.import = message;

        const alert = mountPreview().get('[data-test="import-error"]');

        expect(alert.attributes('role')).toBe('alert');
        expect(alert.text()).toBe(message);
    });

    it('sem erro de confirmação, não mostra aviso', () => {
        expect(mountPreview().find('[data-test="import-error"]').exists()).toBe(
            false,
        );
    });
});

describe('imports/data/Preview — numeração das lições em conflito com o destino', () => {
    const message =
        'A aula de 22/10/2026 (8.º F) do ficheiro tem a Lição 12, que no destino já é da aula de 23/10/2026. Corrija o número no destino ou restaure noutra conta.';

    function mountBlocked(blocking: string[]) {
        const wrapper = mount(Preview, {
            props: {
                dataImport: {
                    ulid: '01J0000000000000000000000C',
                    status: 'pending',
                    status_label: 'Por confirmar',
                    original_filename: 'backup.zip',
                    source_schema_version: 18,
                    source_app_version: '0.169.0',
                    source_generated_at: null,
                    source_organization: null,
                    summary: null,
                    failure_reason: null,
                },
                destination: { name: 'Org fictícia', type: 'personal' },
                plan: {
                    rows: {},
                    counts: {
                        lessons: {
                            new: 3,
                            existing: 0,
                            conflict: 0,
                            invalid: 0,
                            unsupported: 0,
                        },
                    },
                    can_confirm: blocking.length === 0,
                    blocking,
                },
            },
        });

        wrappers.push(wrapper);

        return wrapper;
    }

    it('mostra os conflitos em destaque e não deixa confirmar', () => {
        const wrapper = mountBlocked([message]);
        const alert = wrapper.get('[data-test="restore-blocking"]');

        expect(alert.attributes('role')).toBe('alert');
        expect(alert.text()).toContain(message);
        expect(alert.text()).toContain('nada é gravado');
        expect(wrapper.text()).toContain('Resolva os pontos assinalados');
        expect(wrapper.find('button[disabled]').exists()).toBe(true);
    });

    it('sem conflitos, não mostra o aviso e deixa importar', () => {
        const wrapper = mountBlocked([]);

        expect(wrapper.find('[data-test="restore-blocking"]').exists()).toBe(
            false,
        );
        expect(wrapper.text()).toContain('Importar dados');
    });
});

describe('imports/data/Preview — recuperação de informação eliminada', () => {
    type PlanProp = NonNullable<InstanceType<typeof Preview>['$props']['plan']>;
    type Row = PlanProp['rows'][string][number];
    type CountsProp = PlanProp['counts'][string];

    function mountPlan(
        rows: Record<string, Row[]>,
        counts: Record<string, CountsProp>,
        extra: Record<string, unknown> = {},
        summary: Record<string, unknown> | null = null,
    ) {
        const wrapper = mount(Preview, {
            attachTo: document.body,
            props: {
                dataImport: {
                    ulid: '01J0000000000000000000000D',
                    status: summary === null ? 'pending' : 'imported',
                    status_label:
                        summary === null ? 'Por confirmar' : 'Importado',
                    original_filename: 'backup.zip',
                    source_schema_version: 22,
                    source_app_version: '0.204.0',
                    source_generated_at: null,
                    source_organization: null,
                    summary,
                    failure_reason: null,
                },
                destination: { name: 'Org fictícia', type: 'personal' },
                plan: { rows, counts, can_confirm: false, ...extra } as never,
            },
        });
        wrappers.push(wrapper);

        return wrapper;
    }

    const deletedRows: Record<string, Row[]> = {
        evidence_records: [
            {
                classification: 'deleted',
                reason: null,
                ulid: 'U1',
                recoverable: true,
                recovery_label: 'Registo A · 7.º Z',
            },
            {
                classification: 'deleted',
                reason: null,
                ulid: 'U2',
                recoverable: false,
                recovery_label: 'Registo B',
                recovery_blocked_reason:
                    'Já existe um registo atual equivalente.',
            },
            {
                classification: 'deleted',
                reason: 'filha',
                ulid: 'U3',
                inherited: true,
            },
        ],
        interventions: [
            {
                classification: 'deleted',
                reason: null,
                ulid: 'U4',
                recoverable: true,
                recovery_label: 'Medida C',
            },
        ],
    };
    const deletedCounts = {
        evidence_records: tally({ deleted: 3, existing: 1 }),
        interventions: tally({ deleted: 1 }),
    };

    function plan(extra: Record<string, unknown> = {}) {
        return mountPlan(deletedRows, deletedCounts, {
            fingerprint: 'fp-1',
            ...extra,
        });
    }

    it('um plano antigo, sem campos novos, renderiza como antes', () => {
        const wrapper = mountPreview();

        expect(wrapper.find('[data-test="restore-deleted"]').exists()).toBe(
            false,
        );
        expect(wrapper.text()).toContain('Pontos a rever');
        expect(wrapper.text()).toContain('Importar dados');
    });

    it('distingue Alterados, Eliminados e Conflitos, subtraindo os alterados dos conflitos', () => {
        const wrapper = mountPlan(
            { classifications: [] },
            {
                classifications: tally({
                    new: 2,
                    existing: 4,
                    conflict: 5,
                    changed: 3,
                    deleted: 2,
                    recover: 1,
                }),
            },
        );
        const headers = wrapper.findAll('th').map((th) => th.text());
        const cells = wrapper
            .findAll('tbody tr')
            .find((tr) => tr.text().startsWith('Classificações'))!
            .findAll('td')
            .map((td) => td.text());

        expect(headers).toEqual([
            'Tipo',
            'Novos',
            'Existentes',
            'Alterados',
            'Eliminados',
            'Conflitos',
            'Inválidos',
            'Não suportados',
        ]);
        expect(cells).toEqual([
            'Classificações',
            '2',
            '4',
            '3',
            '3',
            '2',
            '0',
            '0',
        ]);
        expect(wrapper.get('[data-test="counts-legend"]').text()).toContain(
            'mantém-se a versão atual',
        );
    });

    it('um domínio só com eliminados aparece na tabela', () => {
        const wrapper = mountPlan(
            { interventions: [] },
            { interventions: tally({ deleted: 2 }) },
        );

        expect(wrapper.text()).toContain('Estratégias e medidas');
    });

    it('sem linhas eliminadas não mostra a secção', () => {
        expect(
            mountPlan({ lessons: [] }, { lessons: tally({ new: 1 }) })
                .find('[data-test="restore-deleted"]')
                .exists(),
        ).toBe(false);
    });

    it('a opção de recuperar começa desmarcada e a lista escondida', () => {
        const wrapper = plan();

        expect(wrapper.find('[data-test="restore-deleted"]').exists()).toBe(
            true,
        );
        expect(
            wrapper
                .get('[data-test="recover-opt-in"]')
                .attributes('aria-checked'),
        ).toBe('false');
        expect(wrapper.findAll('[data-test="recover-row"]')).toHaveLength(0);
    });

    it('depois do opt-in lista as recuperáveis com checkbox desmarcada e as bloqueadas com motivo, sem checkbox; as herdadas não aparecem', async () => {
        const wrapper = plan();

        await wrapper.get('[data-test="recover-opt-in"]').trigger('click');

        const rows = wrapper.findAll('[data-test="recover-row"]');
        expect(rows).toHaveLength(3);
        expect(rows[0].text()).toContain('Registo A · 7.º Z');
        expect(
            rows[0].get('[role="checkbox"]').attributes('aria-checked'),
        ).toBe('false');
        expect(rows[1].text()).toContain(
            'Já existe um registo atual equivalente.',
        );
        expect(rows[1].find('[role="checkbox"]').exists()).toBe(false);
        expect(
            wrapper.get('[data-test="restore-deleted"]').text(),
        ).not.toContain('filha');
    });

    it('os eliminados não entram em «Pontos a rever»', () => {
        expect(plan().text()).not.toContain('Pontos a rever');
    });

    it('selecionar uma linha ativa o botão mesmo com can_confirm falso, e o POST leva a impressão digital e os ulids', async () => {
        const wrapper = plan();

        expect(wrapper.get('button[disabled]').text()).toContain(
            'Nada novo para importar',
        );

        await wrapper.get('[data-test="recover-opt-in"]').trigger('click');
        await wrapper
            .findAll('[data-test="recover-row"]')[0]
            .get('[role="checkbox"]')
            .trigger('click');

        expect(wrapper.text()).toContain('Importar dados');
        expect(wrapper.text()).not.toContain('Nada novo para importar');

        (
            wrapper.vm as unknown as { confirmImport: () => void }
        ).confirmImport();

        const form = forms.find((f) => 'recover' in f)!;
        expect(form.plan_fingerprint).toBe('fp-1');
        expect(form.recover).toEqual({
            evidence_records: ['U1'],
            interventions: [],
            instruments: [],
            assessment_profiles: [],
        });
        expect(form.post).toHaveBeenCalledWith(
            '/data-imports/01J0000000000000000000000D/confirm',
        );
    });

    it('«Selecionar todos» marca só as recuperáveis do grupo e desmarcar o opt-in limpa a seleção', async () => {
        const wrapper = plan();

        await wrapper.get('[data-test="recover-opt-in"]').trigger('click');
        const selectAll = wrapper
            .findAll('button')
            .filter((b) => b.text() === 'Selecionar todos');
        await selectAll[0].trigger('click');

        const vm = wrapper.vm as unknown as { confirmImport: () => void };
        vm.confirmImport();
        const form = forms.find((f) => 'recover' in f)!;
        expect(form.recover).toMatchObject({ evidence_records: ['U1'] });

        await wrapper.get('[data-test="recover-opt-in"]').trigger('click');
        vm.confirmImport();
        expect(form.recover).toEqual({
            evidence_records: [],
            interventions: [],
            instruments: [],
            assessment_profiles: [],
        });
    });

    it('uma linha alterada diz que fica a versão atual', () => {
        const wrapper = mountPlan(
            {
                instruments: [
                    {
                        classification: 'conflict',
                        changed: true,
                        reason: 'Os dados diferem.',
                        label: 'Teste 1',
                    },
                ],
            },
            { instruments: tally({ conflict: 1, changed: 1 }) },
        );

        expect(wrapper.text()).toContain('Alterado (fica a versão atual)');
        expect(wrapper.text()).toContain('Os dados diferem.');
    });

    it('uma inscrição que mudou de estado tem secção própria: o estado fica, o histórico volta, e não é um ponto a rever', () => {
        const reason =
            'O estado desta inscrição mudou desde a exportação (no backup: «Inscrito»; na conta: «Transferido»).';
        const wrapper = mountPlan(
            {
                enrollments: [
                    {
                        classification: 'conflict',
                        changed: true,
                        history_anchor: true,
                        reason,
                        label: 'Aluno Fictício — 7.º Z',
                        ulid: 'E1',
                    },
                    { classification: 'existing', reason: null, ulid: 'E2' },
                ],
                student_item_scores: [
                    {
                        classification: 'new',
                        reason: null,
                        history_recovery: true,
                    },
                    {
                        classification: 'new',
                        reason: null,
                        history_recovery: true,
                    },
                    { classification: 'new', reason: null },
                ],
                classifications: [
                    {
                        classification: 'new',
                        reason: null,
                        history_recovery: true,
                        ulid: 'C1',
                    },
                ],
            },
            {
                enrollments: tally({ conflict: 1, changed: 1, existing: 1 }),
                student_item_scores: tally({ new: 3 }),
                classifications: tally({ new: 1 }),
            },
            { can_confirm: true },
        );

        const section = wrapper.get('[data-test="history-recovery"]');
        expect(section.get('[data-test="history-state"]').text()).toContain(
            'conta: 1.',
        );
        expect(section.get('[data-test="history-state"]').text()).toContain(
            'Nenhum aluno é reinscrito nem reativado',
        );
        expect(section.get('[data-test="history-records"]').text()).toContain(
            '2 · Pontuações',
        );
        expect(section.get('[data-test="history-records"]').text()).toContain(
            '1 · Classificações',
        );
        expect(
            section.findAll('[data-test="history-anchor-row"]'),
        ).toHaveLength(1);
        expect(section.text()).toContain('Aluno Fictício — 7.º Z');
        expect(section.text()).toContain(
            'não permite, por si, lançar novas avaliações',
        );
        expect(wrapper.text()).not.toContain('Pontos a rever');
    });

    it('uma turma ou um aluno que mudaram (mesma identidade) ficam com os dados atuais, o histórico volta, e não são pontos a rever', () => {
        const wrapper = mountPlan(
            {
                classes: [
                    {
                        classification: 'conflict',
                        changed: true,
                        history_anchor: true,
                        reason: 'Esta turma mudou desde a exportação (a designação).',
                        label: '7.º Z',
                        ulid: 'K1',
                    },
                ],
                students: [
                    {
                        classification: 'conflict',
                        changed: true,
                        history_anchor: true,
                        reason: 'Os dados deste aluno mudaram desde a exportação (o nome).',
                        pseudonym_code: 'F01',
                        ulid: 'S1',
                    },
                    {
                        classification: 'conflict',
                        reason: 'Já existe nesta conta outro aluno com o mesmo código.',
                        pseudonym_code: 'F02',
                        ulid: 'S2',
                    },
                ],
                enrollments: [
                    {
                        classification: 'new',
                        reason: null,
                        history_recovery: true,
                        ulid: 'E9',
                    },
                ],
            },
            {
                classes: tally({ conflict: 1, changed: 1 }),
                students: tally({ conflict: 2, changed: 1 }),
                enrollments: tally({ new: 1 }),
            },
            { can_confirm: true },
        );

        const section = wrapper.get('[data-test="history-recovery"]');
        expect(section.text()).toContain(
            'Turmas, alunos ou inscrições que mudaram depois da exportação',
        );
        expect(
            section.get('[data-test="history-state-classes"]').text(),
        ).toContain('conta: 1.');
        expect(
            section.get('[data-test="history-state-classes"]').text(),
        ).toContain('Nenhuma turma é renomeada');
        expect(
            section.get('[data-test="history-state-students"]').text(),
        ).toContain('Nenhum nome nem código é alterado');
        expect(section.get('[data-test="history-records"]').text()).toContain(
            '1 · Inscrições',
        );
        const rows = section.findAll('[data-test="history-anchor-row"]');
        expect(rows).toHaveLength(2);
        expect(rows[0].text()).toContain('Turma 7.º Z');
        expect(rows[1].text()).toContain('Aluno F01');
        // A correspondência só pelo código é ambígua: continua a ser um ponto a rever.
        expect(wrapper.text()).toContain('Pontos a rever');
        expect(wrapper.text()).toContain(
            'Já existe nesta conta outro aluno com o mesmo código.',
        );
    });

    it('o resumo diz quantas turmas e alunos mantiveram os dados atuais', () => {
        const text = mountPlan(
            {},
            {},
            {},
            {
                history_reference_classes: 1,
                history_reference_students: 3,
                history_records_recovered: 4,
            },
        ).text();

        expect(text).toContain('Turmas que mantiveram os dados atuais');
        expect(text).toContain('Alunos que mantiveram os dados atuais');
        expect(text).toContain('3 sem alteração');
    });

    it('sem inscrições que mudaram de estado, a secção não aparece', () => {
        expect(plan().find('[data-test="history-recovery"]').exists()).toBe(
            false,
        );
    });

    it('o resumo diz quantas inscrições mantiveram o estado e quanto histórico voltou', () => {
        const text = mountPlan(
            {},
            {},
            {},
            { history_reference_enrollments: 2, history_records_recovered: 9 },
        ).text();

        expect(text).toContain(
            'Histórico recuperado sem alterar os dados atuais',
        );
        expect(text).toContain('2 sem alteração');
        expect(text).toContain('9 recuperados');
    });

    it('o resumo mostra o que foi recuperado', () => {
        const text = mountPlan(
            {},
            {},
            {},
            {
                evidence_records_recovered: 2,
                interventions_recovered: 0,
                instruments_recovered: 1,
            },
        ).text();

        expect(text).toContain('Informação eliminada recuperada');
        expect(text).toContain('2 recuperados');
        expect(text).toContain('1 recuperados');
    });
});

describe('imports/data/Preview — pautas guardadas omitidas por tamanho (v25)', () => {
    function mountOmitted(omitted: boolean) {
        const wrapper = mount(Preview, {
            props: {
                dataImport: {
                    ulid: '01J0000000000000000000000D',
                    status: 'pending',
                    status_label: 'Por confirmar',
                    original_filename: 'backup.zip',
                    source_schema_version: 25,
                    source_app_version: '0.207.0',
                    source_generated_at: null,
                    source_organization: null,
                    evaluation_sheets_omitted: omitted,
                    summary: null,
                    failure_reason: null,
                },
                destination: { name: 'Org fictícia', type: 'personal' },
                plan: { rows: {}, counts: {}, can_confirm: true },
            },
        });
        wrappers.push(wrapper);

        return wrapper;
    }

    it('diz que o histórico das pautas não vinha no ficheiro, sem ser um erro', () => {
        const wrapper = mountOmitted(true);

        expect(wrapper.find('[data-test="sheets-omitted"]').text()).toContain(
            'não vinha neste ficheiro',
        );
        expect(wrapper.find('[role="alert"]').exists()).toBe(false);
    });

    it('sem a marca não diz nada', () => {
        expect(
            mountOmitted(false).find('[data-test="sheets-omitted"]').exists(),
        ).toBe(false);
    });

    function mountImported(omitted: boolean) {
        const wrapper = mount(Preview, {
            props: {
                dataImport: {
                    ulid: '01J0000000000000000000000E',
                    status: 'imported',
                    status_label: 'Importado',
                    original_filename: 'backup.zip',
                    source_schema_version: 25,
                    source_app_version: '0.207.0',
                    source_generated_at: null,
                    source_organization: null,
                    evaluation_sheets_omitted: omitted,
                    summary: null,
                    failure_reason: null,
                },
                destination: { name: 'Org fictícia', type: 'personal' },
                plan: null,
            },
        });
        wrappers.push(wrapper);

        return wrapper;
    }

    it('no ecrã de importação concluída repete que o ficheiro vinha sem o histórico das pautas', () => {
        const note = mountImported(true).find(
            '[data-test="sheets-omitted-done"]',
        );

        expect(note.text()).toContain(
            'não trazia o histórico das pautas guardadas',
        );
        expect(note.text()).toContain('não foram restaurados');
    });

    it('no ecrã de importação concluída, sem a marca, não diz nada', () => {
        expect(
            mountImported(false)
                .find('[data-test="sheets-omitted-done"]')
                .exists(),
        ).toBe(false);
    });
});

describe('imports/data/Preview — leituras que fundamentaram estratégias (v53)', () => {
    it('conta-as no plano e no resumo do que foi criado', () => {
        const pending = mount(Preview, {
            props: {
                dataImport: {
                    ulid: '01J0000000000000000000000E',
                    status: 'pending',
                    status_label: 'Por confirmar',
                    original_filename: 'backup.zip',
                    source_schema_version: 53,
                    source_app_version: '0.287.0',
                    source_generated_at: null,
                    source_organization: null,
                    summary: null,
                    failure_reason: null,
                },
                destination: { name: 'Org fictícia', type: 'personal' },
                plan: {
                    rows: {
                        intervention_reading_anchors: [
                            {
                                classification: 'new',
                                reason: null,
                                label: 'Estratégia fictícia',
                            },
                        ],
                    },
                    counts: { intervention_reading_anchors: tally({ new: 1 }) },
                    can_confirm: true,
                },
            },
        });
        wrappers.push(pending);

        expect(pending.text()).toContain(
            'Leituras que fundamentaram estratégias',
        );

        const imported = mountFollowupPreview({
            intervention_reading_anchors_created: 2,
        });

        expect(imported.text()).toContain(
            'Leituras que fundamentaram estratégias',
        );
    });
});

describe('imports/data/Preview — o que muda nos resultados (v62)', () => {
    it('mostra o efeito nos resultados num painel próprio, longe da autoria', () => {
        const wrapper = mount(Preview, {
            props: {
                dataImport: {
                    ulid: '01J0000000000000000000000D',
                    status: 'pending',
                    status_label: 'Por confirmar',
                    original_filename: 'backup.zip',
                    source_schema_version: 62,
                    source_app_version: '0.335.23',
                    source_generated_at: null,
                    source_organization: null,
                    summary: null,
                    failure_reason: null,
                },
                destination: { name: 'Org fictícia', type: 'personal' },
                plan: {
                    rows: {
                        subject_participations: [
                            {
                                classification: 'new',
                                reason: null,
                                results_notice:
                                    'Este aluno já está nesta conta: restaurar este período sem frequência retira-o dos resultados da turma nessas datas.',
                            },
                        ],
                    },
                    counts: { subject_participations: tally({ new: 1 }) },
                    can_confirm: true,
                },
            },
        });
        wrappers.push(wrapper);

        const panel = wrapper.find('[data-test="results-notices"]');
        expect(panel.text()).toContain('O que muda nos resultados');
        expect(panel.text()).toContain('1 registo(s)');
        expect(wrapper.text()).not.toContain('Autoria original');
        expect(wrapper.text()).toContain(
            'Períodos sem frequência da disciplina',
        );
    });
});

describe('imports/data/Preview — disciplinas com o mesmo nome', () => {
    function mountWith(plan: Record<string, unknown>) {
        const wrapper = mount(Preview, {
            props: {
                dataImport: {
                    ulid: '01J0000000000000000000000A',
                    status: 'pending',
                    status_label: 'Por confirmar',
                    original_filename: 'backup.json',
                    source_schema_version: 61,
                    source_app_version: null,
                    source_generated_at: null,
                    source_organization: null,
                    summary: null,
                    failure_reason: null,
                },
                destination: { name: 'Org fictícia', type: 'personal' },
                plan: {
                    rows: {
                        classes: [
                            {
                                classification: 'new',
                                reason: null,
                                label: '7.º A',
                            },
                        ],
                    },
                    counts: { classes: tally({ new: 1 }) },
                    can_confirm: true,
                    ...plan,
                },
            },
        });
        wrappers.push(wrapper);

        return wrapper;
    }

    const pendingGroup = {
        key: 'subject-g1',
        name: 'Matemática',
        needs_decision: true,
        candidates: [
            {
                key: 'file:A',
                ulid: 'A',
                code: 'MAT7',
                origin: 'file',
                in_destination: false,
                destination_classes: [],
            },
            {
                key: 'file:B',
                ulid: 'B',
                code: 'MAT8',
                origin: 'file',
                in_destination: false,
                destination_classes: [],
            },
        ],
        components: [
            {
                key: 'elements-1',
                automatic: null,
                choice: null,
                classes: [
                    { label: '7.º A', academic_year: '2026/2027', students: 2 },
                ],
                profiles: [],
                domains: [],
            },
        ],
    };

    it('sem disciplinas homónimas não há nenhum passo a mais', () => {
        const wrapper = mountWith({
            subject_ambiguities: [],
            subject_pending: 0,
        });

        expect(wrapper.find('[data-test="subject-homonyms"]').exists()).toBe(
            false,
        );
        expect(wrapper.text()).toContain('Importar dados');
    });

    it('um grupo resolvido sem o professor também não pede nada', () => {
        const wrapper = mountWith({
            subject_ambiguities: [
                {
                    ...pendingGroup,
                    needs_decision: false,
                    components: [
                        {
                            ...pendingGroup.components[0],
                            automatic: 'existing',
                            choice: 'file:A',
                        },
                    ],
                },
            ],
            subject_pending: 0,
        });

        expect(wrapper.find('[data-test="subject-homonyms"]').exists()).toBe(
            false,
        );
        expect(
            wrapper.find('[data-test="subject-homonyms-automatic"]').exists(),
        ).toBe(true);
    });

    it('com uma decisão por tomar, explica, oferece a janela e não deixa importar', () => {
        const wrapper = mountWith({
            subject_ambiguities: [pendingGroup],
            subject_pending: 1,
            can_confirm: false,
        });
        const card = wrapper.get('[data-test="subject-homonyms"]');

        expect(card.text()).toContain(
            'mais do que uma disciplina «Matemática»',
        );
        expect(card.text()).toContain('nada é restaurado');
        expect(card.text()).toContain(
            'Os limites do plano são verificados depois da escolha.',
        );
        expect(wrapper.get('[data-test="subject-homonyms-open"]').text()).toBe(
            'Indicar a correspondência',
        );
        expect(wrapper.text()).toContain(
            'Indique a correspondência das disciplinas',
        );
    });
});
