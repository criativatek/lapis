import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { SupportSessionItem } from '@/lib/activitySessions';
import type { DiaryTagLibrary, DiaryTagOption } from '@/lib/diaryTags';
import SupportSessionForm from './SupportSessionForm.vue';

/**
 * O DIÁRIO COM ETIQUETAS no formulário da sessão (decisão 4 do contributo 1): o fluxo habitual
 * — 2 ou 3 etiquetas, o sumário gerado e uma apreciação — mede-se em TOQUES, e tem de caber em
 * menos de um minuto. O caminho de um toque não muda; nada é obrigatório; o texto escrito
 * pelo professor nunca é apagado sem perguntar.
 */
const requests = vi.hoisted(() => [] as Array<{ method: string; url: string; data: Record<string, unknown> }>);
const pageState = vi.hoisted(() => ({
    props: { auth: { user: { id: 7 } }, impersonating: false } as Record<string, unknown>,
}));

vi.mock('@inertiajs/vue3', () => ({
    router: {
        post: (url: string, data: Record<string, unknown>, options: { onSuccess?: () => void; onFinish?: () => void }) => {
            requests.push({ method: 'post', url, data });
            options.onSuccess?.();
            options.onFinish?.();
        },
        put: (url: string, data: Record<string, unknown>, options: { onSuccess?: () => void; onFinish?: () => void }) => {
            requests.push({ method: 'put', url, data });
            options.onSuccess?.();
            options.onFinish?.();
        },
    },
    usePage: () => pageState,
}));

function tag(ulid: string, label: string, extra: Partial<DiaryTagOption> = {}): DiaryTagOption {
    return { ulid, label, area: null, area_label: null, default_sentence: null, system: true, favourite: false, hidden: false, archived: false, last_used_on: null, ...extra };
}

const library: DiaryTagLibrary = {
    tags: [
        tag('tag-fav', 'Leitura a pares', { system: false, favourite: true, area: 'reading', default_sentence: 'Leu-se a pares.' }),
        tag('tag-reading', 'Reeducação da leitura', { area: 'reading' }),
        tag('tag-money', 'Exercícios com dinheiro', { area: 'mathematics' }),
        tag('tag-emotions', 'Regulação de emoções', { area: 'self_regulation' }),
    ],
    areas: [{ value: 'reading', label: 'Leitura' }],
    appraisals: [
        { value: 'with_difficulty', label: 'Com dificuldade', goal_label: 'Abaixo do esperado' },
        { value: 'with_some_support', label: 'Com algum apoio', goal_label: 'Apoio pontual' },
        { value: 'as_expected', label: 'Conforme esperado', goal_label: 'Dentro do esperado' },
        { value: 'above_expected', label: 'Acima do esperado', goal_label: 'Acima do esperado' },
    ],
};

function session(overrides: Partial<SupportSessionItem> = {}): SupportSessionItem {
    return {
        key: 'activity-act-1-2026-10-13',
        session_ulid: null,
        activity_ulid: 'act-1',
        title: 'Apoio Tutorial',
        kind: 'student_support',
        kind_label: 'Apoio a alunos',
        occurs_on: '2026-10-13',
        starts_at: '2026-10-13T10:00:00+01:00',
        ends_at: '2026-10-13T10:45:00+01:00',
        start_time: '10:00',
        end_time: '10:45',
        school_class: null,
        status: 'planned',
        presentation: 'planned',
        presentation_label: 'Por realizar',
        summary: null,
        has_summary: false,
        session_number: null,
        numbering_enabled: false,
        registrable: true,
        follows_schedule: true,
        modality: 'individual_support',
        modality_label: 'Apoio individual',
        location: null,
        scheduled_minutes: 45,
        duration_minutes: 45,
        next_steps: null,
        share_next_steps: false,
        not_held_reason: null,
        not_held_reason_label: null,
        rescheduled_to: null,
        rescheduled_from: null,
        participants: [
            {
                student: 'stu-1',
                identification: 'Aluno Um',
                presence: null,
                presence_label: null,
                observation: null,
                share: false,
                recorded: false,
                appraisal: null,
                goal_ulids: [],
                goal_options: [
                    { ulid: 'goal-read', description: 'Ler instruções curtas', area: 'reading', area_label: 'Leitura', observed: false },
                    { ulid: 'goal-count', description: 'Contar dinheiro', area: 'mathematics', area_label: 'Matemática', observed: false },
                ],
            },
        ],
        measure_options: [],
        measure_ulids: [],
        tags: [],
        ...overrides,
    };
}

function mountForm(item: SupportSessionItem = session()) {
    return mount(SupportSessionForm, { props: { session: item, reasons: [], library }, attachTo: document.body });
}

describe('SupportSessionForm — diário com etiquetas', () => {
    beforeEach(() => {
        requests.length = 0;
        sessionStorage.clear();
    });

    it('keeps the one-tap path: ONE request and zero fields, even with the library loaded', async () => {
        const wrapper = mountForm();

        await wrapper.find('[data-testid="support-all-present"]').trigger('click');

        expect(requests).toEqual([{ method: 'post', url: '/acompanhamento/diario/sessoes', data: { action: 'done', activity_ulid: 'act-1', occurs_on: '2026-10-13' } }]);
    });

    it('a habitual session — 3 tags, the generated summary and one appraisal — costs 7 taps and one request', async () => {
        const wrapper = mountForm();
        let taps = 0;
        const tap = async (selector: string) => {
            taps++;
            await wrapper.find(selector).trigger('click');
        };

        await tap('[data-tag="tag-fav"]');
        await tap('[data-tag="tag-reading"]');
        await tap('[data-tag="tag-money"]');
        await tap('[data-testid="support-generate-summary"]');
        await tap('[data-testid="support-details-toggle"]');
        await tap('[data-appraisal="as_expected"]');
        await tap('[data-testid="support-all-present"]');

        expect(taps).toBe(7);
        expect(requests).toHaveLength(1);
        expect(requests[0].data).toEqual({
            action: 'done',
            activity_ulid: 'act-1',
            occurs_on: '2026-10-13',
            summary: 'Leu-se a pares. Atividades e estratégias: Reeducação da leitura; Exercícios com dinheiro.',
            tags: ['tag-fav', 'tag-reading', 'tag-money'],
            participants: [{ student: 'stu-1', appraisal: 'as_expected' }],
        });
    });

    it('never overwrites a summary the teacher typed without asking — append or replace on confirmation', async () => {
        const wrapper = mountForm();

        await wrapper.find('[data-testid="support-summary"]').setValue('Escrito por mim.');
        await wrapper.find('[data-tag="tag-reading"]').trigger('click');
        await wrapper.find('[data-testid="support-generate-summary"]').trigger('click');

        const field = wrapper.find('[data-testid="support-summary"]').element as HTMLTextAreaElement;
        expect(field.value).toBe('Escrito por mim.');
        expect(wrapper.find('[data-testid="support-generate-confirm"]').exists()).toBe(true);

        await wrapper.find('[data-testid="support-generate-append"]').trigger('click');
        expect(field.value).toBe('Escrito por mim.\nAtividades e estratégias: Reeducação da leitura.');

        // O texto gerado ainda não mexido substitui-se sem perguntar; depois de editado, pergunta outra vez.
        await wrapper.find('[data-tag="tag-money"]').trigger('click');
        await wrapper.find('[data-testid="support-generate-summary"]').trigger('click');
        expect(field.value).toBe('Atividades e estratégias: Reeducação da leitura; Exercícios com dinheiro.');

        await wrapper.find('[data-testid="support-summary"]').setValue(`${field.value} Correu bem.`);
        await wrapper.find('[data-testid="support-generate-summary"]').trigger('click');
        expect(wrapper.find('[data-testid="support-generate-confirm"]').exists()).toBe(true);
        await wrapper.find('[data-testid="support-generate-cancel"]').trigger('click');
        expect(field.value).toContain('Correu bem.');
    });

    it('suggests the goals of the tags area without choosing them, and records the appraisal in a goal in one explicit tap', async () => {
        const wrapper = mountForm();

        await wrapper.find('[data-tag="tag-reading"]').trigger('click');
        await wrapper.find('[data-testid="support-details-toggle"]').trigger('click');

        const suggested = wrapper.findAll('[data-testid="support-goal-suggested"]');
        expect(suggested).toHaveLength(1);
        expect(wrapper.find('[data-goal="goal-read"]').attributes('aria-pressed')).toBe('false');

        await wrapper.find('[data-goal="goal-read"]').trigger('click');
        // Sem apreciação não há o que registar; e antes de realizada também não.
        expect(wrapper.find('[data-record-goal="goal-read"]').exists()).toBe(false);

        await wrapper.find('[data-appraisal="with_some_support"]').trigger('click');
        await wrapper.setProps({ session: { ...session(), status: 'done', presentation: 'done', session_ulid: 'ses-1', key: 'activity-act-1-2026-10-13' } });
        const record = wrapper.find('[data-record-goal="goal-read"]');
        expect(record.text()).toContain('Apoio pontual');

        await record.trigger('click');
        await wrapper.find('[data-testid="support-save"]').trigger('click');

        expect(requests[0].data.participants).toEqual([
            { student: 'stu-1', appraisal: 'with_some_support', goals: ['goal-read'], record_goals: ['goal-read'] },
        ]);
    });

    it('offers no appraisal for an absent student and says when a goal was already recorded from the session', async () => {
        const recorded = session({
            status: 'done',
            presentation: 'done',
            session_ulid: 'ses-1',
            participants: [{ ...session().participants[0], presence: 'present', appraisal: 'as_expected', goal_ulids: ['goal-read'], goal_options: [{ ulid: 'goal-read', description: 'Ler', area: 'reading', area_label: 'Leitura', observed: true }] }],
        });
        const wrapper = mountForm(recorded);

        expect(wrapper.find('[data-testid="support-goal-observed"]').exists()).toBe(true);
        expect(wrapper.find('[data-record-goal="goal-read"]').exists()).toBe(false);

        await wrapper.find('[data-presence="absent"]').trigger('click');
        expect(wrapper.find('[data-testid="support-details"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="support-details-toggle"]').exists()).toBe(false);
    });

    it('keeps every new target at least 44 px and nothing wider than a 375 px screen', async () => {
        const wrapper = mountForm();
        await wrapper.find('[data-testid="support-details-toggle"]').trigger('click');

        for (const button of [...wrapper.findAll('[data-tag]'), ...wrapper.findAll('[data-appraisal]'), ...wrapper.findAll('[data-goal]')]) {
            expect(button.classes()).toContain('min-h-11');
        }

        expect(wrapper.html()).not.toMatch(/min-w-\[(\d{3,})px\]|w-\[(\d{3,})px\]/);
    });

    it('without the library (no module, or another page) the diary section does not appear', () => {
        const wrapper = mount(SupportSessionForm, { props: { session: session(), reasons: [] } });

        expect(wrapper.find('[data-testid="diary-tag-picker"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="support-details-toggle"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="support-generate-summary"]').exists()).toBe(false);
    });
});
