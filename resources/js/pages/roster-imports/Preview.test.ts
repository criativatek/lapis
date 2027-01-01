import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Preview from './Preview.vue';

type MockForm = Record<string, unknown> & { errors: Record<string, string> };

const mocks = vi.hoisted(() => ({
    forms: [] as MockForm[],
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    // «Escolher outro ficheiro» é um <Link method="delete">. O duplo põe o
    // destino e o método em atributos `data-*` para que um teste possa
    // afirmar PARA ONDE vai e COM QUE MÉTODO — que é a diferença entre uma
    // saída e uma confirmação.
    Link: defineComponent({
        props: {
            href: { type: String, default: '' },
            method: { type: String, default: 'get' },
        },
        setup: (props, { slots }) => () =>
            h(
                'a',
                { 'data-href': props.href, 'data-method': props.method },
                slots.default?.(),
            ),
    }),
    router: {
        post: vi.fn(),
    },
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            post: vi.fn(),
        }) as MockForm;

        mocks.forms.push(form);

        return form;
    },
}));

const wrappers: VueWrapper[] = [];

function mountPage() {
    const wrapper = mount(Preview, {
        props: {
            schoolClassUlid: 'class-1',
            token: 'token-1',
            rows: [],
            photos: [],
        },
    });

    wrappers.push(wrapper);

    return wrapper;
}

/** `Preview.vue` creates exactly one `useForm` — the `{ rows }` confirmation form. */
function confirmForm(): MockForm {
    return mocks.forms[0];
}

afterEach(() => {
    mocks.forms.length = 0;
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

/**
 * `confirm()` (`RosterImportController::confirm`, reached from `submit()`
 * here) can reactivate an existing enrolment via
 * `StudentEnrollmentService::fillFromRoster()`, which is blocked over the
 * organization's `active_students` quota the same way a brand-new enrolment
 * is — `ValidationException::withMessages(['limit' => ...])`, surfaced by
 * Inertia as `form.errors.limit`. Before this fix, nothing on this page read
 * that key: the existing `photosError` `InputError` is for a wholly
 * different, unrelated form (`photos`, a plain ref — see the "Adicionar
 * fotos" section).
 */
describe('roster-imports/Preview — reactivation quota (limit) error', () => {
    it('shows nothing about a quota when there is no limit error', () => {
        const wrapper = mountPage();

        expect(wrapper.text()).not.toContain('Atingiu o limite');
    });

    it('renders the backend quota message once form.errors.limit is set', async () => {
        const wrapper = mountPage();

        confirmForm().errors.limit =
            'Atingiu o limite de 300 alunos ativos do seu plano. Os dados existentes são mantidos — para inscrever outro, arquive primeiro uma turma que já não leciona ou mude de plano.';
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).toContain(
            'Atingiu o limite de 300 alunos ativos do seu plano. Os dados existentes são mantidos — para inscrever outro, arquive primeiro uma turma que já não leciona ou mude de plano.',
        );
    });
});

/**
 * A SAÍDA DA PRÉ-VISUALIZAÇÃO.
 *
 * Este ecrã só sabia confirmar: quem trouxesse o ficheiro errado saía pelo
 * botão «anterior» do browser, porque nada nesta página o levava de volta. A
 * pré-visualização do horário já tinha «Escolher outro ficheiro»; esta passa a
 * ter o mesmo, e a apagar mesmo o que ficou por confirmar.
 */
describe('roster-imports/Preview — a saída dentro da aplicação', () => {
    it('offers a way out that is not the browser back button', () => {
        const wrapper = mountPage();

        expect(wrapper.text()).toContain('Escolher outro ficheiro');
    });

    it('points that way out at this import, as a delete', () => {
        const exit = mountPage()
            .findAll('a')
            .find((link) => link.text().includes('Escolher outro ficheiro'));

        expect(exit).toBeDefined();
        // Sem o token não se saberia o que apagar; sem o DELETE seria uma
        // navegação que deixava as fotografias no disco. E `flow` diz a que
        // passo voltar: importar a lista e corrigir fotos são dois pontos de
        // partida, e desistir de um não pode cair no diálogo do outro.
        expect(exit!.attributes('data-href')).toBe(
            '/classes/class-1/roster-imports/token-1?flow=roster',
        );
        expect(exit!.attributes('data-method')).toBe('delete');
    });

    it('never confirms the import on the way out', () => {
        const wrapper = mountPage();

        wrapper
            .findAll('a')
            .find((link) => link.text().includes('Escolher outro ficheiro'))!
            .trigger('click');

        // Sair não é confirmar: o POST de confirmação não é feito.
        expect(confirmForm().post).not.toHaveBeenCalled();
    });

    it('leaves the confirmation button working', () => {
        const wrapper = mountPage();

        const confirm = wrapper
            .findAll('button')
            .find((button) => button.text().includes('Confirmar importação'));

        expect(confirm).toBeDefined();

        confirm!.trigger('click');

        expect(confirmForm().post).toHaveBeenCalledWith(
            '/classes/class-1/roster-imports/token-1/confirm',
            { onSuccess: expect.any(Function) },
        );
    });
});

/**
 * N7 (revisão crítica de 25/12/2026): a revisão vive num endereço GET e o servidor repõe a
 * pré-visualização; o que o professor já corrigiu fica no `sessionStorage` deste separador e
 * volta depois de um F5 — só sobre a mesma pré-visualização.
 */
describe('roster-imports/Preview — as correções sobrevivem a um F5', () => {
    function row(name: string): Record<string, unknown> {
        return {
            name,
            class_number: 1,
            birth_date: null,
            situation_code: null,
            situation_recognized: true,
            situation_label: null,
            current_state: null,
            state_changes: false,
            process_number: '1234',
            note: null,
            photo_index: null,
            photo_extension: null,
            duplicate_in_file: false,
            duplicate_target: false,
            already_enrolled: false,
            enrollment_id: null,
            matched_by: null,
            ambiguous: false,
            candidates: [],
            possible_students: [],
            student_ulid: null,
            current_name: null,
            name_changes: false,
            has_photo_today: false,
            action: 'enrol',
            include: true,
        };
    }

    function mountWith(rows: Record<string, unknown>[], token = 'token-1') {
        const wrapper = mount(Preview, {
            props: { schoolClassUlid: 'class-1', token, rows: rows as never, photos: [] },
        });

        wrappers.push(wrapper);

        return wrapper;
    }

    function rowsOf(form: MockForm): Array<{ name: string }> {
        return form.rows as Array<{ name: string }>;
    }

    afterEach(() => {
        sessionStorage.clear();
    });

    it('um nome corrigido volta depois de recarregar a mesma revisão', async () => {
        const first = mountWith([row('Ana Mrtins')]);

        rowsOf(mocks.forms[0])[0].name = 'Ana Martins';
        await first.vm.$nextTick();
        first.unmount();
        wrappers.splice(wrappers.indexOf(first), 1);

        mountWith([row('Ana Mrtins')]);
        await wrappers[0].vm.$nextTick();

        expect(rowsOf(mocks.forms[1])[0].name).toBe('Ana Martins');
    });

    it('uma pré-visualização diferente (outro ficheiro, fotografias juntas) não é apagada por um rascunho antigo', async () => {
        const first = mountWith([row('Ana Mrtins')]);

        rowsOf(mocks.forms[0])[0].name = 'Ana Martins';
        await first.vm.$nextTick();
        first.unmount();
        wrappers.splice(wrappers.indexOf(first), 1);

        mountWith([row('Bruno Costa')]);
        await wrappers[0].vm.$nextTick();

        expect(rowsOf(mocks.forms[1])[0].name).toBe('Bruno Costa');
    });

    it('confirmar com sucesso apaga o rascunho do separador', async () => {
        const wrapper = mountWith([row('Ana Mrtins')]);

        rowsOf(mocks.forms[0])[0].name = 'Ana Martins';
        await wrapper.vm.$nextTick();
        expect(sessionStorage.getItem('lapis:roster-import:token-1')).not.toBeNull();

        const options = (mocks.forms[0].post as ReturnType<typeof vi.fn>).mock.calls[0]?.[1] as { onSuccess: () => void } | undefined;

        expect(options).toBeUndefined();
        wrapper.findAll('button').find((button) => button.text().includes('Confirmar importação'))!.trigger('click');
        ((mocks.forms[0].post as ReturnType<typeof vi.fn>).mock.calls[0][1] as { onSuccess: () => void }).onSuccess();

        expect(sessionStorage.getItem('lapis:roster-import:token-1')).toBeNull();
    });
});

/**
 * UM ALUNO TEM UMA IDENTIDADE ÚNICA: uma linha que criaria um aluno novo e tem
 * candidatos mostra a escolha «usar aluno existente» / «criar novo». O servidor
 * só deixa escolhido o que é certo; o resto fica em «criar novo», com o aviso.
 */
describe('roster-imports/Preview — aluno parecido que já existe', () => {
    const candidate = {
        ulid: '01ARZ3NDEKTSV4RRFFQ69G5FAV',
        name: 'Tiago Neves',
        pseudonym: 'ALU-AB12',
        process_number: null,
        origins: [],
        accompanied: true,
        already_in_class: false,
        likeness: 'same' as const,
    };

    function previewRow(overrides: Record<string, unknown>) {
        return {
            name: 'Tiago Neves',
            class_number: 1,
            birth_date: null,
            situation_code: 'M',
            situation_recognized: true,
            situation_label: 'Matriculado',
            current_state: null,
            state_changes: false,
            process_number: null,
            note: null,
            photo_index: null,
            photo_extension: null,
            duplicate_in_file: false,
            duplicate_target: false,
            already_enrolled: false,
            enrollment_id: null,
            matched_by: null,
            ambiguous: false,
            candidates: [],
            possible_students: [candidate],
            student_ulid: null,
            current_name: null,
            name_changes: false,
            has_photo_today: false,
            action: 'enrol',
            include: true,
            ...overrides,
        };
    }

    function mountRows(rows: unknown[]) {
        const wrapper = mount(Preview, {
            props: { schoolClassUlid: 'class-1', token: 'token-1', rows: rows as never, photos: [] },
        });
        wrappers.push(wrapper);

        return wrapper;
    }

    /**
     * Validação do professor (25/12, ensaiado no browser): «sem foto» a 9 px, a
     * caixa «Incluir» com 13 px de alvo e sem nome acessível, «escolher» com
     * 16 px de altura, «Nº» em vez de «N.º» e a data de nascimento em ISO.
     */
    it('lê-se e toca-se: sem foto por ícone, alvos maiores, N.º e data portuguesa', () => {
        const wrapper = mountRows([previewRow({ birth_date: '2014-02-11', possible_students: [] })]);

        const noPhoto = wrapper.get('[data-test="roster-row-no-photo"]');
        expect(noPhoto.classes().some((name) => /^text-\[\d+px\]$/.test(name))).toBe(false);
        expect(noPhoto.find('svg').exists()).toBe(true);
        expect(noPhoto.text()).toBe('Sem foto');

        const include = wrapper.get('[data-test="roster-row-include-target"]');
        expect(include.classes()).toContain('p-3');
        expect(include.get('input[type="checkbox"]').attributes('aria-label')).toBe('Incluir Tiago Neves (n.º 1)');

        const pick = wrapper.findAll('button').find((button) => button.text() === 'escolher');
        expect(pick?.classes()).toContain('min-h-6');

        const headers = wrapper.findAll('th').map((th) => th.text());
        expect(headers).toContain('N.º');
        expect(headers).not.toContain('Nº');

        // Numa reimportação os avisos largos espremiam o nome até três letras, e
        // um mínimo só no nome empurrava os avisos para fora do ecrã: o nome tem
        // largura mínima e os selos dos avisos quebram linha. (O jsdom não mede;
        // a largura foi medida no browser a 1366 e 390 px.)
        expect(wrapper.get('[data-test="roster-row-name"]').classes()).toContain('min-w-52');
        expect(wrapper.get('[data-test="roster-row-warnings"]').classes()).toEqual(
            expect.arrayContaining(['[&_[data-slot=badge]]:shrink', '[&_[data-slot=badge]]:whitespace-normal']),
        );

        expect(wrapper.text()).toContain('11/02/2014');
        expect(wrapper.text()).not.toContain('2014-02-11');
    });

    it('dá nomes acessíveis diferentes a dois homónimos em «Incluir»', () => {
        const wrapper = mountRows([
            previewRow({ class_number: 3, possible_students: [] }),
            previewRow({ class_number: 7, possible_students: [] }),
        ]);

        const labels = wrapper.findAll('[data-test="roster-row-include-target"] input').map((input) => input.attributes('aria-label'));
        expect(labels).toEqual(['Incluir Tiago Neves (n.º 3)', 'Incluir Tiago Neves (n.º 7)']);
    });

    it('offers the choice and warns while «criar novo» is selected', () => {
        const wrapper = mountRows([previewRow({})]);

        expect(wrapper.find('[data-test="possible-students"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('já existe um aluno parecido');
        expect(wrapper.text()).toContain('Vai criar um aluno novo');
        expect(wrapper.text()).toContain('É outro aluno: criar novo');
    });

    it('shows the existing student as chosen, without the warning, when the server preselected it', () => {
        const wrapper = mountRows([previewRow({ student_ulid: candidate.ulid })]);

        expect(wrapper.text()).not.toContain('Vai criar um aluno novo');
        expect((wrapper.find('select').element as HTMLSelectElement).value).toBe(candidate.ulid);
        expect(wrapper.text()).toContain('Alunos que já existem');
    });

    it('puts the chosen student in the form the confirmation posts, and «criar novo» takes it out', async () => {
        const wrapper = mountRows([previewRow({})]);

        await wrapper.find('select').setValue(candidate.ulid);
        expect((confirmForm().rows as { student_ulid: string | null }[])[0].student_ulid).toBe(candidate.ulid);

        await wrapper.find('select').setValue('');
        expect((confirmForm().rows as { student_ulid: string | null }[])[0].student_ulid).toBeNull();
    });

    it('does not offer a candidate who is already in this class', () => {
        const wrapper = mountRows([previewRow({ possible_students: [{ ...candidate, already_in_class: true }] })]);

        expect(wrapper.find('option[disabled]').exists()).toBe(true);
        expect(wrapper.text()).toContain('já nesta turma');
    });

    it('shows nothing for a row that updates a student already on the roll', () => {
        const wrapper = mountRows([previewRow({ enrollment_id: 5, already_enrolled: true, action: 'update', possible_students: [] })]);

        expect(wrapper.find('[data-test="possible-students"]').exists()).toBe(false);
    });
});

/**
 * DUAS OU MAIS FICHAS PARECIDAS: não se cria uma nova por omissão. Escolhe-se uma das existentes
 * ou diz-se, explicitamente, que é um aluno diferente; sem isso, não se confirma.
 */
describe('roster-imports/Preview — várias fichas parecidas', () => {
    const base = {
        pseudonym: 'ALU-AB12',
        process_number: null,
        origins: [],
        accompanied: false,
        already_in_class: false,
        likeness: 'same' as const,
    };
    const first = { ...base, ulid: '01ARZ3NDEKTSV4RRFFQ69G5FA1', name: 'Rita Matos' };
    const second = { ...base, ulid: '01ARZ3NDEKTSV4RRFFQ69G5FA2', name: 'Rita Matos', pseudonym: 'ALU-CD34' };

    function row(overrides: Record<string, unknown> = {}) {
        return {
            name: 'Rita Matos',
            class_number: 1,
            birth_date: null,
            situation_code: 'M',
            situation_recognized: true,
            situation_label: 'Matriculado',
            current_state: null,
            state_changes: false,
            process_number: null,
            note: null,
            photo_index: null,
            photo_extension: null,
            duplicate_in_file: false,
            duplicate_target: false,
            already_enrolled: false,
            enrollment_id: null,
            matched_by: null,
            ambiguous: false,
            candidates: [],
            possible_students: [first, second],
            student_ulid: null,
            new_student: false,
            current_name: null,
            name_changes: false,
            has_photo_today: false,
            action: 'enrol',
            include: true,
            ...overrides,
        };
    }

    function mountRows(rows: unknown[]) {
        const wrapper = mount(Preview, {
            props: { schoolClassUlid: 'class-1', token: 'token-1', rows: rows as never, photos: [] },
        });
        wrappers.push(wrapper);

        return wrapper;
    }

    function confirmButton(wrapper: VueWrapper) {
        return wrapper.findAll('button').find((button) => button.text().includes('Confirmar importação'))!;
    }

    it('offers no «criar novo» by default, asks for a choice and blocks the confirmation', () => {
        const wrapper = mountRows([row()]);

        expect(wrapper.find('[data-test="choice-required"]').exists()).toBe(true);
        expect(wrapper.text()).toContain('Escolher uma ficha existente');
        expect(wrapper.text()).toContain('É um aluno diferente (criar novo)');
        expect(wrapper.text()).not.toContain('Vai criar um aluno novo');
        expect((wrapper.find('select').element as HTMLSelectElement).value).toBe('');
        expect(confirmButton(wrapper).attributes('disabled')).toBeDefined();
        expect(wrapper.find('[data-test="unresolved-choices"]').exists()).toBe(true);
    });

    it('lets the teacher choose an existing record, which unblocks the confirmation', async () => {
        const wrapper = mountRows([row()]);

        await wrapper.find('select').setValue(second.ulid);

        const rows = confirmForm().rows as { student_ulid: string | null; new_student: boolean }[];
        expect(rows[0].student_ulid).toBe(second.ulid);
        expect(rows[0].new_student).toBe(false);
        expect(wrapper.find('[data-test="choice-required"]').exists()).toBe(false);
        expect(confirmButton(wrapper).attributes('disabled')).toBeUndefined();
    });

    it('treats «É um aluno diferente» as an explicit answer that goes to the server', async () => {
        const wrapper = mountRows([row()]);

        await wrapper.find('select').setValue('new');

        const rows = confirmForm().rows as { student_ulid: string | null; new_student: boolean }[];
        expect(rows[0].student_ulid).toBeNull();
        expect(rows[0].new_student).toBe(true);
        expect(confirmButton(wrapper).attributes('disabled')).toBeUndefined();
    });

    it('does not block on an excluded row, nor on a single candidate', () => {
        const excluded = mountRows([row({ include: false })]);
        expect(confirmButton(excluded).attributes('disabled')).toBeUndefined();

        const single = mountRows([row({ possible_students: [first] })]);
        expect(single.find('[data-test="choice-required"]').exists()).toBe(false);
        expect(confirmButton(single).attributes('disabled')).toBeUndefined();
        expect(single.text()).toContain('É outro aluno: criar novo');
    });
});
