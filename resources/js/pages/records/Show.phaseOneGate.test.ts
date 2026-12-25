import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, reactive } from 'vue';
import Show from './Show.vue';

/**
 * Esquema 57, passo A (plano, correção 2): com a Fase 1 desligada no servidor
 * (`phaseOneEnabled` falso ou ausente), o ecrã não oferece nada de novo — os
 * três tipos, as frases, os materiais, «Não aplicável» e a advertência ao
 * registar —, mas um registo que já os tem continua a mostrá-los para se
 * corrigir. O servidor recusa o mesmo (RecordPhaseOneGateTest).
 */

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { post: vi.fn(), put: vi.fn(), delete: vi.fn(), get: vi.fn(), on: vi.fn(() => () => {}), visit: vi.fn(), reload: vi.fn() },
    usePage: () => ({ props: {} }),
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            // A cópia do que seria enviado, no momento do envio.
            post: vi.fn(() => JSON.parse(JSON.stringify(form))),
            put: vi.fn(),
            reset: vi.fn(),
            clearErrors: vi.fn(),
        });

        return form;
    },
}));

type FormLike = {
    kind: string;
    description: string;
    quick_phrases: string[];
    materials: string[];
    unavailability_reason: string | null;
    lesson_id: number | null;
    post: ReturnType<typeof vi.fn>;
    put: ReturnType<typeof vi.fn>;
};

// O que o servidor envia com a chave desligada: os tipos novos com `offered: false`.
const KINDS = [
    { value: 'note', label: 'Nota', group: 'other', group_label: 'Outros' },
    { value: 'homework', label: 'TPC', group: 'learning', group_label: 'Aprendizagem', warning_eligible: true },
    { value: 'lateness', label: 'Atraso', group: 'attendance', group_label: 'Assiduidade', description_optional: true, warning_eligible: true },
    { value: 'missing_material', label: 'Falta de material', group: 'attendance', group_label: 'Assiduidade', description_optional: true, warning_eligible: true },
    { value: 'equipment_unavailable', label: 'Equipamento indisponível', group: 'attendance', group_label: 'Assiduidade', description_optional: true, offered: false },
    { value: 'behaviour_observation', label: 'Observação comportamental', group: 'behaviour', group_label: 'Comportamento', description_optional: true, warning_eligible: true, offered: false },
    { value: 'engagement', label: 'Empenho', group: 'learning', group_label: 'Aprendizagem', description_optional: true, offered: false },
];

const QUICK_PHRASES = {
    behaviour_observation: [
        {
            key: 'disruption',
            label: 'Perturbação',
            phrases: [
                { key: 'disruption.talked_during_explanation', text: 'Conversou durante a explicação.' },
                { key: 'disruption.interrupted_repeatedly', text: 'Interrompeu repetidamente a aula.' },
            ],
        },
        {
            key: 'devices',
            label: 'Equipamentos',
            phrases: [{ key: 'devices.phone_without_permission', text: 'Utilizou o telemóvel sem autorização.' }],
        },
    ],
    engagement: [
        {
            key: 'engagement',
            label: null,
            phrases: [
                { key: 'engagement.a', text: 'Frase A.' },
                { key: 'engagement.b', text: 'Frase B.' },
                { key: 'engagement.c', text: 'Frase C.' },
                { key: 'engagement.d', text: 'Frase D.' },
                { key: 'engagement.e', text: 'Frase E.' },
                { key: 'engagement.f', text: 'Frase F.' },
            ],
        },
    ],
};

const MATERIALS = [
    { key: 'textbook', label: 'Manual escolar', custom: false },
    { key: 'daily_notebook', label: 'Caderno diário', custom: false },
    { key: 'digital_kit_laptop', label: 'Kit digital — computador portátil', custom: false },
];

const REASONS = [
    { value: 'broken', label: 'Avariado' },
    { value: 'not_assigned', label: 'Ainda não atribuído' },
];

const wrappers: VueWrapper[] = [];

function mountShow(overrides: Record<string, unknown> = {}) {
    const wrapper = mount(Show, {
        props: {
            schoolClass: { ulid: 'class-1', label: '7.º A', subject: 'Português' },
            enrollments: [{ id: 1, name: 'Maria Silva' }],
            activeEnrollmentIds: [1],
            domains: [],
            kinds: KINDS,
            phaseOneEnabled: false,
            severities: [],
            materials: MATERIALS,
            quickPhrases: QUICK_PHRASES,
            unavailabilityReasons: REASONS,
            records: [],
            consultation: { year: 'year-1', class: 'class-1' },
            ai: { available: false, reason: null },
            ...overrides,
        },
        attachTo: document.body,
    });
    wrappers.push(wrapper);

    return wrapper;
}

function formOf(wrapper: VueWrapper): FormLike {
    return (wrapper.vm as unknown as { form: FormLike }).form;
}

async function chooseKind(wrapper: VueWrapper, kind: string) {
    await wrapper.find('select').setValue(kind);
}

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

function row(overrides: Record<string, unknown>) {
    return {
        ulid: 'R1', kind: 'lateness', kind_label: 'Atraso', enrollment_id: 1, domain_id: null, disciplinary_severity: null,
        disciplinary_severity_label: null, homework_status: null, participation_level: null, activity_evaluation: null,
        activity_include_in_report: null, quick_phrases: [], materials: [], lesson_id: null, detail_label: null, description: '',
        student: 'Maria Silva', domain: null, occurred_at: '2026-11-20T00:00:00+00:00',
        ...overrides,
    };
}

function kindOptions(wrapper: VueWrapper): string[] {
    return wrapper.find('select').findAll('option').map((option) => option.attributes('value') ?? '');
}

describe('records Show — Fase 1 desligada (passo A)', () => {
    it('never offers the three new kinds for a new record', () => {
        const wrapper = mountShow();

        expect(kindOptions(wrapper)).toEqual(expect.arrayContaining(['note', 'lateness', 'missing_material']));
        expect(kindOptions(wrapper)).not.toContain('engagement');
        expect(kindOptions(wrapper)).not.toContain('behaviour_observation');
        expect(kindOptions(wrapper)).not.toContain('equipment_unavailable');
    });

    it('treats a missing flag as off: nothing new is offered', () => {
        const wrapper = mountShow({ phaseOneEnabled: undefined });

        expect(kindOptions(wrapper)).not.toContain('engagement');
    });

    it('offers no material chip and no «Aplicar advertência» when recording a missing material', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'missing_material');
        const studentsButton = wrapper.findAll('button').find((button) => button.text() === 'Alunos');
        await studentsButton!.trigger('click');
        await wrapper.find('input[type="checkbox"][value="1"]').setValue(true);

        expect(wrapper.findAll('[data-material]')).toHaveLength(0);
        // Nem a caixa vazia «Materiais em falta — opcional».
        expect(wrapper.find('[data-test="materials"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="apply-warning"]').exists()).toBe(false);
    });

    it('a record that already has a new kind keeps it, with its own materials only, to be corrected', async () => {
        const record = row({
            ulid: 'R7', kind: 'equipment_unavailable', kind_label: 'Equipamento indisponível', unavailability_reason: 'broken',
            materials: [{ key: 'digital_kit_laptop', label: 'Kit digital — computador portátil' }],
        });
        const wrapper = mountShow({ records: [record], editingRecord: record });
        await nextTick();

        expect(formOf(wrapper).kind).toBe('equipment_unavailable');
        expect(kindOptions(wrapper)).toContain('equipment_unavailable');
        expect(kindOptions(wrapper)).not.toContain('engagement');
        expect(wrapper.findAll('[data-material]').map((chip) => chip.attributes('data-material'))).toEqual(['digital_kit_laptop']);
    });

    it('a corrigir uma ocorrência, a gravidade que já tem lê-se com o seu próprio rótulo (G2 histórico)', async () => {
        const record = row({
            ulid: 'I1', kind: 'incident', kind_label: 'Ocorrência disciplinar', disciplinary_severity: 'g2',
            disciplinary_severity_label: 'Advertência / Falta de material (G2)',
        });
        const wrapper = mountShow({
            kinds: [...KINDS, { value: 'incident', label: 'Ocorrência disciplinar', group: 'behaviour', group_label: 'Comportamento' }],
            severities: [
                { value: 'g2', label: 'Advertência (G2)' },
                { value: 'g3', label: 'Ordem de saída (G3)' },
            ],
            records: [record],
            editingRecord: record,
        });
        await nextTick();

        const severities = wrapper.findAll('select').find((select) => select.find('option[value="g3"]').exists())!;
        expect(severities.find('option[value="g2"]').text()).toBe('Advertência / Falta de material (G2)');
        expect(severities.find('option[value="g3"]').text()).toBe('Ordem de saída (G3)');
    });

    it('a homework being corrected is not offered «Não aplicável», unless it already was', async () => {
        const plain = mountShow({ editingRecord: row({ ulid: 'H1', kind: 'homework', kind_label: 'TPC', homework_status: 'done' }) });
        await nextTick();
        const statuses = (wrapper: VueWrapper) =>
            wrapper
                .findAll('select')
                .find((select) => select.find('option[value="done"]').exists())!
                .findAll('option')
                .map((option) => option.attributes('value'));
        expect(statuses(plain)).not.toContain('not_applicable');

        const already = mountShow({ editingRecord: row({ ulid: 'H2', kind: 'homework', kind_label: 'TPC', homework_status: 'not_applicable' }) });
        await nextTick();
        expect(statuses(already)).toContain('not_applicable');
    });
});
