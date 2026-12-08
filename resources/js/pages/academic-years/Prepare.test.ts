import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Prepare from './Prepare.vue';

const mocks = vi.hoisted(() => ({
    post: vi.fn(),
    form: { profiles: [] as string[], errors: {} as Record<string, string>, processing: false, post: vi.fn() },
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) }),
    Link: defineComponent({
        inheritAttrs: false,
        setup: (_, { attrs, slots }) => () => h('a', attrs, slots.default?.()),
    }),
    useForm: (data: { profiles: string[] }) => {
        mocks.form.profiles = data.profiles;

        return mocks.form;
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

function mountPage(overrides: Record<string, unknown> = {}) {
    return mount(Prepare, {
        props: { targetYear: { ulid: 'y2', label: '2027/2028' }, groups, ...overrides },
    });
}

describe('academic-years/Prepare — «Preparar o ano letivo»', () => {
    it('diz o que não se copia e que nenhum passo é obrigatório', () => {
        const text = mountPage().get('[data-test="not-carried-over"]').text();

        for (const word of ['turmas', 'alunos', 'classificações', 'pontuações', 'registos', 'medidas', 'intervenções']) {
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

    it('liga às formas existentes de criar e importar turmas, sem as fazer obrigatórias', () => {
        const links = mountPage().get('[data-test="class-links"]').findAll('a').map((link) => link.attributes('href'));

        expect(links).toEqual(['/classes/create', '/classes']);
    });

    it('sem perfis de outros anos diz-o e não mostra o formulário', () => {
        const wrapper = mountPage({ groups: [] });

        expect(wrapper.get('[data-test="nothing-to-reuse"]').text()).toContain('Não há perfis disponíveis');
        expect(wrapper.find('form').exists()).toBe(false);
    });
});
