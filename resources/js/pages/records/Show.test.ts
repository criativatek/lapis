import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, reactive } from 'vue';
import Show from './Show.vue';

const { routerPost } = vi.hoisted(() => ({ routerPost: vi.fn() }));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: { post: routerPost, put: vi.fn(), delete: vi.fn(), get: vi.fn(), on: vi.fn(() => () => {}), visit: vi.fn() },
    usePage: () => ({ props: {} }),
    useForm: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            errors: {},
            processing: false,
            post: vi.fn(),
            put: vi.fn(),
            reset: vi.fn(),
            clearErrors: vi.fn(),
        }),
}));

const wrappers: VueWrapper[] = [];

function baseProps(overrides: Record<string, unknown> = {}) {
    return {
        schoolClass: { ulid: 'class-1', label: '7.º A', subject: 'Português' },
        enrollments: [{ id: 1, name: 'Maria Silva' }],
        activeEnrollmentIds: [1],
        domains: [],
        kinds: [{ value: 'incident', label: 'Ocorrência disciplinar', group: 'behaviour', group_label: 'Comportamento' }],
        severities: [{ value: 'minor', label: 'Ligeira' }],
        records: [],
        consultation: { year: 'year-1', class: 'class-1' },
        ai: { available: true, reason: null },
        incidentRewrite: null,
        incidentRewriteError: null,
        ...overrides,
    };
}

function mountShow(props: Record<string, unknown> = {}) {
    const wrapper = mount(Show, { props: baseProps(props) });
    wrappers.push(wrapper);

    return wrapper;
}

afterEach(() => {
    routerPost.mockClear();
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

/**
 * «Aperfeiçoar redação» on the disciplinary occurrence description (SUP-U8FMAE).
 *
 * ONLY ON `incident`, AND ONLY WHEN THE SERVER SAYS THE ENGINE IS AVAILABLE —
 * the button never draws itself as a control that can only fail (CLAUDE.md
 * §8.2). Accepting a suggestion only ever changes the text inside this
 * still-open form; nothing here posts to the record-saving endpoints.
 */
describe('records Show — aperfeiçoar redação', () => {
    it('is absent for a kind other than incident', () => {
        const wrapper = mountShow();

        expect(wrapper.text()).not.toContain('Aperfeiçoar redação');
    });

    it('offers the button once the teacher picks "Ocorrência disciplinar"', async () => {
        const wrapper = mountShow();

        await wrapper.find('select').setValue('incident');
        await wrapper.find('textarea').setValue('O aluno interrompeu a aula.');

        expect(wrapper.text()).toContain('Aperfeiçoar redação');
    });

    it('is replaced by the plan sentence when the server says the engine is unavailable', async () => {
        const wrapper = mountShow({ ai: { available: false, reason: 'plan' } });

        await wrapper.find('select').setValue('incident');

        expect(wrapper.text()).not.toContain('Aperfeiçoar redação');
        expect(wrapper.text()).toContain('Pro e Institucional');
    });

    it('says nothing at all when the feature is closed to everybody', async () => {
        const wrapper = mountShow({ ai: { available: false, reason: 'excluded' } });

        await wrapper.find('select').setValue('incident');

        expect(wrapper.text()).not.toContain('apoio à redação');
        expect(wrapper.text()).not.toContain('não está disponível nesta fase');
        expect(wrapper.text()).not.toContain('Aperfeiçoar redação');
    });

    it('posts the class-scoped endpoint with the current draft, never a save route', async () => {
        const wrapper = mountShow();

        await wrapper.find('select').setValue('incident');
        await wrapper.find('textarea').setValue('O aluno interrompeu a aula.');

        const trigger = wrapper.findAll('button').find((button) => button.text().includes('Aperfeiçoar redação'));
        await trigger?.trigger('click');

        expect(routerPost).toHaveBeenCalledWith(
            '/classes/class-1/records/aperfeicoar-descricao',
            { kind: 'incident', description: 'O aluno interrompeu a aula.' },
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('shows a returned suggestion beside the current text and never writes until accepted', async () => {
        const wrapper = mountShow({
            incidentRewrite: {
                current: 'O aluno interrompeu a aula.',
                text: 'O aluno interrompeu a aula por diversas vezes.',
                provider: 'fake',
                model: 'modelo-de-teste',
                pseudonymised: false,
                message: null,
            },
        });

        await wrapper.find('select').setValue('incident');

        expect(wrapper.text()).toContain('O aluno interrompeu a aula por diversas vezes.');
        expect(wrapper.text()).toContain('Usar sugestão');
    });

    it('accepting the suggestion replaces the form text and clears the preview', async () => {
        const wrapper = mountShow({
            incidentRewrite: {
                current: 'O aluno interrompeu a aula.',
                text: 'O aluno interrompeu a aula por diversas vezes.',
                provider: 'fake',
                model: 'modelo-de-teste',
                pseudonymised: false,
                message: null,
            },
        });

        await wrapper.find('select').setValue('incident');

        const acceptButton = wrapper.findAll('button').find((button) => button.text().includes('Usar sugestão'));
        await acceptButton?.trigger('click');

        expect((wrapper.find('textarea').element as HTMLTextAreaElement).value).toBe(
            'O aluno interrompeu a aula por diversas vezes.',
        );
        expect(wrapper.text()).not.toContain('Usar sugestão');
    });

    it('shows the error sentence and preserves the draft when the engine fails', async () => {
        const wrapper = mountShow({
            incidentRewriteError: { message: 'Não foi possível pedir a reformulação.' },
        });

        await wrapper.find('select').setValue('incident');
        await wrapper.find('textarea').setValue('O aluno interrompeu a aula.');

        expect(wrapper.text()).toContain('Não foi possível pedir a reformulação.');
        expect((wrapper.find('textarea').element as HTMLTextAreaElement).value).toBe('O aluno interrompeu a aula.');
    });

    it('says what is sent, what is replaced and that sensitive information is refused', async () => {
        const wrapper = mountShow();

        await wrapper.find('select').setValue('incident');

        expect(wrapper.text()).toContain('Os nomes dos alunos da turma que a aplicação reconhece são substituídos');
        expect(wrapper.text()).toContain('se contiver termos de saúde ou de outra natureza sensível que a aplicação reconheça');
        // No absolute promise: the check does not recognise every wording.
        expect(wrapper.text()).toContain('A verificação não reconhece todas as formulações');
        expect(wrapper.text()).not.toContain('não é enviada');
        expect(wrapper.text()).toContain('o pedido é recusado');
    });

    it('holds the request in the browser when the draft looks like it has an e-mail address', async () => {
        const wrapper = mountShow();

        await wrapper.find('select').setValue('incident');
        await wrapper.find('textarea').setValue('Escreveu para ana@escola.test a pedir ajuda.');

        const trigger = wrapper.findAll('button').find((button) => button.text().includes('Aperfeiçoar redação'));
        await trigger?.trigger('click');

        expect(routerPost).not.toHaveBeenCalled();
        expect(wrapper.text()).toContain('Este texto pode conter dados pessoais');
        expect(wrapper.text()).toContain('Aperfeiçoar mesmo assim');
    });

    it("shows the server's refusal beside the button", async () => {
        routerPost.mockImplementationOnce(
            (_url: string, _data: unknown, options: { onError?: (errors: Record<string, string>) => void }) => {
                options.onError?.({
                    description: 'O texto parece conter informação de saúde ou de outra natureza sensível («PHDA»).',
                });
            },
        );

        const wrapper = mountShow();

        await wrapper.find('select').setValue('incident');
        await wrapper.find('textarea').setValue('O aluno tem PHDA.');

        const trigger = wrapper.findAll('button').find((button) => button.text().includes('Aperfeiçoar redação'));
        await trigger?.trigger('click');

        expect(wrapper.text()).toContain('informação de saúde ou de outra natureza sensível («PHDA»)');
    });
});

/**
 * Compor um registo e confirmá-lo são DUAS FASES (SUP-B7K823).
 *
 * O formulário está sempre aberto, e enquanto o único botão se chamou
 * «Adicionar registo» o ecrã dizia o que o professor queria fazer em vez de
 * dizer o que aquele botão fazia — quem lia carregava à espera de abrir um
 * registo novo e submetia um formulário vazio. O cartão passa a nomear a fase,
 * e o botão a nomear o que confirma.
 */
describe('records Show — compor e confirmar são fases distintas', () => {
    function recordRow(overrides: Record<string, unknown> = {}) {
        return {
            ulid: 'record-1',
            kind: 'incident',
            kind_label: 'Ocorrência disciplinar',
            enrollment_id: 1,
            domain_id: null,
            disciplinary_severity: 'minor',
            disciplinary_severity_label: 'Ligeira',
            homework_status: null,
            participation_level: null,
            activity_evaluation: null,
            activity_include_in_report: null,
            detail_label: null,
            description: 'Chegou atrasado.',
            student: 'Maria Silva',
            domain: null,
            occurred_at: '2026-09-05T00:00:00+01:00',
            ...overrides,
        };
    }

    it('names the phase on the card, so the form is not just fields', () => {
        const wrapper = mountShow();

        expect(wrapper.text()).toContain('Novo registo');
    });

    it('the button says what it does, never what the teacher wants to do', () => {
        const wrapper = mountShow();

        const submit = wrapper.find('button[type="submit"]');
        expect(submit.text()).toBe('Guardar registo');

        // O rótulo antigo era o do gesto de começar, e é o que se confundia
        // com abrir um registo novo. Não pode voltar por descuido.
        expect(wrapper.text()).not.toContain('Adicionar registo');
    });

    it('offers a way to drop what was composed, and only once there is something to drop', async () => {
        const wrapper = mountShow();

        const clear = wrapper.findAll('button').find((button) => button.text() === 'Limpar');
        expect(clear).toBeDefined();
        expect(clear!.attributes('disabled')).toBeDefined();

        await wrapper.find('textarea').setValue('Chegou atrasado ao início da aula.');

        expect(clear!.attributes('disabled')).toBeUndefined();
    });

    it('editing names its own phase and keeps its own pair of buttons', async () => {
        const wrapper = mountShow({ records: [recordRow()] });

        // O botão de editar é um ícone, e diz-se pelo `aria-label` — o
        // `title` não é um nome acessível fiável. Com os nomes ocultos (D-7)
        // o nome acessível também não nomeia o aluno.
        const editButton = wrapper.find('button[aria-label="Editar registo de um aluno"]');
        expect(editButton.exists()).toBe(true);
        await editButton.trigger('click');

        expect(wrapper.text()).toContain('A editar registo');
        expect(wrapper.text()).not.toContain('Novo registo');

        expect(wrapper.find('button[type="submit"]').text()).toBe('Guardar alterações');

        // «Cancelar» sai da edição; «Limpar» pertence só à criação.
        const labels = wrapper.findAll('button').map((button) => button.text());
        expect(labels).toContain('Cancelar');
        expect(labels).not.toContain('Limpar');
    });
});

describe('records Show — registar, não consultar', () => {
    it('opens a record sent by the consultation in the form, with the way back', async () => {
        const record = {
            ulid: 'R1', kind: 'incident', kind_label: 'Ocorrência disciplinar', enrollment_id: 1, domain_id: null,
            disciplinary_severity: 'minor', disciplinary_severity_label: 'Ligeira', homework_status: null, participation_level: null,
            activity_evaluation: null, activity_include_in_report: null, detail_label: null, description: 'Interrompeu a aula.',
            student: 'Maria Silva', domain: null, occurred_at: '2026-10-03T00:00:00+01:00',
        };
        const wrapper = mountShow({ editingRecord: record, backUrl: '/records?view=lateness' });
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).toContain('A editar registo');
        expect((wrapper.find('textarea').element as HTMLTextAreaElement).value).toBe('Interrompeu a aula.');
        expect(wrapper.find('a[href="/records?view=lateness"]').text()).toContain('Voltar à consulta');
    });

    it('lists the latest records and points to the consultation of this class', () => {
        const wrapper = mountShow();

        expect(wrapper.text()).toContain('Registos mais recentes');
        expect(wrapper.find('a[href="/records?tab=search&year=year-1&class=class-1&searched=1"]').exists()).toBe(true);
        // The two other paths of «Registos», for this class.
        expect(wrapper.find('[data-test="register-homework-link"]').attributes('href')).toBe('/records?tab=tpc&year=year-1&class=class-1');
        expect(wrapper.find('[data-test="panorama-link"]').attributes('href')).toBe('/records?tab=panorama&year=year-1&class=class-1');
        expect(wrapper.text()).not.toContain('Registos apresentados');
    });

    it('says how to get accumulation alerts when the year has no periods', () => {
        const notice = 'Para receber alertas de acumulação, configure os períodos de avaliação e confirme as respetivas datas.';

        expect(mountShow({ periodsNotice: notice }).text()).toContain(notice);
    });
});

describe('records Show — a data por omissão é o dia da aplicação', () => {
    afterEach(() => {
        vi.useRealTimers();
    });

    it('between 00:00 and 01:00 in Lisbon summer time the form already shows the new day', () => {
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(new Date('2026-07-15T23:30:00Z'));

        const wrapper = mountShow({ appTimezone: 'Europe/Lisbon' });

        expect((wrapper.find('input[type="date"]').element as HTMLInputElement).value).toBe('2026-07-16');
    });

    it('in winter the form shows the same day as the clock', () => {
        vi.useFakeTimers({ toFake: ['Date'] });
        vi.setSystemTime(new Date('2026-12-10T00:30:00Z'));

        const wrapper = mountShow({ appTimezone: 'Europe/Lisbon' });

        expect((wrapper.find('input[type="date"]').element as HTMLInputElement).value).toBe('2026-12-10');
    });

    it('keeps the date the teacher chose after saving a record', async () => {
        const wrapper = mountShow({ appTimezone: 'Europe/Lisbon' });
        const vm = wrapper.vm as unknown as { form: { occurred_at: string; description: string; post: ReturnType<typeof vi.fn>; reset: ReturnType<typeof vi.fn> } };

        await wrapper.find('input[type="date"]').setValue('2026-10-02');
        vm.form.description = 'Chegou depois do toque.';
        await wrapper.find('form').trigger('submit');

        const options = vm.form.post.mock.calls[0][1] as { onSuccess: () => void };
        options.onSuccess();

        expect(vm.form.occurred_at).toBe('2026-10-02');
        expect(vm.form.reset.mock.calls[0]).not.toContain('occurred_at');
    });
});

describe('records Show — regressar (E11)', () => {
    it('offers «Voltar à turma» and the list, when nothing says where the teacher came from', () => {
        const wrapper = mountShow();

        expect(wrapper.find('[data-test="back-to-class"]').attributes('href')).toBe('/classes/class-1');
        expect(wrapper.find('[data-test="back-to-class"]').text()).toContain('Voltar à turma');
        expect(wrapper.find('[data-test="back-to-list"]').attributes('href')).toBe('/records');
        expect(wrapper.find('[data-test="back-link"]').exists()).toBe(false);
    });

    it('says «Voltar ao aluno» when the way back is the student, and keeps «Voltar à turma»', () => {
        const wrapper = mountShow({ backUrl: '/classes/class-1/evolucao/enr-1', backLabel: 'Voltar ao aluno' });

        expect(wrapper.find('[data-test="back-link"]').attributes('href')).toBe('/classes/class-1/evolucao/enr-1');
        expect(wrapper.find('[data-test="back-link"]').text()).toContain('Voltar ao aluno');
        expect(wrapper.find('[data-test="back-to-class"]').exists()).toBe(true);
    });
});

/**
 * D-7: «Registos mais recentes» pode estar projetado na aula. O nome do aluno
 * fica oculto por omissão e só aparece com «Mostrar nomes»; o gesto não se
 * lembra — voltar à página repõe os nomes ocultos.
 */
describe('records Show — nomes ocultos nos registos mais recentes (D-7)', () => {
    const studentRecord = {
        ulid: 'R1', kind: 'incident', kind_label: 'Ocorrência disciplinar', enrollment_id: 1, domain_id: null,
        disciplinary_severity: 'minor', disciplinary_severity_label: 'Ligeira', homework_status: null, participation_level: null,
        activity_evaluation: null, activity_include_in_report: null, detail_label: null, description: 'Interrompeu a aula.',
        student: 'Aluna Fictícia', domain: null, occurred_at: '2026-10-03T00:00:00+01:00',
    };
    const classRecord = { ...studentRecord, ulid: 'R2', enrollment_id: null, student: null, description: 'Visita de estudo.' };

    function recentList(wrapper: VueWrapper) {
        return wrapper.get('ul.space-y-2');
    }

    beforeEach(() => {
        window.sessionStorage.clear();
        window.localStorage.clear();
    });

    it('oculta o nome por omissão e mantém o tipo, a descrição e a data', () => {
        const wrapper = mountShow({ records: [studentRecord] });
        const list = recentList(wrapper);

        expect(list.text()).not.toContain('Aluna Fictícia');
        expect(list.get('[data-test="record-subject"]').text()).toBe('Aluno');
        expect(list.text()).toContain('Ocorrência disciplinar');
        expect(list.text()).toContain('Interrompeu a aula.');
        expect(list.text()).toContain('2026');
        // Nem nos nomes acessíveis dos botões.
        expect(list.html()).not.toContain('Aluna Fictícia');

        const toggle = wrapper.get('[data-test="names-toggle"]');
        expect(toggle.element.tagName).toBe('BUTTON');
        expect(toggle.attributes('type')).toBe('button');
        expect(toggle.text()).toBe('Mostrar nomes');
        expect(toggle.attributes('aria-pressed')).toBe('false');
    });

    it('«Mostrar nomes» revela, e um segundo toque volta a ocultar', async () => {
        const wrapper = mountShow({ records: [studentRecord] });
        const toggle = wrapper.get('[data-test="names-toggle"]');

        await toggle.trigger('click');
        expect(recentList(wrapper).get('[data-test="record-subject"]').text()).toBe('Aluna Fictícia');
        expect(wrapper.find('button[aria-label="Editar registo de Aluna Fictícia"]').exists()).toBe(true);
        expect(toggle.attributes('aria-pressed')).toBe('true');

        await toggle.trigger('click');
        expect(recentList(wrapper).html()).not.toContain('Aluna Fictícia');
        expect(toggle.attributes('aria-pressed')).toBe('false');
    });

    it('não se lembra: voltar a montar a página repõe os nomes ocultos, sem guardar nada no browser', async () => {
        const first = mountShow({ records: [studentRecord] });
        await first.get('[data-test="names-toggle"]').trigger('click');
        expect(recentList(first).text()).toContain('Aluna Fictícia');
        first.unmount();

        const again = mountShow({ records: [studentRecord] });
        expect(recentList(again).html()).not.toContain('Aluna Fictícia');
        expect(again.get('[data-test="names-toggle"]').attributes('aria-pressed')).toBe('false');
        expect(window.localStorage.length).toBe(0);
        expect(window.sessionStorage.length).toBe(0);
    });

    it('«Preparar comunicação» não leva o nome ao diálogo enquanto os nomes estão ocultos', async () => {
        const wrapper = mount(Show, { props: baseProps({ records: [studentRecord] }), global: { stubs: { RecordCommunicationDialog: true } } });
        wrappers.push(wrapper);
        const prepare = () => wrapper.findAll('button').find((button) => button.text() === 'Preparar comunicação')!;

        await prepare().trigger('click');
        const hidden = wrapper.findComponent({ name: 'RecordCommunicationDialog' });
        expect(hidden.exists()).toBe(true);
        expect(hidden.props('studentName')).toBeNull();

        await wrapper.get('[data-test="names-toggle"]').trigger('click');
        expect(wrapper.findComponent({ name: 'RecordCommunicationDialog' }).props('studentName')).toBe('Aluna Fictícia');
    });

    it('a corrigir um registo (aberto pelo endereço, sem clicar), o aluno fica oculto e o enrollment_id intacto', async () => {
        const wrapper = mountShow({ records: [studentRecord], editingRecord: studentRecord, enrollments: [{ id: 1, name: 'Aluna Fictícia' }] });
        await nextTick();
        const hidden = wrapper.get('[data-test="editing-student-hidden"]');

        expect(hidden.text()).toContain('Aluno (oculto)');
        expect(wrapper.find('[data-test="editing-student-select"]').exists()).toBe(false);
        expect(wrapper.get('form').html()).not.toContain('Aluna Fictícia');
        expect((wrapper.vm as unknown as { form: { enrollment_id: number | null } }).form.enrollment_id).toBe(1);

        // O mesmo «Mostrar nomes» revela o seletor, já no aluno do registo.
        await hidden.get('[data-test="names-toggle"]').trigger('click');
        const select = wrapper.get('[data-test="editing-student-select"]');
        expect((select.element as HTMLSelectElement).value).toBe('1');
        expect(select.text()).toContain('Aluna Fictícia');
        expect(recentList(wrapper).get('[data-test="record-subject"]').text()).toBe('Aluna Fictícia');
    });

    it('a corrigir pelo lápis da lista, o aluno também fica oculto', async () => {
        const wrapper = mountShow({ records: [studentRecord], enrollments: [{ id: 1, name: 'Aluna Fictícia' }] });

        await wrapper.get('button[aria-label="Editar registo de um aluno"]').trigger('click');

        expect(wrapper.get('[data-test="editing-student-hidden"]').text()).toContain('Aluno (oculto)');
        expect(wrapper.get('form').html()).not.toContain('Aluna Fictícia');
        expect((wrapper.vm as unknown as { form: { enrollment_id: number | null } }).form.enrollment_id).toBe(1);
    });

    it('um registo da turma inteira diz-se sempre como tal, e sem nomes na lista não há botão', () => {
        const wrapper = mountShow({ records: [classRecord] });

        expect(recentList(wrapper).get('[data-test="record-subject"]').text()).toBe('Turma inteira');
        expect(wrapper.find('[data-test="names-toggle"]').exists()).toBe(false);
    });
});

/**
 * «Turma inteira» / «Alunos» (validação B, 25/12): os botões e as caixas de escolha viviam dentro de
 * uma <label>. Um toque no texto de ajuda ativava o primeiro controlo da etiqueta — «Turma inteira» —
 * e a escolha de alunos desaparecia sem aviso.
 */
describe('records Show — a quem se dirige o registo', () => {
    it('um toque no texto de ajuda não troca «Alunos» por «Turma inteira»', async () => {
        const wrapper = mountShow({ kinds: [{ value: 'note', label: 'Observação', group: 'other', group_label: 'Outros' }] });
        const target = wrapper.find('[data-test="record-target"]');

        expect(target.element.tagName).toBe('DIV');
        expect(target.attributes('role')).toBe('group');

        const students = target.findAll('button').find((button) => button.text() === 'Alunos');
        await students!.trigger('click');
        expect(students!.attributes('aria-pressed')).toBe('true');
        expect(wrapper.text()).toContain('Selecionar todos');

        await target.findAll('p').find((p) => p.text().startsWith('Selecione um ou mais alunos'))!.trigger('click');

        expect(wrapper.text()).toContain('Selecionar todos');
        expect(target.findAll('button').find((button) => button.text() === 'Turma inteira')!.attributes('aria-pressed')).toBe('false');
    });
});
