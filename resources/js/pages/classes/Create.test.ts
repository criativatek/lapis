import { mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Create from './Create.vue';

type MockForm = Record<string, unknown> & { errors: Record<string, string> };

const mocks = vi.hoisted(() => ({
    forms: [] as MockForm[],
    pageProps: { workContext: { academicYear: null as string | null } },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup: (props, { slots }) => () => h('a', { href: props.href }, slots.default?.()),
    }),
    usePage: () => ({ props: mocks.pageProps }),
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

type PageProps = {
    academicYears: { id: number; label: string }[];
    subjects: { id: number; label: string }[];
    profiles: { version_id: number; label: string; subject_id: number; academic_year_id?: number; academic_year?: string | null }[];
    canCreateAcademicYear: boolean;
    canCreateSubject: boolean;
    hasClosedYears: boolean;
};

function mountPage(overrides: Partial<PageProps> = {}) {
    const wrapper = mount(Create, {
        props: {
            academicYears: [],
            subjects: [],
            profiles: [],
            canCreateAcademicYear: true,
            canCreateSubject: true,
            ...overrides,
        },
    });

    wrappers.push(wrapper);

    return wrapper;
}

/** `Create.vue` creates exactly one form, for the class itself. */
function classForm(): MockForm {
    return mocks.forms[0];
}

afterEach(() => {
    mocks.pageProps.workContext.academicYear = null;
    mocks.forms.length = 0;
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

/**
 * The backend blocks a class creation over the organization's `active_classes`
 * quota via `ValidationException::withMessages(['limit' => ...])`
 * (`App\Support\Limits\Limits::assertCanIncreaseFor`), which Inertia surfaces
 * as `form.errors.limit`. Before this fix nothing in this page read that key,
 * so a teacher at the limit saw the form simply do nothing.
 */
describe('classes/Create — quota (limit) error', () => {
    it('shows nothing about a quota when there is no limit error', () => {
        const wrapper = mountPage();

        expect(wrapper.text()).not.toContain('Atingiu o limite');
    });

    it('renders the backend quota message once form.errors.limit is set', async () => {
        const wrapper = mountPage();

        classForm().errors.limit =
            'Atingiu o limite de 8 turmas ativas do seu plano. Os dados existentes são mantidos — para criar outra, arquive primeiro uma turma ou mude de plano.';
        await wrapper.vm.$nextTick();

        expect(wrapper.text()).toContain(
            'Atingiu o limite de 8 turmas ativas do seu plano. Os dados existentes são mantidos — para criar outra, arquive primeiro uma turma ou mude de plano.',
        );
    });
});

/**
 * A class belongs to an academic year and a subject. A brand-new account has
 * neither, so the two required selects used to open with nothing to choose and
 * no way out. The page now says what is missing and who can fix it.
 */
describe('classes/Create — missing year or subject', () => {
    const filled = {
        academicYears: [{ id: 1, label: '2026/2027' }],
        subjects: [{ id: 1, label: 'Matemática' }],
    };

    function submitButton(wrapper: VueWrapper) {
        return wrapper.find('button[type="submit"]');
    }

    it('explains what is missing and links to where the owner creates it', () => {
        const wrapper = mountPage();
        const notice = wrapper.get('[data-testid="missing-prerequisites"]');

        expect(notice.text()).toContain('Uma turma pertence sempre a um ano letivo e a uma disciplina.');
        expect(notice.find('a[href="/academic-years/create"]').exists()).toBe(true);
        expect(notice.find('a[href="/subjects"]').exists()).toBe(true);
        expect(submitButton(wrapper).attributes('disabled')).toBeDefined();
    });

    it('asks a member who cannot manage them to contact the organization owner, without links', () => {
        const wrapper = mountPage({ canCreateAcademicYear: false, canCreateSubject: false });
        const notice = wrapper.get('[data-testid="missing-prerequisites"]');

        expect(notice.find('a').exists()).toBe(false);
        expect(notice.text()).toContain('Peça ao responsável da organização que o crie.');
        expect(notice.text()).toContain('Peça ao responsável da organização que a adicione.');
        expect(submitButton(wrapper).attributes('disabled')).toBeDefined();
    });

    it('only mentions what is actually missing and keeps the button disabled', () => {
        const wrapper = mountPage({ academicYears: filled.academicYears });
        const notice = wrapper.get('[data-testid="missing-prerequisites"]');

        expect(notice.find('a[href="/academic-years/create"]').exists()).toBe(false);
        expect(notice.find('a[href="/subjects"]').exists()).toBe(true);
        expect(submitButton(wrapper).attributes('disabled')).toBeDefined();
    });

    it('shows no notice and enables the button when both lists are filled', () => {
        const wrapper = mountPage(filled);

        expect(wrapper.find('[data-testid="missing-prerequisites"]').exists()).toBe(false);
        expect(submitButton(wrapper).attributes('disabled')).toBeUndefined();
    });

    it('limits the grade level to 16 characters and marks it optional', () => {
        const wrapper = mountPage(filled);

        expect(wrapper.get('#grade_level').attributes('maxlength')).toBe('16');
        expect(wrapper.text()).toContain('Opcional.');
    });
});

describe('classes/Create — Cancelar (E11)', () => {
    it('oferece «Cancelar», que volta à lista de turmas', () => {
        const wrapper = mountPage();

        expect(wrapper.find('[data-test="cancel"]').attributes('href')).toBe('/classes');
        expect(wrapper.find('[data-test="cancel"]').text()).toBe('Cancelar');
    });
});

/**
 * E12: valores iniciais. Nunca uma obrigação — só poupam cliques quando a
 * resposta é óbvia: o ano do contexto e a única opção que existe.
 */
describe('classes/Create — valores iniciais', () => {
    const years = [
        { id: 2, label: '2026/2027' },
        { id: 1, label: '2025/2026' },
    ];
    const subjects = [
        { id: 1, label: 'Matemática' },
        { id: 2, label: 'Português' },
    ];

    it('pre-selects the academic year of the work context', () => {
        mocks.pageProps.workContext.academicYear = '2025/2026';
        mountPage({ academicYears: years, subjects });

        expect(classForm().academic_year_id).toBe(1);
        expect(classForm().subject_id).toBeNull();
    });

    it('leaves the year empty when the context year is unknown and there are several', () => {
        mountPage({ academicYears: years, subjects });

        expect(classForm().academic_year_id).toBeNull();
    });

    it('pre-selects the only year and the only subject', () => {
        mountPage({ academicYears: [years[0]], subjects: [subjects[0]] });

        expect(classForm().academic_year_id).toBe(2);
        expect(classForm().subject_id).toBe(1);
    });

    it('pre-selects the only profile that fits subject and year, and a change of subject drops it', async () => {
        const wrapper = mountPage({
            academicYears: [years[0]],
            subjects,
            profiles: [
                { version_id: 10, label: 'Perfil A', subject_id: 1, academic_year_id: 2, academic_year: '2026/2027' },
                { version_id: 20, label: 'Perfil B', subject_id: 2, academic_year_id: 2, academic_year: '2026/2027' },
                { version_id: 21, label: 'Perfil C', subject_id: 2, academic_year_id: 2, academic_year: '2026/2027' },
            ],
        });

        // Dois assuntos, nenhum escolhido: nada de perfil.
        expect(classForm().assessment_profile_version_id).toBeNull();

        classForm().subject_id = 1;
        await wrapper.vm.$nextTick();
        expect(classForm().assessment_profile_version_id).toBe(10);

        // Duas opções na disciplina nova: o perfil da anterior sai e nada é escolhido.
        classForm().subject_id = 2;
        await wrapper.vm.$nextTick();
        expect(classForm().assessment_profile_version_id).toBeNull();
    });

    it('lists the chosen year first and names the year of the others', () => {
        mocks.pageProps.workContext.academicYear = '2026/2027';
        const wrapper = mountPage({
            academicYears: years,
            subjects: [subjects[0]],
            profiles: [
                { version_id: 11, label: 'Antigo', subject_id: 1, academic_year_id: 1, academic_year: '2025/2026' },
                { version_id: 12, label: 'Atual', subject_id: 1, academic_year_id: 2, academic_year: '2026/2027' },
            ],
        });

        const options = wrapper.findAll('#assessment_profile_version_id option').map((option) => option.text());

        expect(options).toEqual(['Sem perfil por agora', 'Atual', 'Antigo · 2025/2026']);
        // O único do ano escolhido vem pré-selecionado.
        expect(classForm().assessment_profile_version_id).toBe(12);
    });

    it('changing the year drops a profile of another year and re-applies the single-profile rule', async () => {
        mocks.pageProps.workContext.academicYear = '2026/2027';
        const wrapper = mountPage({
            academicYears: years,
            subjects: [subjects[0]],
            profiles: [
                { version_id: 11, label: 'Antigo', subject_id: 1, academic_year_id: 1, academic_year: '2025/2026' },
                { version_id: 12, label: 'Atual', subject_id: 1, academic_year_id: 2, academic_year: '2026/2027' },
            ],
        });

        expect(classForm().assessment_profile_version_id).toBe(12);

        // Passa ao ano antigo: o perfil do ano novo sai e o único do ano antigo entra.
        classForm().academic_year_id = 1;
        await wrapper.vm.$nextTick();
        expect(classForm().assessment_profile_version_id).toBe(11);

        // Um ano sem perfis: nada fica escolhido.
        mocks.forms.length = 0;
        mocks.pageProps.workContext.academicYear = null;
        const other = mountPage({
            academicYears: [...years, { id: 3, label: '2027/2028' }],
            subjects: [subjects[0]],
            profiles: [{ version_id: 12, label: 'Atual', subject_id: 1, academic_year_id: 2, academic_year: '2026/2027' }],
        });
        expect(classForm().assessment_profile_version_id).toBeNull();
        classForm().academic_year_id = 2;
        await other.vm.$nextTick();
        expect(classForm().assessment_profile_version_id).toBe(12);
        classForm().academic_year_id = 3;
        await other.vm.$nextTick();
        expect(classForm().assessment_profile_version_id).toBeNull();

        // E, depois, o utilizador pode escolher um de outro ano à mão.
        classForm().assessment_profile_version_id = 12;
        await other.vm.$nextTick();
        expect(classForm().assessment_profile_version_id).toBe(12);
    });

    it('shows the contextual help it is given', () => {
        const wrapper = mountPage({ academicYears: [years[0]], subjects: [subjects[0]] });
        expect(wrapper.text()).not.toContain('Precisa de ajuda?');

        const withHelp = mount(Create, {
            props: { academicYears: [], subjects: [], profiles: [], canCreateAcademicYear: true, canCreateSubject: true, helpArticles: [{ id: 'classes.create', title: 'Criar uma turma', summary: 'x' }] },
        });
        wrappers.push(withHelp);

        expect(withHelp.text()).toContain('Criar uma turma');
    });
});

describe('classes/Create — só existem anos fechados', () => {
    it('distingue «todos encerrados» de «nenhum ano», e oferece criar um ano novo', () => {
        const wrapper = mountPage({ hasClosedYears: true, subjects: [{ id: 1, label: 'Matemática' }] });

        expect(wrapper.get('[data-testid="only-closed-years"]').text()).toBe('Todos os anos letivos estão encerrados; crie um novo ano letivo para abrir turmas.');
        expect(wrapper.text()).not.toContain('Ainda não existe nenhum ano letivo.');
        expect(wrapper.find('a[href="/academic-years/create"]').exists()).toBe(true);
    });

    it('sem anos nenhuns mantém a frase de sempre', () => {
        const wrapper = mountPage({ subjects: [{ id: 1, label: 'Matemática' }] });

        expect(wrapper.text()).toContain('Ainda não existe nenhum ano letivo.');
        expect(wrapper.find('[data-testid="only-closed-years"]').exists()).toBe(false);
    });
});

describe('classes/Create — perfil de outro ano de escolaridade', () => {
    const profiles = [{ version_id: 9, label: 'Matemática 8.º', subject_id: 1, academic_year_id: 1, grade_levels: ['8.º'] }];

    it('avisa antes de criar, sem bloquear, e deixa de avisar quando o ano de escolaridade bate certo', async () => {
        const wrapper = mountPage({ academicYears: [{ id: 1, label: '2026/2027' }], subjects: [{ id: 1, label: 'Matemática' }], profiles });
        const note = () => wrapper.find('[data-test="grade-level-note"]');

        // Sem ano de escolaridade na turma não há nada a comparar.
        expect(note().exists()).toBe(false);

        await wrapper.get('#grade_level').setValue('7.º');

        expect(note().text()).toContain('é do 8.º ano de escolaridade, e esta turma é do 7.º ano');
        expect(wrapper.get('button[type="submit"]').attributes('disabled')).toBeUndefined();

        await wrapper.get('#grade_level').setValue('8.º');

        expect(note().exists()).toBe(false);
    });

    it('não avisa quando o ano é o mesmo escrito de outra forma', async () => {
        const wrapper = mountPage({ academicYears: [{ id: 1, label: '2026/2027' }], subjects: [{ id: 1, label: 'Matemática' }], profiles });

        for (const written of ['8', '8º', '8.º', '8.°', '8.º ano']) {
            await wrapper.get('#grade_level').setValue(written);

            expect(wrapper.find('[data-test="grade-level-note"]').exists(), written).toBe(false);
        }
    });

    it('não repete «ano» na frase', async () => {
        const wrapper = mountPage({ academicYears: [{ id: 1, label: '2026/2027' }], subjects: [{ id: 1, label: 'Matemática' }], profiles });

        await wrapper.get('#grade_level').setValue('7.º ano');

        expect(wrapper.get('[data-test="grade-level-note"]').text()).toContain('esta turma é do 7.º ano.');
    });
});
