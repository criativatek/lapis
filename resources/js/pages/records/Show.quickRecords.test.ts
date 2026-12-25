import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, reactive } from 'vue';
import Show from './Show.vue';

/**
 * Fase 1 dos registos rápidos — o ecrã da turma (records/Show.vue): frases
 * rápidas sem teclado, materiais, equipamento indisponível, aula associada e o
 * tipo do modo repetido sempre à vista.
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

const KINDS = [
    { value: 'note', label: 'Nota', group: 'other', group_label: 'Outros' },
    { value: 'lateness', label: 'Atraso', group: 'attendance', group_label: 'Assiduidade', description_optional: true },
    { value: 'missing_material', label: 'Falta de material', group: 'attendance', group_label: 'Assiduidade', description_optional: true },
    { value: 'equipment_unavailable', label: 'Equipamento indisponível', group: 'attendance', group_label: 'Assiduidade', description_optional: true },
    { value: 'behaviour_observation', label: 'Observação comportamental', group: 'behaviour', group_label: 'Comportamento', description_optional: true },
    { value: 'engagement', label: 'Empenho', group: 'learning', group_label: 'Aprendizagem', description_optional: true },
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
            // Passo B: a Fase 1 ligada (o passo A prova-se em Show.phaseOneGate.test.ts).
            phaseOneEnabled: true,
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

function phrase(wrapper: VueWrapper, key: string) {
    return wrapper.find(`[data-phrase="${key}"]`);
}

function textarea(wrapper: VueWrapper) {
    return wrapper.find('textarea').element as HTMLTextAreaElement;
}

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

describe('records Show — frases rápidas (Fase 1)', () => {
    it('shows the phrases of «Observação comportamental» at once, grouped, as toggle buttons — the description is never focused', async () => {
        const wrapper = mountShow();

        expect(wrapper.find('[data-test="quick-phrases"]').exists()).toBe(false);

        await chooseKind(wrapper, 'behaviour_observation');

        const fieldset = wrapper.find('[data-test="quick-phrases"]');
        expect(fieldset.exists()).toBe(true);
        expect(fieldset.text()).toContain('Perturbação');
        expect(fieldset.text()).toContain('Equipamentos');

        const chip = phrase(wrapper, 'disruption.talked_during_explanation');
        expect(chip.element.tagName).toBe('BUTTON');
        expect(chip.attributes('type')).toBe('button');
        expect(chip.attributes('aria-pressed')).toBe('false');
        expect(chip.classes()).toContain('min-h-11');

        (chip.element as HTMLButtonElement).focus();
        await chip.trigger('click');

        expect(chip.attributes('aria-pressed')).toBe('true');
        expect(document.activeElement).toBe(chip.element);
        expect(document.activeElement).not.toBe(textarea(wrapper));
    });

    it('two phrases fill the description, joined by a space, and both keys are sent', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'behaviour_observation');

        await phrase(wrapper, 'disruption.talked_during_explanation').trigger('click');
        await phrase(wrapper, 'devices.phone_without_permission').trigger('click');

        expect(textarea(wrapper).value).toBe('Conversou durante a explicação. Utilizou o telemóvel sem autorização.');

        await wrapper.find('form').trigger('submit');

        const form = formOf(wrapper);
        expect(form.post).toHaveBeenCalledTimes(1);
        expect(form.post.mock.calls[0][0]).toBe('/classes/class-1/records');
        const sent = form.post.mock.results[0].value as FormLike;
        expect(sent.kind).toBe('behaviour_observation');
        expect(sent.quick_phrases).toEqual(['disruption.talked_during_explanation', 'devices.phone_without_permission']);
        expect(sent.description).toBe('Conversou durante a explicação. Utilizou o telemóvel sem autorização.');
    });

    it('unselecting a phrase while the text still follows the phrases takes it out', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'behaviour_observation');

        await phrase(wrapper, 'disruption.talked_during_explanation').trigger('click');
        await phrase(wrapper, 'disruption.interrupted_repeatedly').trigger('click');
        await phrase(wrapper, 'disruption.talked_during_explanation').trigger('click');

        expect(textarea(wrapper).value).toBe('Interrompeu repetidamente a aula.');
        expect(formOf(wrapper).quick_phrases).toEqual(['disruption.interrupted_repeatedly']);
    });

    it('after the teacher edits the text, a new phrase is appended — never overwrites — and «Repor frases» restores', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'behaviour_observation');

        const restore = wrapper.find('[data-test="restore-phrases"]');
        // Reserved, never shown before there is something to restore (no layout shift).
        expect(restore.classes()).toContain('invisible');

        await phrase(wrapper, 'disruption.talked_during_explanation').trigger('click');
        expect(restore.classes()).toContain('invisible');

        await wrapper.find('textarea').setValue('Conversou durante a explicação, duas vezes.');
        expect(restore.classes()).not.toContain('invisible');
        expect(restore.attributes('disabled')).toBeUndefined();

        await phrase(wrapper, 'devices.phone_without_permission').trigger('click');

        expect(textarea(wrapper).value).toBe('Conversou durante a explicação, duas vezes. Utilizou o telemóvel sem autorização.');
        expect(formOf(wrapper).quick_phrases).toEqual(['disruption.talked_during_explanation', 'devices.phone_without_permission']);

        await restore.trigger('click');

        expect(textarea(wrapper).value).toBe('Conversou durante a explicação. Utilizou o telemóvel sem autorização.');
        expect(restore.classes()).toContain('invisible');
    });

    it('text typed before any phrase is kept: the phrase is appended to it', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'behaviour_observation');

        await wrapper.find('textarea').setValue('No início da aula.');
        await phrase(wrapper, 'disruption.interrupted_repeatedly').trigger('click');

        expect(textarea(wrapper).value).toBe('No início da aula. Interrompeu repetidamente a aula.');
    });

    it('never shows more than four phrases per group at once; «Mais» reveals the rest and moves focus to the first one revealed', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'engagement');

        expect(wrapper.findAll('[data-phrase]')).toHaveLength(4);

        const more = wrapper.findAll('button').find((button) => button.text().startsWith('Mais'));
        expect(more?.text()).toBe('Mais (2)');

        await more!.trigger('click');
        await nextTick();

        expect(wrapper.findAll('[data-phrase]')).toHaveLength(6);
        expect(document.activeElement).toBe(phrase(wrapper, 'engagement.e').element);
        expect(wrapper.findAll('button').some((button) => button.text().startsWith('Mais'))).toBe(false);
    });

    it('changing the kind drops the phrases of the previous one, and the text that only mirrored them', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'behaviour_observation');
        await phrase(wrapper, 'disruption.interrupted_repeatedly').trigger('click');

        await chooseKind(wrapper, 'lateness');

        expect(formOf(wrapper).quick_phrases).toEqual([]);
        expect(textarea(wrapper).value).toBe('');
        expect(wrapper.find('[data-test="quick-phrases"]').exists()).toBe(false);
    });
});

describe('records Show — materiais e equipamento indisponível (Fase 1)', () => {
    it('«Falta de material» offers the effective list as multi-select chips and sends the keys', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'missing_material');

        const chips = wrapper.findAll('[data-material]');
        expect(chips.map((chip) => chip.text())).toEqual(['Manual escolar', 'Caderno diário', 'Kit digital — computador portátil']);

        await wrapper.find('[data-material="textbook"]').trigger('click');
        await wrapper.find('[data-material="daily_notebook"]').trigger('click');

        expect(wrapper.find('[data-material="textbook"]').attributes('aria-pressed')).toBe('true');
        expect(wrapper.find('[data-material="digital_kit_laptop"]').attributes('aria-pressed')).toBe('false');

        // Optional for a missing material: the submit is never blocked by it.
        expect(wrapper.find('button[type="submit"]').attributes('disabled')).toBeUndefined();

        await wrapper.find('form').trigger('submit');

        const sent = formOf(wrapper).post.mock.results[0].value as FormLike;
        expect(sent.materials).toEqual(['textbook', 'daily_notebook']);
        expect(sent.unavailability_reason).toBeNull();
    });

    it('«Equipamento indisponível» requires a reason and at least one item, and says it is not the student\u2019s non-compliance', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'equipment_unavailable');

        expect(wrapper.find('[data-test="equipment-hint"]').text()).toContain('Não conta como incumprimento do aluno.');

        const submit = wrapper.find('button[type="submit"]');
        expect(submit.attributes('disabled')).toBeDefined();

        await wrapper.find('[data-material="digital_kit_laptop"]').trigger('click');
        expect(submit.attributes('disabled')).toBeDefined();

        await wrapper.find('input[type="radio"][value="broken"]').setValue(true);
        expect(submit.attributes('disabled')).toBeUndefined();

        await wrapper.find('form').trigger('submit');

        const sent = formOf(wrapper).post.mock.results[0].value as FormLike;
        expect(sent.kind).toBe('equipment_unavailable');
        expect(sent.unavailability_reason).toBe('broken');
        expect(sent.materials).toEqual(['digital_kit_laptop']);
    });

    it('never submits an equipment record without a reason', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'equipment_unavailable');
        await wrapper.find('[data-material="textbook"]').trigger('click');

        await wrapper.find('form').trigger('submit');

        expect(formOf(wrapper).post).not.toHaveBeenCalled();
    });

    it('leaving the kind drops the materials and the reason', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'equipment_unavailable');
        await wrapper.find('[data-material="textbook"]').trigger('click');
        await wrapper.find('input[type="radio"][value="broken"]').setValue(true);

        await chooseKind(wrapper, 'note');

        expect(formOf(wrapper).materials).toEqual([]);
        expect(formOf(wrapper).unavailability_reason).toBeNull();
    });

    it('the record list shows the materials and, for equipment, the reason', () => {
        const row = {
            ulid: 'R1', kind: 'equipment_unavailable', kind_label: 'Equipamento indisponível', enrollment_id: 1, domain_id: null,
            disciplinary_severity: null, disciplinary_severity_label: null, homework_status: null, participation_level: null,
            activity_evaluation: null, activity_include_in_report: null, unavailability_reason: 'broken', unavailability_reason_label: 'Avariado',
            quick_phrases: [], materials: [{ key: 'textbook', label: 'Manual escolar' }, { key: 'daily_notebook', label: 'Caderno diário' }],
            lesson_id: null, detail_label: null, description: '', student: 'Maria Silva', domain: null, occurred_at: '2026-12-10T00:00:00+00:00',
        };
        const wrapper = mountShow({ records: [row] });

        const materials = wrapper.find('[data-test="record-materials"]');
        expect(materials.text()).toContain('Manual escolar, Caderno diário');
        expect(materials.text()).toContain('Avariado');
    });
});

describe('records Show — aula e modo repetido (Fase 1)', () => {
    const lessonContext = { id: 42, ulid: 'L1', date: '2026-12-01', label: 'Aula n.º 12, 01/12, 10:00' };

    it('a record created from a lesson carries lesson_id', async () => {
        const wrapper = mountShow({ lessonContext });
        await chooseKind(wrapper, 'lateness');

        await wrapper.find('form').trigger('submit');

        const sent = formOf(wrapper).post.mock.results[0].value as FormLike;
        expect(sent.lesson_id).toBe(42);
    });

    it('without a lesson, nothing is associated', async () => {
        const wrapper = mountShow();
        await chooseKind(wrapper, 'lateness');

        await wrapper.find('form').trigger('submit');

        expect((formOf(wrapper).post.mock.results[0].value as FormLike).lesson_id).toBeNull();
    });

    it('editing keeps the lesson the record already had, never the one in the URL', async () => {
        const record = {
            ulid: 'R9', kind: 'lateness', kind_label: 'Atraso', enrollment_id: 1, domain_id: null, disciplinary_severity: null,
            disciplinary_severity_label: null, homework_status: null, participation_level: null, activity_evaluation: null,
            activity_include_in_report: null, quick_phrases: [], materials: [], lesson_id: 7, detail_label: null, description: '',
            student: 'Maria Silva', domain: null, occurred_at: '2026-11-20T00:00:00+00:00',
        };
        const wrapper = mountShow({ lessonContext, editingRecord: record });
        await nextTick();

        expect(formOf(wrapper).lesson_id).toBe(7);
    });

    it('shows the kind being recorded next to «Guardar registo», and keeps it after a save', async () => {
        const wrapper = mountShow();

        expect(wrapper.find('[data-test="recording-kind"]').text()).toBe('A registar: Nota');

        await chooseKind(wrapper, 'lateness');
        expect(wrapper.find('[data-test="recording-kind"]').text()).toBe('A registar: Atraso');

        await wrapper.find('form').trigger('submit');
        const options = formOf(wrapper).post.mock.calls[0][1] as { onSuccess: () => void };
        options.onSuccess();
        await nextTick();

        expect(formOf(wrapper).kind).toBe('lateness');
        expect(wrapper.find('[data-test="recording-kind"]').text()).toBe('A registar: Atraso');
    });

    it('arriving from another lesson ends the repeated mode: the kind goes back to the default', async () => {
        const wrapper = mountShow({ lessonContext });
        await chooseKind(wrapper, 'lateness');

        await wrapper.setProps({ lessonContext: { id: 43, ulid: 'L2', date: '2026-12-02', label: 'Aula n.º 13, 02/12, 10:00' } });

        expect(formOf(wrapper).kind).toBe('note');
        expect(formOf(wrapper).lesson_id).toBe(43);
    });
});
