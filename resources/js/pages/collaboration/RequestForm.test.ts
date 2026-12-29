import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import { organizationSwitchPrompt } from '@/lib/organizationSwitchGuard';
import { rememberPendingTask, storageOwner } from '@/lib/profileRequirement';
import RequestForm from './RequestForm.vue';
import type { Props } from './RequestForm.vue';

const mocks = vi.hoisted(() => ({ forms: [] as Record<string, unknown>[], post: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    router: { post: mocks.post, visit: vi.fn() },
    usePage: () => ({ props: { auth: { user: { id: 7 }, organization: { ulid: 'org-a' } } } }),
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    useForm: (data: Record<string, unknown>) => {
        const form: Record<string, unknown> = reactive({ ...data, errors: {}, processing: false, post: vi.fn() });
        form.transform = vi.fn((callback: (value: Record<string, unknown>) => Record<string, unknown>) => {
            form.transformed = callback({ ...data, ...form });

            return form;
        });
        mocks.forms.push(form);

        return form;
    },
}));

function props(overrides: Partial<Props> = {}): Props {
    return {
        student: { ulid: 'stu-1', identification: 'Aluna Fictícia' },
        personal: false,
        contexts: [
            { value: 'class:cls-1', label: 'Turma 8.º B · Português' },
            { value: 'accompaniment:acc-1', label: 'O meu acompanhamento — Tutoria' },
        ],
        defaults: { context: 'class:cls-1', kind: null, purpose: '', intervention_ulid: null },
        kinds: [
            { value: 'observation_monitoring', label: 'Observação e monitorização', note: 'Identificação de barreiras à aprendizagem, acompanhamento e avaliação da eficácia das medidas.' },
            { value: 'reflection_advice', label: 'Reflexão e aconselhamento', note: 'Análise de situações, estratégias inclusivas, diferenciação pedagógica e adaptação de materiais e ambientes.' },
            { value: 'other', label: 'Outros', note: 'Pedidos que não se enquadrem nas categorias anteriores. É necessário especificar.' },
        ],
        responsibilities: [
            { value: 'direct_support', label: 'Apoio direto' },
            { value: 'tutoring', label: 'Tutoria' },
            { value: 'class_direction', label: 'Direção de turma' },
        ],
        holders: [
            { name: 'Profissional de Apoio', responsibilities: ['direct_support'], responsibility_label: 'Apoio direto' },
            { name: 'Tutora', responsibilities: ['tutoring'], responsibility_label: 'Tutoria' },
        ],
        members: [{ id: 7, name: 'Professora de Educação Especial' }],
        today: '2026-10-15',
        area: { organization: false },
        ...overrides,
    };
}

describe('collaboration/RequestForm', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('starts addressed to whoever accompanies the student and shows whom it reaches', async () => {
        const wrapper = mount(RequestForm, { props: props() });

        expect(wrapper.get('[data-testid="request-responsibility"]').text()).toContain('Profissional de Apoio (Apoio direto); Tutora (Tutoria)');

        // Only the responsibilities someone holds today are offered.
        const options = wrapper.findAll('#request-responsibility option').map((option) => option.text());
        expect(options).toEqual(['Qualquer responsabilidade', 'Apoio direto', 'Tutoria']);

        await wrapper.get('#request-responsibility').setValue('tutoring');
        expect(wrapper.get('[data-testid="request-responsibility"]').text()).toContain('Chega a: Tutora (Tutoria).');
    });

    it('reaches a professional through any of the responsibilities of one accompaniment', async () => {
        const wrapper = mount(RequestForm, {
            props: props({
                holders: [
                    { name: 'Professora de Educação Especial', responsibilities: ['direct_support', 'co_teaching'], responsibility_label: 'Apoio direto, Coadjuvação em sala' },
                    { name: 'Tutora', responsibilities: ['tutoring'], responsibility_label: 'Tutoria' },
                ],
                responsibilities: [
                    { value: 'direct_support', label: 'Apoio direto' },
                    { value: 'co_teaching', label: 'Coadjuvação em sala' },
                    { value: 'tutoring', label: 'Tutoria' },
                    { value: 'class_direction', label: 'Direção de turma' },
                ],
            }),
        });

        const options = wrapper.findAll('#request-responsibility option').map((option) => option.text());
        expect(options).toEqual(['Qualquer responsabilidade', 'Apoio direto', 'Coadjuvação em sala', 'Tutoria']);

        await wrapper.get('#request-responsibility').setValue('co_teaching');
        expect(wrapper.get('[data-testid="request-responsibility"]').text()).toContain('Chega a: Professora de Educação Especial (Apoio direto, Coadjuvação em sala).');

        await wrapper.get('#request-responsibility').setValue('direct_support');
        expect(wrapper.get('[data-testid="request-responsibility"]').text()).toContain('Chega a: Professora de Educação Especial (Apoio direto, Coadjuvação em sala).');
    });

    it('posts to the student with only the recipient fields of the chosen kind of recipient', async () => {
        const wrapper = mount(RequestForm, { props: props() });
        const form = mocks.forms[0];

        await wrapper.find('input[value="member"]').setValue(true);
        await wrapper.get('#request-member').setValue('7');
        await wrapper.find('input[value="observation_monitoring"]').setValue(true);
        await wrapper.get('#request-purpose').setValue('Observar a leitura em aula.');
        await wrapper.get('[data-testid="request-form"]').trigger('submit');

        expect(form.transformed).toMatchObject({ kind: 'observation_monitoring', kind_other: null });
        expect(form.post).toHaveBeenCalledWith('/colaboracao/alunos/stu-1/pedidos', { preserveScroll: true });
        expect(form.transformed).toMatchObject({ recipient_type: 'member', recipient_responsibility: null, external_recipient: null, due_on: null, intervention_ulid: null });
    });

    it('sends the specification only when «Outros» is chosen', async () => {
        const wrapper = mount(RequestForm, { props: props() });
        const form = mocks.forms[0];

        await wrapper.find('input[value="member"]').setValue(true);
        await wrapper.get('#request-member').setValue('7');
        await wrapper.find('input[value="other"]').setValue(true);
        await wrapper.get('[data-testid="kind-other"]').setValue('  Visita ao espaço  ');
        await wrapper.get('#request-purpose').setValue('Preparar a visita.');
        await wrapper.get('[data-testid="request-form"]').trigger('submit');

        expect(form.transformed).toMatchObject({ kind: 'other', kind_other: 'Visita ao espaço' });
    });

    it('in a personal account asks only for someone outside and says nothing is sent', () => {
        const wrapper = mount(RequestForm, { props: props({ personal: true, holders: [], members: [], contexts: [{ value: 'class:cls-1', label: 'Turma 5.º C' }] }) });

        expect(wrapper.find('[data-testid="request-external"]').exists()).toBe(true);
        expect(wrapper.find('input[value="member"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('A aplicação não envia o pedido');
        expect(wrapper.get('[data-testid="request-submit"]').text()).toBe('Preparar pedido');
        expect(wrapper.get('[data-testid="request-context-label"]').text()).toBe('Contexto: Turma 5.º C');
    });

    it('carries the measure it started from and warns against diagnoses', () => {
        const wrapper = mount(RequestForm, {
            props: props({
                defaults: { context: 'accompaniment:acc-1', kind: 'reflection_advice', purpose: 'A propósito de uma medida: ', intervention_ulid: 'int-1' },
                measure: { title: 'Tempo suplementar' },
            }),
        });

        expect((wrapper.get('#request-purpose').element as HTMLTextAreaElement).value).toBe('A propósito de uma medida: ');
        // A designação vê-a só quem pede, fora da finalidade enviada.
        const origin = wrapper.get('[data-testid="request-measure"]');
        expect(origin.text()).toContain('A partir da medida: Tempo suplementar');
        expect(origin.text()).toContain('só fica visível para si');
        expect(mocks.forms[0].intervention_ulid).toBe('int-1');
        expect(mocks.forms[0].purpose).not.toContain('Tempo suplementar');
        expect(wrapper.find('[data-testid="sensitive-text-hint"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="collaboration-request-notice"]').exists()).toBe(true);
    });

    it('keeps the choices at least 44 px tall', () => {
        const wrapper = mount(RequestForm, { props: props() });

        const choices = wrapper.findAll('fieldset label').filter((label) => label.find('input').exists());

        expect(choices.length).toBeGreaterThan(0);

        for (const label of choices) {
            expect(label.classes()).toContain('min-h-11');
        }
    });

    it('starts from an assessment element with the type, purpose and due date the server proposes, and says the adaptation applies anyway', async () => {
        const wrapper = mount(RequestForm, {
            props: props({
                defaults: {
                    context: 'class:cls-1',
                    kind: 'observation_monitoring',
                    purpose: 'Articulação para aplicar adaptações à avaliação no elemento «Teste de leitura», previsto para 20/10/2026. ',
                    intervention_ulid: null,
                    instrument_ulid: 'el-1',
                    due_on: '2026-10-20',
                },
                instrument: { title: 'Teste de leitura', applied_on: '2026-10-20' },
            }),
        });
        const form = mocks.forms[0];

        const block = wrapper.get('[data-testid="request-instrument"]');
        expect(block.text()).toContain('A partir do elemento de avaliação: Teste de leitura · 20/10/2026');
        expect(wrapper.find('[data-testid="request-measure"]').exists()).toBe(false);
        expect(block.text()).toContain('aplicam-se independentemente da resposta');
        expect((wrapper.get('#request-purpose').element as HTMLTextAreaElement).value).toBe('Articulação para aplicar adaptações à avaliação no elemento «Teste de leitura», previsto para 20/10/2026. ');
        expect((wrapper.get('#request-due').element as HTMLInputElement).value).toBe('2026-10-20');
        // O prazo proposto vê-se: a secção «Mais» abre.
        expect(wrapper.get('details').attributes('open')).toBeDefined();

        await wrapper.get('[data-testid="request-form"]').trigger('submit');

        expect(form.transformed).toMatchObject({ instrument_ulid: 'el-1', due_on: '2026-10-20', kind: 'observation_monitoring' });
    });

    it('shows no element block and sends no element in the ordinary form', async () => {
        const wrapper = mount(RequestForm, { props: props() });

        expect(wrapper.find('[data-testid="request-instrument"]').exists()).toBe(false);

        await wrapper.get('[data-testid="request-form"]').trigger('submit');

        expect(mocks.forms[0].transformed).toMatchObject({ instrument_ulid: null, due_on: null });
    });

    // ------------------------------------------------------------ 0.260.0: colega no Lapispro

    const colleague = (relationships = [{ ulid: 'rel-1', name: 'Colega Fictícia', shared_institutions: [] as { ulid: string; name: string }[] }]) => ({
        relationships,
        student_proposal: 'A. F. · 5.º C',
        student_label_max: 60,
        colleagues_href: '/colaboracao/colegas',
        data_notice: 'Comunique apenas os dados necessários.',
        today: '2026-10-15',
    });

    const personalProps = (overrides: Partial<Props> = {}) =>
        props({ personal: true, holders: [], members: [], contexts: [{ value: 'class:cls-1', label: 'Turma 5.º C' }], ...overrides });

    it('offers a colleague and an external recipient, starting with the colleague, and the button says it sends', async () => {
        const wrapper = mount(RequestForm, { props: personalProps({ colleague: colleague() }) });

        expect(wrapper.find('[data-testid="recipient-colleague"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="recipient-external"]').exists()).toBe(true);
        expect(wrapper.find('input[value="member"]').exists()).toBe(false);
        expect((wrapper.get('[data-testid="recipient-colleague"]').element as HTMLInputElement).checked).toBe(true);
        expect(wrapper.get('[data-testid="request-submit"]').text()).toBe('Enviar pedido');
        expect(wrapper.find('[data-testid="request-external"]').exists()).toBe(false);

        expect(wrapper.get('[data-testid="personal-collaboration-data-notice"]').text()).toBe('Comunique apenas os dados necessários.');

        // A identificação mínima proposta, editável, e a pré-visualização do que o colega lê.
        expect((wrapper.get('[data-testid="request-student-label-input"]').element as HTMLInputElement).value).toBe('A. F. · 5.º C');
        await wrapper.get('#request-purpose').setValue('Articular a prova.');
        expect(wrapper.get('[data-testid="direct-preview"]').text()).toContain('O que Colega Fictícia vai ler');
        expect(wrapper.get('[data-testid="preview-student"]').text()).toBe('A. F. · 5.º C');
        expect(wrapper.get('[data-testid="preview-purpose"]').text()).toBe('Articular a prova.');

        // O externo continua: o botão volta a «Preparar pedido».
        await wrapper.get('[data-testid="recipient-external"]').setValue(true);
        expect(wrapper.get('[data-testid="request-submit"]').text()).toBe('Preparar pedido');
        expect(wrapper.find('[data-testid="request-external"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="direct-preview"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="personal-collaboration-data-notice"]').exists()).toBe(false);
    });

    it('sends the relationship and the reviewed identification only to a colleague, and none when it is removed', async () => {
        const wrapper = mount(RequestForm, { props: personalProps({ colleague: colleague() }) });
        const form = mocks.forms[0];

        await wrapper.find('input[value="observation_monitoring"]').setValue(true);
        await wrapper.get('#request-purpose').setValue('Observar.');
        await wrapper.get('[data-testid="request-form"]').trigger('submit');
        expect(form.transformed).toMatchObject({ recipient_type: 'colleague', relationship: 'rel-1', student_label: 'A. F. · 5.º C', external_recipient: null });
        expect(form.transformed).not.toHaveProperty('with_student');

        await wrapper.get('[data-testid="request-with-student"]').setValue(false);
        expect(wrapper.get('[data-testid="preview-student"]').text()).toBe('Sem aluno associado');
        await wrapper.get('[data-testid="request-form"]').trigger('submit');
        expect(form.transformed).toMatchObject({ student_label: null });

        await wrapper.get('[data-testid="recipient-external"]').setValue(true);
        await wrapper.get('[data-testid="request-external"]').setValue('Psicóloga');
        await wrapper.get('[data-testid="request-form"]').trigger('submit');
        expect(form.transformed).toMatchObject({ recipient_type: 'external', relationship: null, student_label: null, external_recipient: 'Psicóloga' });
    });

    it('shows the moment in the preview as the colleague will read it', async () => {
        const wrapper = mount(RequestForm, {
            props: personalProps({ colleague: colleague(), defaults: { context: 'class:cls-1', kind: null, purpose: '', intervention_ulid: null, moment_on: '2026-10-20', moment_starts_at: '10:00', moment_ends_at: '10:50' } }),
        });

        expect(wrapper.get('[data-testid="preview-moment"]').text()).toBe('20/10/2026, 10:00–10:50');
    });

    it('without colleagues, the colleague option says how to invite and does not send', async () => {
        const wrapper = mount(RequestForm, { props: personalProps({ colleague: colleague([]) }) });

        // Começa no externo (não há a quem enviar); escolher «Colega» explica como convidar.
        expect(wrapper.get('[data-testid="request-submit"]').text()).toBe('Preparar pedido');
        await wrapper.get('[data-testid="recipient-colleague"]').setValue(true);
        expect(wrapper.get('[data-testid="no-colleagues"]').text()).toContain('Convide-o');
        expect(wrapper.get('[data-testid="no-colleagues"] a').attributes('href')).toBe('/colaboracao/colegas');
        expect(wrapper.get('[data-testid="request-submit"]').attributes('disabled')).toBeDefined();
    });

    it('proposes the institutional request when both are members of the same school', async () => {
        const wrapper = mount(RequestForm, { props: personalProps({ colleague: colleague([{ ulid: 'rel-1', name: 'Colega Fictícia', shared_institutions: [{ ulid: 'org-1', name: 'Escola Fictícia' }] }]) }) });

        expect(wrapper.get('[data-testid="institutional-preference"]').text()).toContain('«Escola Fictícia»');
    });

    it('G: com a tarefa do perfil em espera, «Fazer o pedido em» pergunta antes de mudar; sem ela, muda logo', async () => {
        const institutional = (wrapper: ReturnType<typeof mount>) => wrapper.findAll('button').find((button) => button.text().includes('Fazer o pedido em «Escola Fictícia»'))!;
        const withSchool = () => personalProps({ colleague: colleague([{ ulid: 'rel-1', name: 'Colega Fictícia', shared_institutions: [{ ulid: 'org-1', name: 'Escola Fictícia' }] }]) });
        mocks.post.mockClear();
        organizationSwitchPrompt.hosts = 1;

        await institutional(mount(RequestForm, { props: withSchool() })).trigger('click');
        expect(mocks.post).toHaveBeenCalledOnce();
        expect(organizationSwitchPrompt.open).toBe(false);

        mocks.post.mockClear();
        rememberPendingTask(
            { class_ulid: 'class-b', class_label: '7.º B', return_label: 'Voltar a criar o elemento de avaliação de 7.º B', return_url: '/classes/class-b/instruments/create', has_draft: true },
            storageOwner({ user: { id: 7 }, organization: { ulid: 'org-a' } }),
        );
        await institutional(mount(RequestForm, { props: withSchool() })).trigger('click');

        expect(mocks.post).not.toHaveBeenCalled();
        expect(organizationSwitchPrompt.open).toBe(true);
        expect(organizationSwitchPrompt.classLabel).toBe('7.º B');

        organizationSwitchPrompt.open = false;
        organizationSwitchPrompt.proceed = null;
        organizationSwitchPrompt.hosts = 0;
        window.sessionStorage.clear();
    });

    it('os rascunhos de comentários só se apagam se mudar mesmo: «Ficar» mantém-nos, «Mudar na mesma» apaga-os', async () => {
        const institutional = (wrapper: ReturnType<typeof mount>) => wrapper.findAll('button').find((button) => button.text().includes('Fazer o pedido em «Escola Fictícia»'))!;
        const withSchool = () => personalProps({ colleague: colleague([{ ulid: 'rel-1', name: 'Colega Fictícia', shared_institutions: [{ ulid: 'org-1', name: 'Escola Fictícia' }] }]) });
        mocks.post.mockClear();
        organizationSwitchPrompt.hosts = 1;
        rememberPendingTask(
            { class_ulid: 'class-b', class_label: '7.º B', return_label: 'Voltar a criar o elemento de avaliação de 7.º B', return_url: '/classes/class-b/instruments/create', has_draft: true },
            storageOwner({ user: { id: 7 }, organization: { ulid: 'org-a' } }),
        );
        window.sessionStorage.setItem('lapis:comment-draft:/instruments/i/students/e/comment', '{"owner":"7:org-a","text":"x","savedAt":""}');

        await institutional(mount(RequestForm, { props: withSchool() })).trigger('click');

        expect(organizationSwitchPrompt.open).toBe(true);
        expect(mocks.post).not.toHaveBeenCalled();
        expect(window.sessionStorage.getItem('lapis:comment-draft:/instruments/i/students/e/comment')).not.toBeNull();

        organizationSwitchPrompt.proceed?.();
        expect(mocks.post).toHaveBeenCalledOnce();
        expect(window.sessionStorage.getItem('lapis:comment-draft:/instruments/i/students/e/comment')).toBeNull();

        organizationSwitchPrompt.open = false;
        organizationSwitchPrompt.proceed = null;
        organizationSwitchPrompt.hosts = 0;
        window.sessionStorage.clear();
    });

    it('keeps the recipient choices at least 44 px tall', () => {
        const wrapper = mount(RequestForm, { props: personalProps({ colleague: colleague() }) });

        for (const testid of ['recipient-colleague', 'recipient-external']) {
            expect(wrapper.get(`[data-testid="${testid}"]`).element.closest('label')?.className).toContain('min-h-11');
        }
    });
});
