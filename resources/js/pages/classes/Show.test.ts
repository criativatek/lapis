import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import PossibleStudentsDialog from '@/components/students/PossibleStudentsDialog.vue';
import { storageOwner } from '@/lib/profileRequirement';
import Show from './Show.vue';

type MockForm = Record<string, unknown> & { errors: Record<string, string> };

// O `router` vive aqui, e não num `import { router }` do mock: importá-lo no topo
// avaliava a fábrica do vi.mock antes de `vue` estar inicializado
// («Cannot access '__vi_import_2__' before initialization»).
const mocks = vi.hoisted(() => ({
    forms: [] as MockForm[],
    router: {
        post: vi.fn(),
        put: vi.fn(),
        delete: vi.fn(),
        get: vi.fn(),
    },
    // `canFollowUp` lê os módulos; `impersonating`, a sessão de suporte técnico.
    page: { props: { modules: [] as string[], readOnlyModules: [] as string[], impersonating: false } },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    router: mocks.router,
    usePage: () => mocks.page,
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            recentlySuccessful: false,
            post: vi.fn(),
            put: vi.fn(),
            reset: vi.fn(),
            clearErrors: vi.fn(),
            transform: vi.fn(function (this: MockForm) {
                return this;
            }),
        }) as MockForm;

        mocks.forms.push(form);

        return form;
    },
}));

const wrappers: VueWrapper[] = [];

function baseProps() {
    return {
        schoolClass: {
            id: 1,
            ulid: 'class-1',
            label: '7.º A',
            is_support_class: false,
            subject: 'Matemática',
            academic_year: '2026/2027',
            grade_level: '7.º',
            status: 'active',
            status_label: 'Ativa',
            // Set so the page renders the plain "Avaliada por" line rather
            // than the profile-assignment form — irrelevant to this fix and
            // kept out of the way.
            profile_name: 'Perfil Teste',
            archived: false,
            archived_at: null,
            eligible_for_deletion_at: null,
            is_eligible_for_deletion: false,
            retention_elapsed: false,
            can_delete_in_preparation: false,
        },
        students: [],
        former_students: [],
        availableProfiles: [],
        recurringLessonSlots: null,
        // `null` a par de `recurringLessonSlots`, e pela mesma razão: sem o
        // módulo das aulas não há tempos onde usar um grupo, e a secção
        // «Grupos» não existe de todo. Estes casos são sobre a remoção de um
        // aluno e não passam sequer por ali.
        classGroups: null,
        classGroupsDefaultDate: null,
        subjectParticipationReasons: [
            { value: 'alternative_subject', label: 'Frequenta disciplina alternativa' },
            { value: 'other', label: 'Outro motivo' },
        ],
        canManageSubjectParticipation: true,
        previousClasses: [],
    };
}

function option(version_id: number, label: string) {
    return {
        version_id,
        label,
        group: 'same_year_subject' as 'same_year_subject' | 'same_year_other' | 'other_year_subject',
        same_year: true,
        same_subject: true,
        is_current: false,
    };
}

function mountPage(schoolClassOverrides: Record<string, unknown> = {}, extraProps: Record<string, unknown> = {}) {
    const props = baseProps();
    const wrapper = mount(Show, {
        props: {
            ...props,
            ...extraProps,
            schoolClass: { ...props.schoolClass, ...schoolClassOverrides },
        },
    });

    wrappers.push(wrapper);

    return wrapper;
}

/**
 * `Show.vue` creates its forms in a fixed order: n.º de processo, perfil,
 * THE ENROLLMENT FORM (index 2 — the only one that can ever carry
 * `errors.limit`), edição, foto do aluno, importação de pauta, fotos em lote.
 */
function enrollmentForm(): MockForm {
    return mocks.forms[2];
}

afterEach(() => {
    mocks.forms.length = 0;
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

/**
 * `StudentEnrollmentService::enrollNew()` blocks a new enrolment over the
 * organization's `active_students` quota via
 * `ValidationException::withMessages(['limit' => ...])`, which Inertia
 * surfaces as `form.errors.limit` on THIS form (`classes.students.store`) —
 * never on `editForm`, `processNumberForm`, `profileForm`, `importForm` or
 * `photoForm`, since none of those can grow active_students. Before this
 * fix, nothing on this page read that key.
 */
describe('classes/Show — enrollment quota (limit) error', () => {
    it('shows nothing about a quota when there is no limit error', () => {
        const wrapper = mountPage();

        expect(wrapper.text()).not.toContain('Atingiu o limite');
    });

    it('renders the backend quota message once the enrollment form.errors.limit is set', async () => {
        // Com alunos, o formulário de inscrição está à vista (numa turma vazia abre-se a pedido).
        const wrapper = mountPage({}, { students: [student()] });

        enrollmentForm().errors.limit =
            'Atingiu o limite de 300 alunos ativos do seu plano. Os dados existentes são mantidos — para inscrever outro, arquive primeiro uma turma que já não leciona ou mude de plano.';
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).toContain(
            'Atingiu o limite de 300 alunos ativos do seu plano. Os dados existentes são mantidos — para inscrever outro, arquive primeiro uma turma que já não leciona ou mude de plano.',
        );
    });

    it('does not leak the enrollment form limit error onto an unrelated form', async () => {
        const wrapper = mountPage();

        // A stray `limit` key on a DIFFERENT form's errors must never surface
        // through the enrollment section — proves the InputError added for
        // this fix is bound to the enrollment `form`, not to any other one.
        mocks.forms[0].errors.limit = 'Erro estranho de outro formulário.';
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).not.toContain('Erro estranho de outro formulário.');
    });
});

function student(overrides: Record<string, unknown> = {}) {
    return {
        ulid: 'enrollment-1',
        id: 1,
        class_group_id: null,
        class_group_since: null,
        name: 'Maria Teste',
        has_identity: true,
        pseudonym: 'ALU-AAAA',
        class_number: 1,
        process_number: null,
        enrolled_on: '2026-09-14',
        is_late_entry: false,
        status_label: 'Inscrito',
        photo_url: null,
        can_be_removed: true,
        removal_discards: [],
        origins: [],
        subject_participation: null,
        external_result: null,
        ...overrides,
    };
}

function removeButton(wrapper: VueWrapper, name: string) {
    return wrapper
        .findAll('button')
        .find((button) =>
            (button.attributes('aria-label') ?? '').startsWith(`Remover ${name}`) ||
            (button.attributes('aria-label') ?? '').startsWith(`${name} não pode`),
        );
}

/**
 * REMOVER UM ALUNO, DITO ANTES DA TENTATIVA.
 *
 * O servidor continua a ser quem recusa (`EnrollmentController::destroy`).
 * Isto é o que a página consegue explicar de antemão, para que ninguém carregue
 * três vezes no mesmo botão sem perceber porquê — que foi o relato de produção.
 */
describe('classes/Show — remover um aluno com história', () => {
    it('keeps the remove button usable for a student with nothing attached', () => {
        const wrapper = mount(Show, {
            props: { ...baseProps(), students: [student()] },
        });
        wrappers.push(wrapper);

        const button = removeButton(wrapper, 'Maria Teste');

        expect(button).toBeDefined();
        expect(button!.attributes('disabled')).toBeUndefined();
    });

    it('asks, warning about the observations, and sends confirm_discard when something would be discarded', async () => {
        const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(true);
        const wrapper = mount(Show, {
            props: {
                ...baseProps(),
                students: [student({ removal_discards: ['observações nos elementos de avaliação'] })],
            },
        });
        wrappers.push(wrapper);

        const button = removeButton(wrapper, 'Maria Teste');
        // Fora de uma sessão de suporte, nenhuma linha sobre ela.
        expect(wrapper.find('[data-test="support-removal-notice"]').exists()).toBe(false);
        expect(button!.attributes('title')).toBe('Remover (apaga as observações nos elementos de avaliação deste aluno)');
        // O `title` não aparece num ecrã tátil: o nome acessível diz o mesmo.
        expect(button!.attributes('aria-label')).toBe(
            'Remover Maria Teste da turma (apaga as observações nos elementos de avaliação)',
        );

        await button!.trigger('click');

        expect(confirmSpy).toHaveBeenCalledTimes(1);
        const question = String(confirmSpy.mock.calls[0][0]);
        expect(question).toContain('Remover Maria Teste da turma?');
        expect(question).toContain('As observações nos elementos de avaliação sobre este aluno serão apagadas.');
        expect(question).toContain('não pode ser desfeita');
        expect(mocks.router.delete).toHaveBeenCalledWith(
            '/classes/class-1/students/enrollment-1',
            expect.objectContaining({ data: { confirm_discard: true } }),
        );

        confirmSpy.mockRestore();
    });

    it('names the adaptation exceptions in the question, the title and the accessible name', async () => {
        const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(false);
        const wrapper = mount(Show, {
            props: {
                ...baseProps(),
                students: [
                    student({
                        removal_discards: [
                            'observações nos elementos de avaliação',
                            'exceções à aplicação de adaptações',
                        ],
                    }),
                    student({
                        ulid: 'enrollment-2',
                        id: 2,
                        class_number: 2,
                        name: 'Rita Teste',
                        removal_discards: ['exceções à aplicação de adaptações'],
                    }),
                ],
            },
        });
        wrappers.push(wrapper);

        const deletesBefore = mocks.router.delete.mock.calls.length;
        const both = removeButton(wrapper, 'Maria Teste');
        expect(both!.attributes('title')).toBe(
            'Remover (apaga as observações nos elementos de avaliação e as exceções à aplicação de adaptações deste aluno)',
        );
        await both!.trigger('click');
        expect(String(confirmSpy.mock.calls[0][0])).toContain(
            'As observações nos elementos de avaliação e as exceções à aplicação de adaptações sobre este aluno serão apagadas.',
        );

        const onlyExceptions = removeButton(wrapper, 'Rita Teste');
        expect(onlyExceptions!.attributes('title')).toBe(
            'Remover (apaga as exceções à aplicação de adaptações deste aluno)',
        );
        expect(onlyExceptions!.attributes('aria-label')).toBe(
            'Remover Rita Teste da turma (apaga as exceções à aplicação de adaptações)',
        );
        await onlyExceptions!.trigger('click');
        expect(String(confirmSpy.mock.calls[1][0])).toContain(
            'As exceções à aplicação de adaptações sobre este aluno serão apagadas.',
        );
        // Recusado no diálogo: nenhum pedido sai.
        expect(mocks.router.delete.mock.calls.length).toBe(deletesBefore);

        confirmSpy.mockRestore();
    });

    it('keeps the plain confirm and the plain request when nothing would be discarded', async () => {
        mocks.router.delete.mockClear();
        const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(true);
        const wrapper = mount(Show, {
            props: { ...baseProps(), students: [student()] },
        });
        wrappers.push(wrapper);

        await removeButton(wrapper, 'Maria Teste')!.trigger('click');

        expect(confirmSpy).toHaveBeenCalledWith('Remover Maria Teste da turma?');
        const options = mocks.router.delete.mock.calls[0][1] as Record<string, unknown>;
        expect(options).not.toHaveProperty('data');

        confirmSpy.mockRestore();
    });

    it('disables it — without hiding it — once there is history', () => {
        const wrapper = mount(Show, {
            props: {
                ...baseProps(),
                students: [student({ can_be_removed: false })],
            },
        });
        wrappers.push(wrapper);

        const button = removeButton(wrapper, 'Maria Teste');

        // ESCONDER SERIA PIOR: o professor ficava à procura de um botão que
        // não estava lá. Fica visível, desativado, e diz porquê.
        expect(button).toBeDefined();
        expect(button!.attributes('disabled')).toBeDefined();
        expect(button!.attributes('title')).toContain('registos pedagógicos');
        expect(button!.attributes('aria-label')).toContain('não pode ser removido');
    });

    it('in a support session, disables — without hiding — the removal that would discard the teacher\'s text, and says why', async () => {
        mocks.page.props.impersonating = true;
        mocks.router.delete.mockClear();
        const confirmSpy = vi.spyOn(window, 'confirm').mockReturnValue(true);

        try {
            const wrapper = mount(Show, {
                props: {
                    ...baseProps(),
                    students: [
                        student({ removal_discards: ['exceções à aplicação de adaptações'] }),
                        student({ ulid: 'enrollment-2', id: 2, class_number: 2, name: 'Rita Teste' }),
                    ],
                },
            });
            wrappers.push(wrapper);

            // Com história que a remoção apagaria: o servidor recusaria, o botão di-lo.
            const blocked = removeButton(wrapper, 'Maria Teste');
            expect(blocked).toBeDefined();
            expect(blocked!.attributes('disabled')).toBeDefined();
            expect(blocked!.attributes('title')).toBe(
                'Não disponível numa sessão de suporte técnico: apagaria as exceções à aplicação de adaptações deste aluno',
            );
            expect(blocked!.attributes('aria-label')).toBe(
                'Remover Maria Teste da turma: não disponível numa sessão de suporte técnico, porque apagaria as exceções à aplicação de adaptações',
            );
            // A razão também à vista (o `title` de um botão desativado não aparece, nem no tátil),
            // ligada ao botão desativado.
            const notice = wrapper.get('[data-test="support-removal-notice"]');
            expect(notice.text()).toBe(
                'Numa sessão de suporte técnico não é possível remover alunos com observações ou exceções à aplicação de adaptações registadas.',
            );
            expect(notice.attributes('id')).toBeTruthy();
            expect(blocked!.attributes('aria-describedby')).toBe(notice.attributes('id'));
            await blocked!.trigger('click');
            expect(confirmSpy).not.toHaveBeenCalled();
            expect(mocks.router.delete).not.toHaveBeenCalled();

            // Sem nada a apagar (um aluno acrescentado por engano): continua possível.
            const plain = removeButton(wrapper, 'Rita Teste');
            expect(plain!.attributes('disabled')).toBeUndefined();
            expect(plain!.attributes('aria-label')).toBe('Remover Rita Teste da turma');
            expect(plain!.attributes('aria-describedby')).toBeUndefined();
        } finally {
            mocks.page.props.impersonating = false;
            confirmSpy.mockRestore();
        }
    });
});

/**
 * «Escolher outro ficheiro», visto deste lado: quem desiste da
 * pré-visualização volta ao passo de carregamento, e não apenas à turma.
 */
describe('classes/Show — o regresso da pré-visualização da importação', () => {
    afterEach(() => {
        window.history.replaceState({}, '', '/');
    });

    // O diálogo é teleportado para o <body>, fora da árvore do componente —
    // daí a leitura ser feita ao documento e não ao wrapper.
    const dialogText = () => document.body.textContent ?? '';

    it('leaves the import dialog closed on a normal visit', async () => {
        window.history.replaceState({}, '', '/classes/class-1');

        const wrapper = mountPage();
        await wrapper.vm.$nextTick();

        expect(dialogText()).not.toContain('Importar lista de turma');
    });

    it('reopens the upload dialog when coming back from a discarded import', async () => {
        window.history.replaceState({}, '', '/classes/class-1?importar=1');

        const wrapper = mountPage();
        await wrapper.vm.$nextTick();

        expect(dialogText()).toContain('Importar lista de turma');
        // E o marcador sai do URL, para que uma atualização da página não
        // reabra um diálogo que o professor entretanto fechou.
        expect(window.location.search).toBe('');
    });
});

/**
 * «CONCLUIR» NOS DOIS SÍTIOS. Numa turma de trinta alunos o botão do topo sai
 * do ecrã; o do fim da lista é o mesmo gesto — um link, sem mutação.
 */
describe('classes/Show — Concluir no topo e no fim', () => {
    it('offers Concluir twice, with the same destination, only when there are students', () => {
        const withStudents = mount(Show, { props: { ...baseProps(), students: [student()] } });
        wrappers.push(withStudents);

        const concluir = withStudents.findAll('a').filter((a) => a.text() === 'Concluir');

        expect(concluir).toHaveLength(2);
        // «Concluir» sai da turma: a própria página já não é um destino (E12).
        expect(concluir.map((a) => a.attributes('href'))).toEqual(['/classes', '/classes']);
        // Largura total em mobile, sem ficar fixo por cima da lista.
        expect(concluir[1].attributes('class') ?? '').toContain('w-full');

        // Sem alunos não há nada a concluir: o botão só aparece quando a lista tem alunos.
        const empty = mountPage();

        expect(empty.findAll('a').filter((a) => a.text() === 'Concluir')).toHaveLength(0);
    });
});

/**
 * E12: uma turma arquivada não mostra «Adicionar aluno / Importar lista», e uma
 * turma em preparação explica o que faz «Ativar turma».
 */
describe('classes/Show — arquivada e em preparação', () => {
    it('hides the add-students section (and the closing Concluir) on an archived class', () => {
        const props = baseProps();
        const wrapper = mount(Show, {
            props: { ...props, students: [student()], schoolClass: { ...props.schoolClass, archived: true, status: 'archived' } },
        });
        wrappers.push(wrapper);

        expect(wrapper.find('[data-test="add-students-section"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Importar lista');
        expect(wrapper.findAll('a').filter((a) => a.text() === 'Concluir')).toHaveLength(0);
    });

    it('hides the schedule and group forms and the status badge on an archived class', () => {
        const props = baseProps();
        const wrapper = mount(Show, {
            props: { ...props, recurringLessonSlots: [], classGroups: [], schoolClass: { ...props.schoolClass, archived: true, status: 'archived', status_label: 'Arquivada' } },
        });
        wrappers.push(wrapper);

        expect(wrapper.find('#horario').exists()).toBe(false);
        expect(wrapper.find('#grupos').exists()).toBe(false);

        const live = mount(Show, { props: { ...props, recurringLessonSlots: [], classGroups: [] } });
        wrappers.push(live);
        expect(live.find('#horario').exists()).toBe(true);
    });

    it('preselects the only profile of the class year without saving it', () => {
        const props = baseProps();
        const wrapper = mount(Show, {
            props: {
                ...props,
                schoolClass: { ...props.schoolClass, profile_name: null },
                availableProfiles: [
                    { ...option(5, 'Do ano'), group: 'same_year_subject', same_year: true, same_subject: true },
                    { ...option(6, 'Outra disciplina'), group: 'same_year_other', same_year: true, same_subject: false },
                    { ...option(7, 'Antigo · 2025/2026'), group: 'other_year_subject', same_year: false, same_subject: true },
                ],
            },
        });
        wrappers.push(wrapper);

        expect(mocks.forms.some((form) => form.assessment_profile_version_id === 5)).toBe(true);
        expect(mocks.router.put).not.toHaveBeenCalled();
    });

    it('says what to do when no profile is available, by who can manage them', () => {
        const props = baseProps();
        const base = { ...props, schoolClass: { ...props.schoolClass, profile_name: null } };

        const owner = mount(Show, { props: { ...base, profilesInPreparation: true, canManageProfiles: true } });
        wrappers.push(owner);
        expect(owner.get('[data-test="no-available-profiles"]').text()).toContain('em preparação');
        expect(owner.get('[data-test="no-available-profiles"] a').attributes('href')).toBe('/assessment-profiles');

        const member = mount(Show, { props: { ...base, canManageProfiles: false } });
        wrappers.push(member);
        expect(member.get('[data-test="no-available-profiles"]').text()).toContain('Peça ao responsável');
        expect(member.find('[data-test="no-available-profiles"] a').exists()).toBe(false);
    });

    it('só com perfis de outras disciplinas, oferece criar um desta, com regresso à turma', async () => {
        const props = baseProps();
        const otherOnly = [{ ...option(6, 'Outra disciplina'), group: 'same_year_other' as const, same_year: true, same_subject: false }];
        const base = { ...props, schoolClass: { ...props.schoolClass, profile_name: null }, availableProfiles: otherOnly };

        const owner = mount(Show, { props: { ...base, canManageProfiles: true } });
        wrappers.push(owner);
        const link = owner.get('[data-test="no-same-subject-profile"] a');
        expect(link.attributes('href')).toBe('/assessment-profiles');

        // Ao sair por aqui, fica a tarefa em espera que a faixa «Voltar à turma…» retoma.
        window.sessionStorage.clear();
        await link.trigger('click');
        const stored = JSON.parse(window.sessionStorage.getItem('lapispro:perfil-em-falta:tarefa') ?? 'null');
        expect(stored?.value).toMatchObject({ class_ulid: props.schoolClass.ulid, return_url: `/classes/${props.schoolClass.ulid}` });

        const member = mount(Show, { props: { ...base, canManageProfiles: false } });
        wrappers.push(member);
        expect(member.find('[data-test="no-same-subject-profile"]').exists()).toBe(false);
    });

    it('sem perfis disponíveis, a ligação também deixa a tarefa em espera', async () => {
        const props = baseProps();
        const owner = mount(Show, { props: { ...props, schoolClass: { ...props.schoolClass, profile_name: null }, canManageProfiles: true } });
        wrappers.push(owner);

        window.sessionStorage.clear();
        await owner.get('[data-test="no-available-profiles"] a').trigger('click');
        const stored = JSON.parse(window.sessionStorage.getItem('lapispro:perfil-em-falta:tarefa') ?? 'null');
        expect(stored?.value?.class_ulid).toBe(props.schoolClass.ulid);
    });

    it('não escreve por cima de uma tarefa desta turma que guarda um rascunho', async () => {
        const props = baseProps();
        const owner = mount(Show, { props: { ...props, schoolClass: { ...props.schoolClass, profile_name: null }, canManageProfiles: true } });
        wrappers.push(owner);

        window.sessionStorage.clear();
        const draftTask = { class_ulid: props.schoolClass.ulid, class_label: props.schoolClass.label, return_label: 'Voltar a criar o elemento', return_url: `/classes/${props.schoolClass.ulid}/instruments/create`, has_draft: true };
        window.sessionStorage.setItem('lapispro:perfil-em-falta:tarefa', JSON.stringify({ owner: storageOwner(undefined), value: draftTask, saved_at: Date.now() }));

        await owner.get('[data-test="no-available-profiles"] a').trigger('click');
        const stored = JSON.parse(window.sessionStorage.getItem('lapispro:perfil-em-falta:tarefa') ?? 'null');
        expect(stored?.value).toMatchObject({ has_draft: true, return_label: 'Voltar a criar o elemento' });
    });

    it('keeps the section on a live class', () => {
        const wrapper = mountPage();

        expect(wrapper.find('[data-test="add-students-section"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Importar lista');
    });

    it('explains Ativar turma only while the class is in preparation', () => {
        const preparation = mountPage({ status: 'preparation', status_label: 'Em preparação' });

        expect(preparation.get('[data-test="activation-hint"]').text()).toContain('Ativar turma');

        expect(mountPage().find('[data-test="activation-hint"]').exists()).toBe(false);
    });

    it('shows the help articles it is given and nothing without them', () => {
        const props = baseProps();
        const withHelp = mount(Show, { props: { ...props, helpArticles: [{ id: 'students.enroll', title: 'Inscrever um aluno numa turma', summary: 'Como.' }] } });
        wrappers.push(withHelp);

        expect(withHelp.text()).toContain('Precisa de ajuda?');
        expect(mountPage().text()).not.toContain('Precisa de ajuda?');
    });
});

describe('classes/Show — turma de apoio', () => {
    it('shows every origin class and number under the name', () => {
        const props = baseProps();
        const wrapper = mount(Show, {
            props: {
                ...props,
                schoolClass: { ...props.schoolClass, is_support_class: true },
                students: [
                    student({
                        origins: [
                            { label: '8.º F', class_number: 12 },
                            { label: '8.º G', class_number: null },
                        ],
                    }),
                ],
            },
        });
        wrappers.push(wrapper);

        expect(wrapper.text()).toContain('8.º F, n.º 12 · 8.º G');
        expect(wrapper.text()).not.toContain('8.º G, n.º');
    });

    it('shows no origin line in a normal class', () => {
        const wrapper = mount(Show, {
            props: { ...baseProps(), students: [student({ origins: [{ label: '8.º F', class_number: 12 }] })] },
        });
        wrappers.push(wrapper);

        expect(wrapper.text()).not.toContain('8.º F, n.º 12');
    });
});

describe('classes/Show — eliminar turma em preparação', () => {
    function deleteButton(wrapper: VueWrapper) {
        return wrapper.findAll('button').find((button) => button.text().includes('Eliminar definitivamente'));
    }

    it('offers it only when the server says the class is eligible', () => {
        const props = baseProps();
        const eligible = mount(Show, {
            props: { ...props, schoolClass: { ...props.schoolClass, status: 'preparation', can_delete_in_preparation: true } },
        });
        const notEligible = mount(Show, {
            props: { ...props, schoolClass: { ...props.schoolClass, status: 'preparation' } },
        });
        wrappers.push(eligible, notEligible);

        // Vive no menu ⋯ (um gesto de distância), nunca como botão à vista.
        expect(eligible.find('[data-test="class-more-actions"]').exists()).toBe(true);
        expect(notEligible.find('[data-test="class-more-actions"]').exists()).toBe(false);
        expect(deleteButton(eligible)).toBeUndefined();
        expect(deleteButton(notEligible)).toBeUndefined();
    });
});

describe('classes/Show — perfil, versão e escala', () => {
    const profile = { name: 'Perfil Teste', version_number: 2, scale_name: 'Percentagem (0 a 100)' };

    it('diz o perfil, a versão e a escala da turma', () => {
        const text = mountPage({ profile, profile_update: null }).text();

        expect(text).toContain('Avaliada por:');
        expect(text).toContain('Perfil Teste');
        expect(text).toContain('versão 2');
        expect(text).toContain('Percentagem (0 a 100)');
    });

    it('sem versão mais recente não mostra aviso nem botão', () => {
        const wrapper = mountPage({ profile, profile_update: null });

        expect(wrapper.find('[data-testid="profile-update"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Rever e aplicar alterações');
    });

    it('com versão mais recente avisa e leva à pré-visualização existente', () => {
        const wrapper = mountPage({
            profile,
            profile_update: {
                version_number: 3,
                scale_name: 'Escala 1 a 5',
                review_url: '/classes/class-1/profile-migration?to=01VERSION',
            },
        });
        const notice = wrapper.get('[data-testid="profile-update"]');

        expect(notice.text()).toContain('Existe uma versão mais recente deste perfil: versão 3, Escala 1 a 5.');
        expect(notice.text()).toContain('A turma continua na versão 2 até rever e aplicar as alterações.');

        const link = notice.get('a');

        expect(link.text()).toBe('Rever e aplicar alterações');
        expect(link.attributes('href')).toBe('/classes/class-1/profile-migration?to=01VERSION');
        expect(link.classes()).toContain('min-h-11');
    });

    it('a quem não pode aplicar (coprofessor) diz que só o titular aplica uma nova versão, sem ligação', () => {
        const wrapper = mountPage({
            profile,
            profile_update: null,
            profile_update_blocked: { version_number: 3 },
            can_apply_profile: false,
        });
        const notice = wrapper.get('[data-testid="profile-update-blocked"]');

        expect(notice.text()).toContain('Existe uma versão mais recente deste perfil (versão 3).');
        expect(notice.text()).toContain('Só o professor titular pode aplicar uma nova versão.');
        expect(notice.find('a').exists()).toBe(false);
        expect(wrapper.find('[data-testid="profile-update"]').exists()).toBe(false);
    });

    it('numa turma sem perfil, quem não pode aplicar não vê o seletor e lê quem pode', () => {
        const wrapper = mountPage({ profile_name: null, profile: null, profile_update: null, can_apply_profile: false });

        expect(wrapper.get('[data-testid="profile-assign-blocked"]').text()).toBe('Só o professor titular pode aplicar uma nova versão.');
        expect(wrapper.find('select').exists()).toBe(false);
    });
});

/**
 * E09 — AS DUAS AUTORIZAÇÕES EXCECIONAIS sobre um aluno que já não frequenta a
 * turma. A página só as oferece a quem o servidor diz que pode; o servidor
 * volta a perguntar à política em cada pedido.
 */
describe('classes/Show — autorizações excecionais (E09)', () => {
    const formerStudent = (overrides: Record<string, unknown> = {}) => ({
        ulid: 'enrollment-9',
        name: 'Rui Teste',
        class_number: 9,
        state_label: 'Mudou de turma',
        late_assessment: null,
        ...overrides,
    });

    function mountWithFormer(overrides: Record<string, unknown> = {}, former = formerStudent()) {
        const wrapper = mount(Show, {
            props: { ...baseProps(), former_students: [former], ...overrides },
        });
        wrappers.push(wrapper);

        return wrapper;
    }

    const exceptionForm = () => mocks.forms[mocks.forms.length - 1];
    const submitButton = () => document.body.querySelector<HTMLButtonElement>('[data-testid="exception-submit"]');

    it('hides the actions when the server says the user cannot grant them', () => {
        const wrapper = mountWithFormer({ canGrantEnrollmentExceptions: false });

        expect(wrapper.find('[data-testid="authorize-late-assessment"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="reactivate-enrollment"]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Rui Teste');
    });

    it('says in one sentence who grants the exceptions in an institution', () => {
        const withNote = mountWithFormer({ canGrantEnrollmentExceptions: false, exceptionsAreGrantedByOwner: true });
        const withoutNote = mountWithFormer({ canGrantEnrollmentExceptions: false });

        expect(withNote.get('[data-testid="exceptions-institutional-note"]').text()).toBe(
            'Nesta organização, as autorizações excecionais são dadas pelo responsável da organização.',
        );
        expect(withoutNote.find('[data-testid="exceptions-institutional-note"]').exists()).toBe(false);
    });

    it('offers both actions when permitted, and revoke instead of authorize once authorized', () => {
        const plain = mountWithFormer({ canGrantEnrollmentExceptions: true });

        expect(plain.get('[data-testid="authorize-late-assessment"]').text()).toBe('Autorizar avaliações');
        expect(plain.get('[data-testid="reactivate-enrollment"]').text()).toBe('Reativar inscrição');
        expect(plain.find('[data-testid="revoke-late-assessment"]').exists()).toBe(false);
        expect(plain.find('[data-testid="late-assessment-badge"]').exists()).toBe(false);

        const authorized = mountWithFormer(
            { canGrantEnrollmentExceptions: true },
            formerStudent({ late_assessment: { authorized_at: '2026-12-01T10:00:00+00:00', reason: 'Prova antes da saída.' } }),
        );

        expect(authorized.get('[data-testid="late-assessment-badge"]').text()).toBe('Avaliações autorizadas');
        expect(authorized.get('[data-testid="revoke-late-assessment"]').text()).toBe('Retirar autorização');
        expect(authorized.find('[data-testid="authorize-late-assessment"]').exists()).toBe(false);
    });

    it('shows the badge to a user who cannot grant too (read-only)', () => {
        const wrapper = mountWithFormer(
            { canGrantEnrollmentExceptions: false },
            formerStudent({ late_assessment: { authorized_at: '2026-12-01T10:00:00+00:00', reason: 'x' } }),
        );

        expect(wrapper.find('[data-testid="late-assessment-badge"]').exists()).toBe(true);
        expect(wrapper.find('[data-testid="revoke-late-assessment"]').exists()).toBe(false);
    });

    it('keeps the dialog submit disabled until there is a justification AND the confirmation', async () => {
        const wrapper = mountWithFormer({ canGrantEnrollmentExceptions: true });

        await wrapper.get('[data-testid="authorize-late-assessment"]').trigger('click');
        await wrapper.vm.$nextTick();

        expect(document.body.textContent).toContain('Autorizar avaliações após a saída');
        expect(submitButton()?.disabled).toBe(true);

        exceptionForm().reason = 'Curta';
        exceptionForm().confirmed = true;
        await wrapper.vm.$nextTick();
        expect(submitButton()?.disabled).toBe(true);

        exceptionForm().reason = 'Prova feita antes da saída do aluno.';
        exceptionForm().confirmed = false;
        await wrapper.vm.$nextTick();
        expect(submitButton()?.disabled).toBe(true);

        exceptionForm().confirmed = true;
        await wrapper.vm.$nextTick();
        expect(submitButton()?.disabled).toBe(false);
    });

    it('explains the consequences of reactivating and shows the server errors under the fields', async () => {
        const wrapper = mountWithFormer({ canGrantEnrollmentExceptions: true });

        await wrapper.get('[data-testid="reactivate-enrollment"]').trigger('click');
        await wrapper.vm.$nextTick();

        const text = document.body.textContent ?? '';
        expect(text).toContain('«Inscrito»');
        expect(text).toContain('o histórico fica intacto');
        expect(text).toContain('limite de alunos ativos do plano');
        expect(text).toContain('Confirmo que esta exceção é necessária e que sou responsável por ela.');

        exceptionForm().errors.limit = 'Atingiu o limite de 300 alunos ativos do seu plano.';
        exceptionForm().errors.reason = 'A justificação deve ter pelo menos 10 caracteres.';
        await wrapper.vm.$nextTick();

        expect(document.body.textContent).toContain('Atingiu o limite de 300 alunos ativos do seu plano.');
        expect(document.body.textContent).toContain('A justificação deve ter pelo menos 10 caracteres.');
    });

    it('posts the justification to the reactivation route', async () => {
        const wrapper = mountWithFormer({ canGrantEnrollmentExceptions: true });

        await wrapper.get('[data-testid="reactivate-enrollment"]').trigger('click');
        await wrapper.vm.$nextTick();

        exceptionForm().reason = 'Regressou à turma em janeiro.';
        exceptionForm().confirmed = true;
        await wrapper.vm.$nextTick();

        submitButton()?.closest('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        await wrapper.vm.$nextTick();

        const post = exceptionForm().post as ReturnType<typeof vi.fn>;
        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/classes/class-1/students/enrollment-9/reactivation');
    });

    it('shows the exit date, or says it is still to be indicated', () => {
        const withDate = mountWithFormer({ canGrantEnrollmentExceptions: false }, formerStudent({ left_on: '2026-11-02' }));
        const withoutDate = mountWithFormer({ canGrantEnrollmentExceptions: false }, formerStudent({ left_on: null }));

        expect(withDate.get('[data-testid="exit-date-line"]').text()).toBe('Saiu a 02/11/2026');
        expect(withoutDate.get('[data-testid="exit-date-line"]').text()).toBe('Data de saída por indicar');
    });

    it('offers the exit date control only to whoever may grant, worded by whether a date exists', () => {
        const cannot = mountWithFormer({ canGrantEnrollmentExceptions: false });
        const indicate = mountWithFormer({ canGrantEnrollmentExceptions: true });
        const correct = mountWithFormer({ canGrantEnrollmentExceptions: true }, formerStudent({ left_on: '2026-11-02' }));

        expect(cannot.find('[data-testid="record-exit-date"]').exists()).toBe(false);
        expect(indicate.get('[data-testid="record-exit-date"]').text()).toBe('Indicar data de saída');
        expect(correct.get('[data-testid="record-exit-date"]').text()).toBe('Corrigir data');
    });

    it('saves the exit date to its own route', async () => {
        const wrapper = mountWithFormer({ canGrantEnrollmentExceptions: true });

        await wrapper.get('[data-testid="record-exit-date"]').trigger('click');
        await wrapper.vm.$nextTick();

        // Declared before the exceptions form, so it is the one before the last.
        const exitForm = mocks.forms[mocks.forms.length - 2];
        exitForm.left_on = '2026-11-02';
        await wrapper.vm.$nextTick();

        document.body.querySelector<HTMLButtonElement>('[data-testid="exit-date-submit"]')?.closest('form')
            ?.dispatchEvent(new Event('submit', { cancelable: true }));
        await wrapper.vm.$nextTick();

        const put = exitForm.put as ReturnType<typeof vi.fn>;
        expect(put).toHaveBeenCalledTimes(1);
        expect(put.mock.calls[0][0]).toBe('/classes/class-1/students/enrollment-9/exit-date');
    });

    it('lists the history of exceptions, collapsed, with the justification where there is one', () => {
        const wrapper = mountWithFormer({
            canGrantEnrollmentExceptions: true,
            enrollment_exception_history: [
                { ulid: 'e1', at: '2026-12-01T10:00:00+00:00', event: 'enrollment.late_assessment_authorized', label: 'Avaliações após a saída autorizadas', student: 'Rui Teste', by: 'Ana Martins', reason: 'Prova antes da saída.' },
                { ulid: 'e2', at: '2026-12-02T10:00:00+00:00', event: 'enrollment.late_assessment_revoked', label: 'Autorização retirada', student: 'Rui Teste', by: 'Ana Martins', reason: null },
            ],
        });

        const history = wrapper.get('[data-testid="exceptions-history"]');
        expect(history.element.tagName).toBe('DETAILS');
        expect(history.attributes('open')).toBeUndefined();
        expect(history.text()).toContain('Autorizações excecionais e saídas — histórico');
        expect(wrapper.findAll('[data-testid="exceptions-history-entry"]')).toHaveLength(2);
        expect(wrapper.findAll('[data-testid="exceptions-history-reason"]')).toHaveLength(1);
        expect(wrapper.get('[data-testid="exceptions-history-reason"]').text()).toContain('Prova antes da saída.');
    });

    it('keeps the section, and the history, when no former student remains', () => {
        const wrapper = mountWithFormer({
            canGrantEnrollmentExceptions: true,
            enrollment_exception_history: [
                { ulid: 'e1', at: '2026-12-01T10:00:00+00:00', event: 'enrollment.reactivated', label: 'Inscrição reativada', student: 'Rui Teste', by: 'Ana Martins', reason: 'Regressou.' },
            ],
        }, undefined);
        wrapper.setProps({ former_students: [] });

        return wrapper.vm.$nextTick().then(() => {
            expect(wrapper.find('[data-testid="exceptions-history"]').exists()).toBe(true);
            expect(wrapper.get('[data-testid="no-former-students"]').text()).toContain('nenhum aluno consta como tendo saído');
            // The intro about former students is not left alone above an empty list.
            expect(wrapper.text()).not.toContain('Continuam no histórico da turma');
        });
    });

    it('shows no section at all with neither former students nor history', async () => {
        const wrapper = mountWithFormer({ enrollment_exception_history: [] });
        await wrapper.setProps({ former_students: [] });

        expect(wrapper.find('[data-testid="exceptions-history"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="no-former-students"]').exists()).toBe(false);
    });

    it('prints the justification of an authorization only when the server sent it', () => {
        const withReason = mountWithFormer({}, formerStudent({ late_assessment: { authorized_at: '2026-12-01T10:00:00+00:00', reason: 'Prova antes da saída.' } }));
        const withoutReason = mountWithFormer({}, formerStudent({ late_assessment: { authorized_at: '2026-12-01T10:00:00+00:00', reason: null } }));

        expect(withReason.find('[data-testid="late-assessment-reason"]').exists()).toBe(true);
        expect(withoutReason.find('[data-testid="late-assessment-badge"]').exists()).toBe(true);
        expect(withoutReason.find('[data-testid="late-assessment-reason"]').exists()).toBe(false);
    });

    it('shows no history to whoever cannot consult it', () => {
        const wrapper = mountWithFormer({ canGrantEnrollmentExceptions: false, enrollment_exception_history: null });

        expect(wrapper.find('[data-testid="exceptions-history"]').exists()).toBe(false);
    });
});

describe('classes/Show — atalhos da turma (E11)', () => {
    const shortcuts = [
        { key: 'classifications', label: 'Classificações', href: '/classes/class-1/classifications' },
        { key: 'evaluation-sheet', label: 'Pauta', href: '/classes/class-1/pauta-avaliacao' },
    ];

    function mountWithShortcuts(extra: Record<string, unknown>) {
        const wrapper = mount(Show, { props: { ...baseProps(), ...extra } });
        wrappers.push(wrapper);

        return wrapper;
    }

    it('desenha um atalho por entrada que o servidor enviou, já com a turma escolhida', () => {
        const wrapper = mountWithShortcuts({ shortcuts });

        const nav = wrapper.find('[data-test="class-shortcuts"]');
        expect(nav.exists()).toBe(true);
        expect(nav.find('[data-test="shortcut-classifications"]').attributes('href')).toBe('/classes/class-1/classifications');
        expect(nav.find('[data-test="shortcut-evaluation-sheet"]').text()).toBe('Pauta');
        expect(nav.findAll('a')).toHaveLength(2);
    });

    it('mostra a entrada «Enquanto esteve ausente» só quando o servidor a envia (E15-5)', () => {
        const entry = mountWithShortcuts({
            othersWork: {
                label: 'Enquanto esteve ausente',
                href: '/classes/class-1/trabalho-de-outros?substituicao=01JSUB',
                from: '2027-01-11',
                to: '2027-01-20',
                current: false,
                name: 'Sílvio Substituto',
            },
        }).get('[data-test="others-work-entry"]');

        expect(entry.text()).toContain('Enquanto esteve ausente');
        expect(entry.text()).toContain('substituição de Sílvio Substituto de 11/01/2027 a 20/01/2027');
        expect(entry.get('a').attributes('href')).toBe('/classes/class-1/trabalho-de-outros?substituicao=01JSUB');

        expect(mountWithShortcuts({ othersWork: null }).find('[data-test="others-work-entry"]').exists()).toBe(false);
        expect(mountWithShortcuts({}).find('[data-test="others-work-entry"]').exists()).toBe(false);
    });

    it('separa o dia a dia da avaliação e omite o grupo vazio', () => {
        const nav = mountWithShortcuts({ shortcuts: [...shortcuts, { key: 'records', label: 'Registos', href: '/classes/class-1/records' }] });

        expect(nav.get('[data-test="shortcut-group-daily"]').findAll('a').map((link) => link.text())).toEqual(['Registos']);
        expect(nav.get('[data-test="shortcut-group-assessment"]').findAll('a').map((link) => link.text())).toEqual(['Classificações', 'Pauta']);
        expect(mountWithShortcuts({ shortcuts }).find('[data-test="shortcut-group-daily"]').exists()).toBe(false);
    });

    it('não desenha a linha quando não há atalhos', () => {
        expect(mountWithShortcuts({ shortcuts: [] }).find('[data-test="class-shortcuts"]').exists()).toBe(false);
        expect(mountWithShortcuts({}).find('[data-test="class-shortcuts"]').exists()).toBe(false);
    });

    it('mantém a nota de elegibilidade para quem não pode eliminar, sem o botão', () => {
        const props = baseProps();
        const wrapper = mount(Show, {
            props: {
                ...props,
                schoolClass: { ...props.schoolClass, archived: true, status: 'archived', retention_elapsed: true, is_eligible_for_deletion: false },
            },
        });
        wrappers.push(wrapper);

        expect(wrapper.text()).toContain('Elegível para eliminação definitiva');
        expect(wrapper.findAll('button').find((button) => button.text().includes('Eliminar definitivamente'))).toBeUndefined();
    });
});

/**
 * E13, D7 — a marca discreta de acompanhamento na lista de alunos da turma: só a
 * marca (sem conteúdo), só quando o servidor a manda.
 */
describe('classes/Show — marca «acompanhado/a»', () => {
    function mountWith(students: ReturnType<typeof student>[]) {
        const wrapper = mount(Show, { props: { ...baseProps(), students } });
        wrappers.push(wrapper);

        return wrapper;
    }

    it('marca só os alunos com acompanhamento, com a etiqueta acessível pedida', () => {
        const wrapper = mountWith([
            student({ accompanied: true }),
            student({ ulid: 'enrollment-2', id: 2, name: 'Rui Teste', class_number: 2, accompanied: false }),
        ]);
        const markers = wrapper.findAll('[data-testid="accompanied-marker"]');

        expect(markers).toHaveLength(1);
        expect(markers[0].attributes('aria-label')).toBe('Tem acompanhamento — ver na Evolução do aluno');
        expect(markers[0].attributes('title')).toBe('Tem acompanhamento — ver na Evolução do aluno');
        expect(markers[0].text()).toBe('acompanhado/a');
    });

    it('sem a área (campo ausente) a página não tem marca nenhuma', () => {
        const wrapper = mountWith([student()]);

        expect(wrapper.find('[data-testid="accompanied-marker"]').exists()).toBe(false);
    });
});

describe('classes/Show — mudar de perfil', () => {
    const profile = { name: 'Perfil Teste', version_number: 2, scale_name: 'Percentagem (0 a 100)' };
    const options = [
        { ...option(10, 'Atual · Matemática · versão 2 · Percentagem (0 a 100)'), is_current: true },
        { ...option(11, 'Rigoroso · Matemática · versão 1 · Escala 1 a 5') },
        {
            ...option(12, 'Francês · Francês · versão 1 · Escala 1 a 5'),
            group: 'same_year_other' as const,
            same_subject: false,
        },
        {
            ...option(13, 'Antigo · Matemática · versão 1 · Escala 1 a 5 · 2025/2026'),
            group: 'other_year_subject' as const,
            same_year: false,
        },
    ];

    function mountWith(overrides: Record<string, unknown> = {}, availableProfiles = options) {
        const props = baseProps();
        const wrapper = mount(Show, {
            props: {
                ...props,
                availableProfiles,
                schoolClass: { ...props.schoolClass, profile, can_apply_profile: true, ...overrides },
            },
        });

        wrappers.push(wrapper);

        return wrapper;
    }

    it('o titular vê «Mudar de perfil», com alvo de 44 px, e o seletor só abre ao clicar', async () => {
        const wrapper = mountWith();
        const button = wrapper.get('[data-testid="change-profile"] button');

        expect(button.text()).toBe('Mudar de perfil');
        expect(button.classes()).toContain('min-h-11');
        expect(wrapper.find('[data-testid="change-profile"] select').exists()).toBe(false);

        await button.trigger('click');

        expect(wrapper.find('[data-testid="change-profile"] select').exists()).toBe(true);
    });

    it('sem can_apply_profile, numa turma arquivada ou sem outra opção, não mostra o botão', () => {
        expect(mountWith({ can_apply_profile: false }).find('[data-testid="change-profile"]').exists()).toBe(false);
        expect(mountWith({ archived: true }).find('[data-testid="change-profile"]').exists()).toBe(false);
        expect(mountWith({}, [options[0]]).find('[data-testid="change-profile"]').exists()).toBe(false);
        expect(mountWith({}, []).find('[data-testid="change-profile"]').exists()).toBe(false);
    });

    it('separa as opções em grupos e desativa a atual, marcada «(atual)»', async () => {
        const wrapper = mountWith();

        await wrapper.get('[data-testid="change-profile"] button').trigger('click');

        const groups = wrapper.findAll('[data-testid="change-profile"] optgroup');

        expect(groups.map((group) => group.attributes('label'))).toEqual([
            'Este ano letivo — Matemática',
            'Este ano letivo — outras disciplinas',
            'Outros anos letivos — Matemática',
        ]);

        const current = wrapper.get('option[value="10"]');

        expect(current.text()).toContain('(atual)');
        expect(current.attributes('disabled')).toBeDefined();
        expect(wrapper.get('option[value="11"]').attributes('disabled')).toBeUndefined();
        expect(wrapper.get('option[value="11"]').text()).not.toContain('(atual)');
        expect(wrapper.get('option[value="13"]').text()).toContain('2025/2026');
    });

    it('«Mudar» submete para a rota do perfil, sem escolha prévia', async () => {
        const wrapper = mountWith();

        await wrapper.get('[data-testid="change-profile"] button').trigger('click');

        const form = mocks.forms[1];

        expect(form.assessment_profile_version_id).toBeNull();
        expect(wrapper.get('[data-testid="change-profile"] button[type="submit"]').attributes('disabled')).toBeDefined();

        form.assessment_profile_version_id = 11;
        await wrapper.get('[data-testid="change-profile"] form').trigger('submit');

        expect((form.put as ReturnType<typeof vi.fn>).mock.calls[0][0]).toBe('/classes/class-1/profile');
        expect(wrapper.text()).toContain('o passo seguinte mostra o impacto da mudança e pede um motivo antes de confirmar');
    });

    it('«Cancelar» fecha o formulário e limpa a escolha e os erros', async () => {
        const wrapper = mountWith();

        await wrapper.get('[data-testid="change-profile"] button').trigger('click');

        const cancel = wrapper.findAll('[data-testid="change-profile"] button').find((button) => button.text() === 'Cancelar');

        await cancel!.trigger('click');

        expect(wrapper.find('[data-testid="change-profile"] select').exists()).toBe(false);
        expect(wrapper.get('[data-testid="change-profile"] button').text()).toBe('Mudar de perfil');
        expect((mocks.forms[1].reset as ReturnType<typeof vi.fn>)).toHaveBeenCalled();
        expect((mocks.forms[1].clearErrors as ReturnType<typeof vi.fn>)).toHaveBeenCalled();
    });

    it('avisa, sem bloquear, quando o perfil escolhido é de outra disciplina', async () => {
        const wrapper = mountWith();

        await wrapper.get('[data-testid="change-profile"] button').trigger('click');

        const form = mocks.forms[1];

        expect(wrapper.find('[data-testid="other-subject-note"]').exists()).toBe(false);

        form.assessment_profile_version_id = 12;
        await wrapper.vm.$nextTick();

        const note = wrapper.get('[data-testid="other-subject-note"]');

        expect(note.text()).toContain('Este perfil é de outra disciplina, com outros domínios.');
        expect(note.text()).toContain('domínios de Matemática');
        // Os elementos deixam de contar para as propostas: o aviso tem ícone, não só cor.
        expect(note.find('svg').classes()).toContain('lucide-triangle-alert');
        expect(wrapper.get('[data-testid="change-profile"] button[type="submit"]').attributes('disabled')).toBeUndefined();

        form.assessment_profile_version_id = 11;
        await wrapper.vm.$nextTick();

        expect(wrapper.find('[data-testid="other-subject-note"]').exists()).toBe(false);
    });

    it('numa turma sem perfil, o seletor de «Associar» usa os mesmos grupos', () => {
        const wrapper = mountWith({ profile_name: null, profile: null }, options.map((o) => ({ ...o, is_current: false })));

        expect(wrapper.findAll('select optgroup')).toHaveLength(3);
        expect(wrapper.find('[data-testid="change-profile"]').exists()).toBe(false);
        // Há perfis do ano E da disciplina em número diferente de um: nada vem escolhido.
        expect(mocks.forms[1].assessment_profile_version_id).toBeNull();
    });
});

/**
 * UM ALUNO TEM UMA IDENTIDADE ÚNICA: a inscrição manual pergunta primeiro se já existe um parecido, e
 * a procura de «aluno existente» está em todas as turmas (não só nas de apoio).
 */
describe('classes/Show — aluno que já existe', () => {
    const candidate = {
        ulid: '01ARZ3NDEKTSV4RRFFQ69G5FAV',
        name: 'Maria João Silva',
        pseudonym: 'ALU-AB12',
        process_number: null,
        origins: [],
        accompanied: true,
        already_in_class: false,
        likeness: 'similar',
    };

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('offers «Adicionar aluno existente» to a teacher who already has students', () => {
        const wrapper = mountPage({ is_support_class: false }, { students: [student()], canReuseStudents: true });

        expect(wrapper.text()).toContain('Adicionar aluno existente');
        expect(wrapper.text()).toContain('Aluno ainda não existe no Lapispro?');
        expect(wrapper.findComponent(PossibleStudentsDialog).props('canUse')).toBe(true);
    });

    it('does not offer the empty search to a teacher with no students to reuse', () => {
        const wrapper = mountPage({ is_support_class: false }, { students: [student()], canReuseStudents: false });

        expect(wrapper.text()).not.toContain('Adicionar aluno existente');
        expect(wrapper.text()).not.toContain('Aluno ainda não existe no Lapispro?');
    });

    it('hides «Adicionar aluno existente» during a support session, which the server refuses', () => {
        mocks.page.props.impersonating = true;

        try {
            const wrapper = mountPage({ is_support_class: true }, { students: [student()], canReuseStudents: true });

            expect(wrapper.text()).not.toContain('Adicionar aluno existente');
            expect(wrapper.text()).not.toContain('Aluno ainda não existe no Lapispro?');
            // «Já existe um aluno parecido»: sem «Usar este aluno»; «criar novo» fica.
            expect(wrapper.findComponent(PossibleStudentsDialog).props('canUse')).toBe(false);
        } finally {
            mocks.page.props.impersonating = false;
        }
    });

    it('keeps the search in a support class, which lives on it', () => {
        const wrapper = mountPage({ is_support_class: true }, { canReuseStudents: false });

        expect(wrapper.text()).toContain('Adicionar aluno existente');
    });

    it('creates the student straight away when no similar one exists', async () => {
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: true, json: async () => ({ data: [] }) }));
        const wrapper = mountPage({}, { students: [student()] });

        enrollmentForm().name = 'Rita Nova';
        await wrapper.find('form[class*="sm:grid-cols"]').trigger('submit');
        await flushPromises();

        expect(enrollmentForm().post).toHaveBeenCalledWith('/classes/class-1/students', expect.anything());
    });

    it('asks first when a similar student exists, and does not create until the teacher decides', async () => {
        const fetchMock = vi.fn().mockResolvedValue({ ok: true, json: async () => ({ data: [candidate] }) });
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mountPage({}, { students: [student()] });

        enrollmentForm().name = 'Maria Silva';
        await wrapper.find('form[class*="sm:grid-cols"]').trigger('submit');
        await flushPromises();

        // O nome vai no corpo do POST, nunca no endereço.
        expect(fetchMock.mock.calls[0][0]).toBe('/classes/class-1/possible-students');
        expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({ name: 'Maria Silva' });
        expect(enrollmentForm().post).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain('Já existe um aluno parecido');
    });
});

/**
 * Turma nova: a inscrição de alunos vem primeiro, com duas portas, e o resto da
 * página espera por eles.
 */
describe('classes/Show — turma ainda sem alunos', () => {
    it('opens the students section with the two doors and nothing else in front', () => {
        const wrapper = mountPage({ status: 'preparation' });
        const empty = wrapper.get('[data-test="roster-empty"]');

        expect(empty.text()).toContain('Esta turma ainda não tem alunos.');
        expect(empty.get('[data-test="roster-import"]').text()).toContain('Importar lista');
        expect(empty.get('[data-test="roster-add-one"]').text()).toContain('Adicionar um a um');
        // Nem o formulário nem a pesquisa de existentes antes de escolher.
        expect(wrapper.find('form[class*="sm:grid-cols"]').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('Adicionar aluno existente');
        // Nem «Concluir», nem «Importar lista» repetido no cabeçalho da secção.
        expect(wrapper.findAll('a').filter((a) => a.text() === 'Concluir')).toHaveLength(0);
        expect(wrapper.findAll('button').filter((b) => b.text().includes('Importar lista'))).toHaveLength(1);
    });

    it('«Adicionar um a um» unfolds the existing enrolment form', async () => {
        const wrapper = mountPage();

        await wrapper.get('[data-test="roster-add-one"]').trigger('click');

        expect(wrapper.find('[data-test="roster-empty"]').exists()).toBe(false);
        expect(wrapper.find('form[class*="sm:grid-cols"]').exists()).toBe(true);
    });

    it('depois de «Adicionar um a um», a importação continua à mão e os modelos do Inovar não ficam soltos', async () => {
        const wrapper = mountPage();

        await wrapper.get('[data-test="roster-add-one"]').trigger('click');

        expect(wrapper.findAll('button').filter((b) => b.text().includes('Importar lista'))).toHaveLength(1);
        expect(wrapper.text()).not.toContain('EB058e');
    });

    it('«Importar lista» opens the existing import dialog', async () => {
        const wrapper = mountPage();

        await wrapper.get('[data-test="roster-import"]').trigger('click');
        await wrapper.vm.$nextTick();

        expect(document.body.textContent).toContain('Importar lista de turma');
    });

    it('puts the enrolment in front of the schedule and the groups only while the class is empty', () => {
        const slots = [{ ulid: 's1', day_of_week: 1, starts_at: '08:30', ends_at: '10:00', class_group_label: null }];
        const extra = { recurringLessonSlots: slots, classGroups: [] };

        // A ordem é a da própria estrutura, não só a do olho: é a que o teclado e o leitor de ecrã seguem.
        const studentsFirst = (wrapper: ReturnType<typeof mountPage>): boolean => {
            const html = wrapper.get('[data-test="class-setup-blocks"]').html();

            return html.indexOf('add-students-section') < html.indexOf('id="horario"');
        };

        expect(studentsFirst(mountPage({}, extra))).toBe(true);
        expect(studentsFirst(mountPage({}, { ...extra, students: [student()] }))).toBe(false);
    });

    it('keeps the enrolment where it is after the first student, until the page is opened again', async () => {
        const slots = [{ ulid: 's1', day_of_week: 1, starts_at: '08:30', ends_at: '10:00', class_group_label: null }];
        const wrapper = mountPage({}, { recurringLessonSlots: slots, classGroups: [] });

        await wrapper.setProps({ students: [student()] } as never);

        const html = wrapper.get('[data-test="class-setup-blocks"]').html();
        expect(html.indexOf('add-students-section')).toBeLessThan(html.indexOf('id="horario"'));
    });

    it('«Ativar turma» is no longer the highlighted action', () => {
        const wrapper = mountPage({ status: 'preparation' });
        const activate = wrapper.findAll('button').find((button) => button.text() === 'Ativar turma');

        expect(activate?.attributes('data-variant')).toBe('outline');
    });
});

describe('classes/Show — associação segura do perfil', () => {
    const eighth = {
        version_id: 11,
        label: 'Matemática 8.º',
        group: 'same_year_subject' as const,
        same_year: true,
        same_subject: true,
        is_current: false,
        grade_levels_label: '8.º',
        grade_level_mismatch: true,
    };

    function mountProfile(schoolClass: Record<string, unknown> = {}) {
        mocks.forms.length = 0;
        const base = baseProps();
        const wrapper = mount(Show, {
            props: {
                ...base,
                schoolClass: { ...base.schoolClass, profile_name: null, can_apply_profile: true, ...schoolClass },
                availableProfiles: [eighth],
            },
        });
        wrappers.push(wrapper);
        // O formulário do perfil é o que tem a versão escolhida.
        const form = mocks.forms.find((candidate) => 'assessment_profile_version_id' in candidate)!;
        let payload: Record<string, unknown> = {};
        form.transform = vi.fn((callback: (data: Record<string, unknown>) => Record<string, unknown>) => {
            payload = callback({ assessment_profile_version_id: form.assessment_profile_version_id });

            return form;
        });

        return { wrapper, form, sent: () => payload };
    }

    it('avisa do ano de escolaridade antes de confirmar e envia a escolha explícita e o esperado', async () => {
        const { wrapper, sent } = mountProfile();

        // O único perfil da disciplina vem escolhido: o aviso está à vista antes de «Associar».
        expect(wrapper.get('[data-testid="grade-level-note"]').text()).toContain('8.º');
        const submit = wrapper.findAll('button').find((button) => button.text() === 'Associar na mesma')!;
        await submit.element.closest('form')!.dispatchEvent(new Event('submit'));

        expect(sent()).toMatchObject({ expected_profile_version: null, grade_level_confirmed: true });
    });

    it('envia o perfil que a ficha mostra como esperado', async () => {
        const { wrapper, form, sent } = mountProfile({ profile_name: 'Matemática A', profile_version_ulid: 'ver-a' });

        await wrapper.get('[data-testid="change-profile"] button').trigger('click');
        form.assessment_profile_version_id = 11;
        await wrapper.get('[data-testid="change-profile"] form').trigger('submit');

        expect(sent()).toMatchObject({ expected_profile_version: 'ver-a' });
    });

    it('mostra a recusa mesmo quando a página já recarregou com o outro perfil', async () => {
        const { wrapper, form } = mountProfile({ profile_name: 'Outro', profile_version_ulid: 'ver-b' });

        form.errors.expected_profile_version = 'Entretanto, esta turma passou a usar o perfil «Outro». Nada foi alterado.';
        await wrapper.vm.$nextTick();

        expect(wrapper.get('[data-testid="profile-refusal"]').text()).toContain('Nada foi alterado');
    });
});
