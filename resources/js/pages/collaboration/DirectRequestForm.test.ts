import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import { organizationSwitchPrompt } from '@/lib/organizationSwitchGuard';
import { saveInstrumentDraft, storageOwner } from '@/lib/profileRequirement';
import DirectRequestForm from './DirectRequestForm.vue';
import type { Props } from './DirectRequestForm.vue';

/**
 * O pedido direto: o aluno é OPCIONAL (por omissão, sem aluno), a identificação é proposta e
 * editável, a pré-visualização mostra o que a outra pessoa vai ler, e a preferência
 * institucional aparece quando os dois são da mesma instituição — sem impedir o envio.
 */
const mocks = vi.hoisted(() => ({
    forms: [] as Record<string, unknown>[],
    router: { post: vi.fn(), visit: vi.fn() },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        props: { title: { type: String, default: '' } },
        setup: (props) => () => h('div', { 'data-head': props.title }),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
    router: mocks.router,
    usePage: () => ({
        props: { auth: { user: { id: 7 }, organization: { ulid: 'org-a' } } },
    }),
    useForm: (data: Record<string, unknown>) => {
        const form: Record<string, unknown> = reactive({
            ...data,
            errors: {},
            processing: false,
            post: vi.fn(),
            reset: vi.fn(),
            clearErrors: vi.fn(),
        });
        form.transform = vi.fn(
            (
                callback: (
                    value: Record<string, unknown>,
                ) => Record<string, unknown>,
            ) => {
                form.transformed = callback({ ...form });

                return form;
            },
        );
        mocks.forms.push(form);

        return form;
    },
}));

const NOTICE =
    'Comunique apenas os dados necessários, a profissionais autorizados a intervir no percurso do aluno, e de acordo com as regras e instruções da sua escola.';

function props(overrides: Partial<Props> = {}): Props {
    return {
        relationships: [
            {
                ulid: 'rel-1',
                name: 'Professora Base Fictícia',
                since: '2026-10-01',
                closed_account: false,
                shared_institutions: [],
            },
            {
                ulid: 'rel-2',
                name: 'Colega da Escola Fictícia',
                since: '2026-10-02',
                closed_account: false,
                shared_institutions: [
                    { ulid: 'org-9', name: 'Escola Fictícia' },
                ],
            },
        ],
        selected: 'rel-1',
        kinds: [
            { value: 'observation_monitoring', label: 'Observação e monitorização', note: 'Identificação de barreiras à aprendizagem, acompanhamento e avaliação da eficácia das medidas.' },
            { value: 'reflection_advice', label: 'Reflexão e aconselhamento', note: 'Análise de situações, estratégias inclusivas, diferenciação pedagógica e adaptação de materiais e ambientes.' },
            { value: 'other', label: 'Outros', note: 'Pedidos que não se enquadrem nas categorias anteriores. É necessário especificar.' },
        ],
        today: '2026-10-15',
        studentLabelMax: 60,
        studentProposals: [
            {
                label: 'Ana Beatriz Costa · 7.º B',
                proposal: 'A. B. C. · 7.º B',
            },
        ],
        institution: null,
        dataNotice: NOTICE,
        ...overrides,
    };
}

describe('collaboration/DirectRequestForm', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
        mocks.router.post.mockReset();
    });

    it('starts without a student, and the preview says so', () => {
        const wrapper = mount(DirectRequestForm, { props: props() });

        expect(wrapper.get('[data-head]').attributes('data-head')).toBe(
            'Novo pedido de colaboração',
        );
        expect(
            wrapper.find('[data-testid="direct-student-label"]').exists(),
        ).toBe(false);
        expect(wrapper.get('[data-testid="preview-student"]').text()).toBe(
            'Sem aluno associado',
        );
    });

    it('proposes the initials of an own student, which the requester edits, and the preview shows exactly that', async () => {
        const wrapper = mount(DirectRequestForm, { props: props() });

        await wrapper.get('[data-testid="direct-with-student"]').setValue(true);
        await wrapper
            .get('[data-testid="direct-proposal"]')
            .setValue('A. B. C. · 7.º B');
        const label = wrapper.get('[data-testid="direct-student-label"]');
        expect((label.element as HTMLInputElement).value).toBe(
            'A. B. C. · 7.º B',
        );
        expect(label.attributes('maxlength')).toBe('60');

        await label.setValue('A. B.');
        expect(wrapper.get('[data-testid="preview-student"]').text()).toBe(
            'A. B.',
        );
        // A lista de alunos nunca é enviada: só o texto.
        expect(wrapper.text()).toContain('Nunca o nome completo');
    });

    it('sends the student as null when the request is not about a student', async () => {
        const wrapper = mount(DirectRequestForm, { props: props() });

        await wrapper
            .get('input[type="radio"][value="reflection_advice"]')
            .setValue(true);
        await wrapper
            .get('[data-testid="direct-purpose"]')
            .setValue('Ideias para a leitura.');
        await wrapper
            .get('[data-testid="direct-request-form"]')
            .trigger('submit');

        const form = mocks.forms[0];
        expect(form.post).toHaveBeenCalledWith('/colaboracao/diretos');
        expect(form.transformed).toEqual(
            expect.objectContaining({
                relationship: 'rel-1',
                kind: 'reflection_advice',
                kind_other: null,
                student_label: null,
                purpose: 'Ideias para a leitura.',
                due_on: null,
            }),
        );
        expect(form.transformed).not.toHaveProperty('about_student');
    });

    it('proposes the institutional request when both belong to the same institution, without blocking the personal one', async () => {
        const wrapper = mount(DirectRequestForm, {
            props: props({ selected: 'rel-2' }),
        });

        expect(
            wrapper.get('[data-testid="institutional-preference"]').text(),
        ).toContain('prefira o pedido da instituição');
        await wrapper.get('[data-testid="go-institutional"]').trigger('click');
        expect(mocks.router.post).toHaveBeenCalledWith(
            '/organizations/switch',
            { organization: 'org-9' },
            expect.anything(),
        );
        expect(
            wrapper.get('[data-testid="direct-submit"]').attributes('disabled'),
        ).toBeUndefined();

        const other = mount(DirectRequestForm, { props: props() });
        expect(
            other.find('[data-testid="institutional-preference"]').exists(),
        ).toBe(false);
    });

    it('os rascunhos de comentários só se apagam se mudar mesmo: «Ficar» mantém-nos, «Mudar na mesma» apaga-os', async () => {
        mocks.router.post.mockClear();
        organizationSwitchPrompt.hosts = 1;
        saveInstrumentDraft('class-b', { class_label: '7.º B' }, storageOwner({ user: { id: 7 }, organization: { ulid: 'org-a' } }));
        window.sessionStorage.setItem('lapis:comment-draft:/instruments/i/students/e/comment', '{"owner":"7:org-a","text":"x","savedAt":""}');

        const wrapper = mount(DirectRequestForm, { props: props({ selected: 'rel-2' }) });
        await wrapper.get('[data-testid="go-institutional"]').trigger('click');

        // A pergunta está aberta: enquanto o professor não muda (ou escolhe ficar), nada se apaga.
        expect(organizationSwitchPrompt.open).toBe(true);
        expect(mocks.router.post).not.toHaveBeenCalled();
        expect(window.sessionStorage.getItem('lapis:comment-draft:/instruments/i/students/e/comment')).not.toBeNull();

        organizationSwitchPrompt.proceed?.();
        expect(mocks.router.post).toHaveBeenCalledOnce();
        expect(window.sessionStorage.getItem('lapis:comment-draft:/instruments/i/students/e/comment')).toBeNull();

        organizationSwitchPrompt.open = false;
        organizationSwitchPrompt.proceed = null;
        organizationSwitchPrompt.hosts = 0;
        window.sessionStorage.clear();
    });

    it('G: com um rascunho do elemento de avaliação por guardar, pergunta antes de mudar para a instituição', async () => {
        mocks.router.post.mockClear();
        organizationSwitchPrompt.hosts = 1;
        saveInstrumentDraft(
            'class-b',
            { class_label: '7.º B' },
            storageOwner({ user: { id: 7 }, organization: { ulid: 'org-a' } }),
        );

        const wrapper = mount(DirectRequestForm, {
            props: props({ selected: 'rel-2' }),
        });
        await wrapper.get('[data-testid="go-institutional"]').trigger('click');

        expect(mocks.router.post).not.toHaveBeenCalled();
        expect(organizationSwitchPrompt.open).toBe(true);
        expect(organizationSwitchPrompt.classLabel).toBe('7.º B');

        organizationSwitchPrompt.proceed?.();
        expect(mocks.router.post).toHaveBeenCalledWith(
            '/organizations/switch',
            { organization: 'org-9' },
            expect.anything(),
        );

        organizationSwitchPrompt.open = false;
        organizationSwitchPrompt.proceed = null;
        organizationSwitchPrompt.hosts = 0;
        window.sessionStorage.clear();
    });

    it('points to «Colegas» when there is nobody to ask yet', () => {
        const wrapper = mount(DirectRequestForm, {
            props: props({ relationships: [], selected: '' }),
        });

        expect(
            wrapper.get('[data-testid="no-relationships"]').text(),
        ).toContain('Convide um colega');
        expect(
            wrapper.find('[data-testid="direct-request-form"]').exists(),
        ).toBe(false);
    });

    it('shows the minimisation sentence before sending, without a new confirmation box', () => {
        const wrapper = mount(DirectRequestForm, { props: props() });
        const form = wrapper.get('[data-testid="direct-request-form"]');

        expect(
            form.get('[data-testid="personal-collaboration-data-notice"]').text(),
        ).toBe(NOTICE);
        expect(form.find('input[type="checkbox"]').exists()).toBe(false);
    });

    it('takes an optional moment, shows it in the preview and drops hours without a day', async () => {
        const wrapper = mount(DirectRequestForm, { props: props() });
        const form = mocks.forms[mocks.forms.length - 1];

        await wrapper.get('[data-testid="request-moment-starts"]').setValue('10:00');
        await wrapper.get('[data-testid="request-moment-ends"]').setValue('10:50');
        await wrapper.get('[data-testid="direct-request-form"]').trigger('submit');
        expect(form.transformed).toMatchObject({ moment_on: null, moment_starts_at: null, moment_ends_at: null });

        await wrapper.get('[data-testid="request-moment-on"]').setValue('2026-10-20');
        expect(wrapper.get('[data-testid="preview-moment"]').text()).toBe('20/10/2026, 10:00–10:50');
        await wrapper.get('[data-testid="direct-request-form"]').trigger('submit');
        expect(form.transformed).toMatchObject({ moment_on: '2026-10-20', moment_starts_at: '10:00', moment_ends_at: '10:50' });
    });
});
