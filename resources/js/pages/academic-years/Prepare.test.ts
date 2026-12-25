import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h, reactive } from 'vue';
import Prepare from './Prepare.vue';

const mocks = vi.hoisted(() => ({
    post: vi.fn(),
    form: {
        profiles: [] as string[],
        sequences: [] as string[],
        classes: [] as { source: string; label: string; grade_level: string }[],
        errors: {} as Record<string, string>,
        processing: false,
        post: vi.fn(),
    },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    useForm: (data: { profiles: string[]; sequences: string[]; classes: { source: string; label: string; grade_level: string }[] }) => {
        mocks.form.profiles = data.profiles;
        mocks.form.sequences = data.sequences;
        mocks.form.classes = data.classes;

        // Reativo (sobre o mesmo objeto) para a página reagir às escolhas, como o useForm real.
        return reactive(mocks.form);
    },
}));

const groups = [
    {
        year: { ulid: 'y1', label: '2026/2027' },
        profiles: [
            { ulid: 'p1', name: 'Português 7.º', subject: 'Português', grade_levels_label: '7.º', exists: false },
            { ulid: 'p2', name: 'Matemática 7.º', subject: 'Matemática', grade_levels_label: '7.º', exists: true },
        ],
    },
];

const sequenceGroups = [
    {
        year: { ulid: 'y1', label: '2026/2027' },
        sequences: [
            { ulid: 's1', name: 'Domínio 1', subject: 'Português', grade_level: '7.º', items_count: 3, exists: false },
            { ulid: 's2', name: 'Domínio 2', subject: 'Português', grade_level: null, items_count: 1, exists: true },
        ],
    },
];

const classGroups = [
    {
        year: { ulid: 'y1', label: '2026/2027' },
        classes: [
            { ulid: 'c1', label: '7.º A', subject: 'Português', grade_level: '7.º', suggested_grade_level: '8.º', exists: false },
            { ulid: 'c2', label: 'EFA 1', subject: 'Português', grade_level: 'EFA', suggested_grade_level: null, exists: false },
            { ulid: 'c3', label: '7.º B', subject: 'Português', grade_level: '7.º', suggested_grade_level: '8.º', exists: true },
        ],
    },
];

const allBlocks = { can: { profiles: true, sequences: true, classes: true }, sequenceGroups, classGroups };

function mountPage(overrides: Record<string, unknown> = {}) {
    return mount(Prepare, {
        props: { targetYear: { ulid: 'y2', label: '2027/2028' }, groups, ...overrides },
    });
}

describe('academic-years/Prepare — «Preparar o ano letivo»', () => {
    it('diz o que não se copia e que nenhum passo é obrigatório', () => {
        const text = mountPage().get('[data-test="not-carried-over"]').text();

        for (const word of ['alunos', 'classificações', 'pontuações', 'registos', 'medidas', 'intervenções']) {
            expect(text).toContain(word);
        }

        expect(text).toContain('Nunca se copiam');
        expect(text).toContain('As escalas pertencem à organização');
        expect(mountPage().text()).toContain('É opcional e nenhum passo é obrigatório');
    });

    it('agrupa por ano e marca «Já existe neste ano» sem deixar escolher esse perfil', () => {
        const wrapper = mountPage();
        const rows = wrapper.findAll('[data-test="prepare-profile"]');

        expect(wrapper.get('[data-test="year-y1"]').text()).toContain('2026/2027');
        expect(rows).toHaveLength(2);
        expect(rows[0].get('input').attributes('disabled')).toBeUndefined();
        expect(rows[1].get('input').attributes('disabled')).toBeDefined();
        expect(rows[1].get('[data-test="already-exists"]').text()).toBe('Já existe neste ano');
        expect(rows[0].find('[data-test="already-exists"]').exists()).toBe(false);
    });

    it('envia só os perfis escolhidos', async () => {
        mocks.form.post.mockClear();
        const wrapper = mountPage();

        await wrapper.get('[data-test="prepare-profile"] input').setValue(true);
        await wrapper.get('form').trigger('submit');

        expect(mocks.form.post).toHaveBeenCalledWith('/academic-years/y2/prepare');
        expect(mocks.form.profiles).toEqual(['p1']);
    });

    it('sem permissão para um bloco, esse bloco não aparece', () => {
        const wrapper = mountPage({ can: { profiles: false, sequences: true, classes: false }, groups: [], sequenceGroups });

        expect(wrapper.find('[data-test="block-profiles"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="block-classes"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="block-sequences"]').exists()).toBe(true);
    });

    it('envia as sequências escolhidas e marca as que já existem como indisponíveis', async () => {
        mocks.form.post.mockClear();
        const wrapper = mountPage(allBlocks);
        const rows = wrapper.findAll('[data-test="prepare-sequence"]');

        expect(rows[0].get('input').attributes('disabled')).toBeUndefined();
        expect(rows[1].get('input').attributes('disabled')).toBeDefined();
        expect(rows[0].text()).toContain('3 passos');

        await rows[0].get('input').setValue(true);
        await wrapper.get('form').trigger('submit');

        expect(mocks.form.sequences).toEqual(['s1']);
        expect(mocks.form.post).toHaveBeenCalledWith('/academic-years/y2/prepare');
    });

    it('as turmas mostram o ano sugerido, em branco quando não é numérico, e só seguem as escolhidas e editadas', async () => {
        mocks.form.post.mockClear();
        const wrapper = mountPage(allBlocks);
        const rows = wrapper.findAll('[data-test="prepare-class"]');

        expect(rows).toHaveLength(3);
        expect(rows[2].get('input').attributes('disabled')).toBeDefined();
        // Os campos só existem para as turmas marcadas.
        expect(rows[0].find('[data-test="class-fields"]').exists()).toBe(false);

        await rows[0].get('input[type="checkbox"]').setValue(true);
        await rows[1].get('input[type="checkbox"]').setValue(true);

        const grades = wrapper.findAll('[data-test="class-grade"]');
        expect((grades[0].element as HTMLInputElement).value).toBe('8.º');
        expect((grades[1].element as HTMLInputElement).value).toBe('');

        await wrapper.findAll('[data-test="class-label"]')[0].setValue('8.º A');
        await wrapper.get('form').trigger('submit');

        expect(mocks.form.classes).toEqual([
            { source: 'c1', label: '8.º A', grade_level: '8.º' },
            { source: 'c2', label: 'EFA 1', grade_level: '' },
        ]);
    });

    it('um bloco sem candidatos diz-o numa linha e esconde os controlos', () => {
        const wrapper = mountPage({ can: { profiles: true, sequences: true, classes: true }, groups: [], sequenceGroups: [], classGroups: [] });

        expect(wrapper.find('[data-test="nothing-to-reuse"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="no-sequences"]').exists()).toBe(true);
        expect(wrapper.find('[data-test="no-classes"]').exists()).toBe(true);
        expect(wrapper.find('input').exists()).toBe(false);
        expect(wrapper.find('[data-test="prepare-submit"]').exists()).toBe(false);
    });

    it('num ano encerrado o bloco das turmas explica porquê e não oferece turmas', () => {
        const reason = 'O ano letivo 2024/2025 já está encerrado e não recebe turmas novas. Escolha o ano letivo ativo (ou um em rascunho) para criar a turma.';
        const wrapper = mountPage({ ...allBlocks, classGroups: [], classesBlocked: reason });

        expect(wrapper.get('[data-test="classes-blocked"]').text()).toBe(reason);
        expect(wrapper.find('[data-test="no-classes"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="block-classes"] input').exists()).toBe(false);
    });

    it('num ano encerrado os blocos dos perfis e das sequências explicam porquê e não oferecem nada', () => {
        const profiles = 'O ano letivo 2024/2025 já está encerrado e não recebe perfis de avaliação novos.';
        const sequences = 'O ano letivo 2024/2025 já está encerrado e não recebe sequências de aulas novas.';
        const wrapper = mountPage({ ...allBlocks, groups: [], sequenceGroups: [], classGroups: [], profilesBlocked: profiles, sequencesBlocked: sequences });

        expect(wrapper.get('[data-test="profiles-blocked"]').text()).toBe(profiles);
        expect(wrapper.get('[data-test="sequences-blocked"]').text()).toBe(sequences);
        expect(wrapper.find('[data-test="nothing-to-reuse"]').exists()).toBe(false);
        expect(wrapper.find('[data-test="no-sequences"]').exists()).toBe(false);
        expect(wrapper.find('input').exists()).toBe(false);
        expect(wrapper.find('[data-test="prepare-submit"]').exists()).toBe(false);
    });

    it('liga às formas existentes de criar e importar turmas, sem as fazer obrigatórias', () => {
        const links = mountPage().get('[data-test="class-links"]').findAll('a').map((link) => link.attributes('href'));

        expect(links).toEqual(['/classes/create', '/classes']);
    });

    it('sem perfis de outros anos diz-o e não mostra o formulário', () => {
        const wrapper = mountPage({ groups: [] });

        expect(wrapper.get('[data-test="nothing-to-reuse"]').text()).toContain('Não há perfis disponíveis');
        expect(wrapper.find('[data-test="prepare-submit"]').exists()).toBe(false);
    });
});
