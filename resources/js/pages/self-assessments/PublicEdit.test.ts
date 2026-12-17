import { mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, reactive } from 'vue';
import type { SelfAssessmentQuestion } from '@/types/self-assessment';
import PublicEdit from './PublicEdit.vue';

const clearHistory = vi.fn();

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    router: { post: vi.fn(), clearHistory: () => clearHistory() },
    useForm: <T extends object>(data: T) => reactive({ ...data, errors: {}, processing: false, post: vi.fn() }),
}));

// The signed page wears the guest layout; the page itself is what is under test.
vi.mock('@/layouts/auth/AuthSimpleLayout.vue', () => ({ default: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }) }));

const question: SelfAssessmentQuestion = {
    id: 1,
    block: 'performance',
    role: 'global',
    domain: null,
    prompt: 'Classificação que proponho para a minha avaliação neste período',
    answer_kind: 'scale',
    levels: [],
    scale: 'Percentagem (0 a 100)',
    answer_level_id: null,
    answer_text: null,
    answer: { mode: 'number', levels: [], min: '0', max: '100', step: '1', decimals: 0, unit: '%', instruction: 'Escreve uma percentagem de 0 a 100, sem casas decimais.', problem: null },
    answer_number: null,
};

function mountWith(overrides: Record<string, unknown> = {}) {
    return mount(PublicEdit, {
        props: {
            schoolClass: { ulid: 'class-1', label: '8.º A' },
            period: { ulid: 'period-1', label: '1.º Semestre' },
            student: 'Aluno de teste',
            template: 'TEMPLATE-ULID',
            criteria: {
                scale: 'Percentagem (0 a 100)',
                domains: [
                    { name: 'Conhecimento', weight: '60' },
                    { name: 'Atitudes', weight: '12.5' },
                ],
            },
            hasEarlierRound: false,
            questions: [question],
            earlierReflection: null,
            status: null,
            submitUrl: '/signed',
            ...overrides,
        },
    });
}

describe('self-assessments/PublicEdit — what the student is told', () => {
    it('explains how the subject is assessed: domains, weights and the scale — no profile, no version', () => {
        const section = mountWith().get('[data-test="how-assessed"]');

        expect(section.text()).toContain('Como é feita a avaliação nesta disciplina');
        expect(section.text()).toContain('Conhecimento — 60%');
        expect(section.text()).toContain('Atitudes — 12,5%');
        expect(section.text()).toContain('Respondes na escala da turma: Percentagem (0 a 100).');
        expect(section.text()).not.toMatch(/perfil|versão/i);
    });

    it('never shows the technical configuration to the student', () => {
        expect(mountWith().text()).not.toMatch(/perfil|versão/i);
    });

    it('has no criteria block when the server sends none', () => {
        expect(mountWith({ criteria: null }).find('[data-test="how-assessed"]').exists()).toBe(false);
    });

    it('says an earlier answer was kept and this one is new', () => {
        expect(mountWith({ hasEarlierRound: true }).get('[data-test="earlier-round-note"]').text()).toBe(
            'Já tinhas respondido a uma autoavaliação deste período com critérios anteriores. Essa resposta ficou guardada; esta é uma nova autoavaliação.',
        );
    });

    it('has no earlier-round note otherwise', () => {
        expect(mountWith().find('[data-test="earlier-round-note"]').exists()).toBe(false);
    });

    it('asks the percentage in a text field with the student phrase under the global question', () => {
        const wrapper = mountWith();

        expect(wrapper.find('select').exists()).toBe(false);
        expect(wrapper.get('input[type="text"]').attributes('inputmode')).toBe('decimal');
        expect(wrapper.text()).toContain('É a tua apreciação pessoal da classificação que consideras merecer.');
    });
});

describe('self-assessments/PublicEdit — criteria still those the self-assessment was started with', () => {
    it('keeps the wording of the current criteria when the server says they are current', () => {
        const section = mountWith({ criteriaState: 'current' }).get('[data-test="how-assessed"]');

        expect(section.text()).toContain('Como é feita a avaliação nesta disciplina');
        expect(section.text()).toContain('Respondes na escala da turma: Percentagem (0 a 100).');
        expect(section.find('[data-test="criteria-previous"]').exists()).toBe(false);
    });

    it('says the criteria are those it was started with and never calls the scale «da turma»', () => {
        const section = mountWith({ criteriaState: 'previous' }).get('[data-test="how-assessed"]');

        expect(section.text()).toContain('Critérios desta autoavaliação');
        expect(section.text()).not.toContain('Como é feita a avaliação nesta disciplina');
        expect(section.get('[data-test="criteria-previous"]').text()).toBe('Esta autoavaliação mantém os critérios com que foi iniciada.');
        expect(section.text()).toContain('Conhecimento — 60%');
        expect(section.text()).toContain('Respondes na escala desta autoavaliação: Percentagem (0 a 100).');
        expect(section.text()).not.toContain('da turma');
    });
});

describe('self-assessments/PublicEdit — read-only mode', () => {
    it('is silent and saves normally when the mode is off', () => {
        const wrapper = mountWith();

        expect(wrapper.find('[data-test="read-only-notice"]').exists()).toBe(false);
        expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeUndefined();
    });

    it('tells the student to try later and disables the save button', () => {
        const wrapper = mountWith({ readOnly: true });

        expect(wrapper.get('[data-test="read-only-notice"]').text()).toBe(
            'A autoavaliação está temporariamente só de leitura. As respostas guardadas continuam visíveis, mas não é possível guardar por agora. Tenta mais tarde.',
        );
        expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeDefined();
    });
});

describe('self-assessments/PublicEdit — came in with a card', () => {
    it('offers «Terminar sem entregar» only when there is an access to close', () => {
        expect(mountWith().find('[data-test="leave"]').exists()).toBe(false);
        expect(mountWith({ leaveUrl: '/auto/terminar', ticket: 't' }).get('[data-test="leave"]').text()).toBe('Terminar sem entregar');
    });

    it('throws the history key away when the form of a card is left, and only then', () => {
        clearHistory.mockClear();
        mountWith().unmount();
        expect(clearHistory).not.toHaveBeenCalled();

        mountWith({ leaveUrl: '/auto/terminar', ticket: 't' }).unmount();
        expect(clearHistory).toHaveBeenCalledOnce();
    });

    it('warns that answers cannot be seen again once handed in', () => {
        expect(mountWith().text()).toContain('depois de entregue não podes ver nem alterar as respostas');
    });
});

describe('self-assessments/PublicEdit — left open on a shared computer', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    it('clears the name and the form once the access has run out', async () => {
        vi.useFakeTimers();
        clearHistory.mockClear();
        const wrapper = mountWith({ leaveUrl: '/auto/terminar', expiresInSeconds: 60 });

        vi.advanceTimersByTime(55_000);
        await nextTick();
        expect(wrapper.text()).toContain('Aluno de teste');

        vi.advanceTimersByTime(5_000);
        await nextTick();
        expect(wrapper.text()).not.toContain('Aluno de teste');
        expect(wrapper.find('form').exists()).toBe(false);
        expect(wrapper.get('[data-test="expired"]').text()).toContain('O tempo para responder terminou');
        expect(clearHistory).toHaveBeenCalled();
        wrapper.unmount();
    });

    it('expires by the clock when the computer slept, as soon as the tab is back', async () => {
        vi.useFakeTimers();
        const wrapper = mountWith({ expiresInSeconds: 60 });

        vi.setSystemTime(Date.now() + 3_600_000);
        document.dispatchEvent(new Event('visibilitychange'));
        await nextTick();

        expect(wrapper.find('form').exists()).toBe(false);
        wrapper.unmount();
    });
});
