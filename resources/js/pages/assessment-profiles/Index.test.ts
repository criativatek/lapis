import { mount } from '@vue/test-utils';
import { describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import Index from './Index.vue';

const mocks = vi.hoisted(() => ({
    post: vi.fn(),
    routerPost: vi.fn(),
    errors: {} as Record<string, string>,
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
    router: { delete: vi.fn(), post: mocks.routerPost },
    useForm: () => ({ post: mocks.post }),
    usePage: () => ({ props: { errors: mocks.errors } }),
}));

const stubs = {
    Dialog: defineComponent({
        props: { open: Boolean },
        setup:
            (props, { slots }) =>
            () =>
                props.open ? h('div', slots.default?.()) : null,
    }),
    DialogContent: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    DialogHeader: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
    DialogTitle: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('h2', slots.default?.()),
    }),
    DialogDescription: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('p', slots.default?.()),
    }),
    DialogFooter: defineComponent({
        setup:
            (_, { slots }) =>
            () =>
                h('div', slots.default?.()),
    }),
};

const profile = {
    ulid: 'p1',
    name: 'Português 7.º',
    subject: 'Português',
    academic_year: '2026/2027',
    grade_levels: ['7.º'],
    grade_levels_label: '7.º',
    is_active: true,
    status_label: 'Disponível',
    current_version_number: 1,
    has_draft: true,
    archived: false,
    can_delete: false,
};

const archivedProfile = {
    ...profile,
    ulid: 'p2',
    name: 'Matemática 7.º',
    is_active: true,
    status_label: 'Arquivado',
    has_draft: false,
    archived: true,
};

function mountIndex(
    canManage: boolean,
    profiles: Array<typeof profile> = [profile],
    extra: Record<string, unknown> = {},
) {
    return mount(Index, {
        props: { profiles, canManage, ...extra },
        global: { stubs },
    });
}

describe('Perfis de avaliação — lista', () => {
    it('shows the state and the versions link in the row, without a table to scroll', () => {
        const wrapper = mountIndex(true);

        expect(wrapper.find('table').exists()).toBe(false);
        expect(wrapper.get('[data-test="profile-status"]').text()).toContain(
            'Disponível · versão 1',
        );
        expect(wrapper.get('[data-test="profile-draft"]').text()).toContain(
            'Nova versão em preparação',
        );
        expect(
            wrapper.get('[data-test="versions-link"]').attributes('href'),
        ).toBe('/assessment-profiles/p1/versions');
    });

    it('asks before making the draft available and says no class changes', async () => {
        mocks.post.mockClear();
        const wrapper = mountIndex(true);

        expect(wrapper.get('[data-test="make-available"]').text()).toContain(
            'Tornar disponível',
        );
        await wrapper.get('[data-test="make-available"]').trigger('click');
        expect(wrapper.text()).toContain('Nenhuma turma é alterada');
        expect(mocks.post).not.toHaveBeenCalled();

        await wrapper
            .get('[data-test="confirm-make-available"]')
            .trigger('click');
        expect(mocks.post).toHaveBeenCalledWith(
            '/assessment-profiles/p1/activate',
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('asks before archiving and says nothing is deleted and the classes keep their version', async () => {
        mocks.routerPost.mockClear();
        const wrapper = mountIndex(true);

        await wrapper.get('[data-test="archive-profile"]').trigger('click');
        const text = wrapper.text();
        expect(text).toContain('Nada é eliminado');
        expect(text).toContain('mantêm a versão que têm');
        expect(text).toContain('resultados não mudam');
        expect(text).toContain('deixa de ser sugerido');
        expect(mocks.routerPost).not.toHaveBeenCalled();

        await wrapper.get('[data-test="confirm-archive"]').trigger('click');
        expect(mocks.routerPost).toHaveBeenCalledWith(
            '/assessment-profiles/p1/archive',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('lists archived profiles apart, in a closed group, with «Arquivado» and «Recuperar perfil»', async () => {
        mocks.routerPost.mockClear();
        const wrapper = mountIndex(true, [profile, archivedProfile]);

        const group = wrapper.get('[data-test="archived-profiles"]');
        expect(group.element.tagName).toBe('DETAILS');
        expect(group.attributes('open')).toBeUndefined();
        expect(group.text()).toContain('Matemática 7.º');
        expect(group.get('[data-test="profile-status"]').text()).toBe(
            'Arquivado',
        );
        // O arquivado não está na lista ativa.
        expect(wrapper.get('[data-test="profile-list"]').text()).not.toContain(
            'Matemática 7.º',
        );

        await group.get('[data-test="restore-profile"]').trigger('click');
        expect(group.text()).toContain('Recuperar perfil');
        expect(mocks.routerPost).toHaveBeenCalledWith(
            '/assessment-profiles/p2/restore',
            {},
            expect.objectContaining({ preserveScroll: true }),
        );
    });

    it('does not offer archive or recover to someone who only consults', () => {
        const wrapper = mountIndex(false, [profile, archivedProfile]);

        expect(wrapper.find('[data-test="archive-profile"]').exists()).toBe(
            false,
        );
        expect(wrapper.find('[data-test="restore-profile"]').exists()).toBe(
            false,
        );
    });

    it('offers the optional year preparation when the server says so', () => {
        const without = mountIndex(true);
        expect(without.find('[data-test="prepare-year-offer"]').exists()).toBe(
            false,
        );

        const wrapper = mountIndex(true, [profile], {
            prepareYear: { ulid: 'y2', label: '2027/2028' },
        });
        const offer = wrapper.get('[data-test="prepare-year-offer"]');
        expect(offer.text()).toContain('2027/2028');
        expect(offer.text()).toContain('é opcional');
        expect(offer.get('a').attributes('href')).toBe(
            '/academic-years/y2/prepare',
        );
    });

    it('shows the delete button only when the server says the profile is deletable', () => {
        const withDelete = mountIndex(true, [{ ...profile, can_delete: true }]);
        expect(withDelete.find('button[aria-label="Eliminar"]').exists()).toBe(
            true,
        );
        expect(
            mountIndex(true).find('button[aria-label="Eliminar"]').exists(),
        ).toBe(false);
    });

    it('says «Ver» instead of «Editar» for someone who only consults', () => {
        const wrapper = mountIndex(false);

        expect(wrapper.get('[data-test="open-profile"]').text()).toBe('Ver');
        expect(wrapper.find('[data-test="make-available"]').exists()).toBe(
            false,
        );
    });
});

describe('Perfis de avaliação — vazio e erros com solução', () => {
    it('sem perfis, diz o que são e oferece «Criar perfil» como única ação principal', () => {
        const wrapper = mountIndex(true, []);

        const empty = wrapper.get('[data-test="profiles-empty"]');
        expect(empty.text()).toContain('Ainda não criou nenhum perfil de avaliação.');
        expect(empty.text()).toContain('domínios e as ponderações usados nas turmas');
        expect(empty.get('a[href="/assessment-profiles/create"]').text()).toContain('Criar perfil');
        expect(wrapper.findAll('a[href="/assessment-profiles/create"]')).toHaveLength(1);
    });

    it('sem perfis e só a consultar, explica quem os cria e não oferece a ação', () => {
        const wrapper = mountIndex(false, []);

        const empty = wrapper.get('[data-test="profiles-empty"]');
        expect(empty.text()).toContain('São criados por quem gere a organização.');
        expect(wrapper.find('a[href="/assessment-profiles/create"]').exists()).toBe(false);
    });

    it('mostra o erro de «Tornar disponível» tal como o servidor o explica, sem dica genérica', () => {
        mocks.errors.activation = 'Só uma versão em preparação pode ser tornada disponível.';

        const wrapper = mountIndex(true);

        const error = wrapper.get('[data-test="activation-error"]');
        expect(error.text()).toBe('Só uma versão em preparação pode ser tornada disponível.');
        expect(error.text()).not.toContain('Editar');

        delete mocks.errors.activation;
    });

    it.each([
        ['no_domains', 'O perfil precisa de pelo menos um domínio para ser disponibilizado.', 'Pode abrir o perfil em «Editar» e acrescentar pelo menos um domínio.'],
        ['weights_must_total_100', 'A soma das ponderações dos domínios tem de ser 100%. Total atual: 80%.', 'Pode abrir o perfil em «Editar» e acertar as ponderações dos domínios até somarem 100%.'],
    ])('com o código %s, acrescenta à mensagem do servidor o passo em «Editar»', (code, message, hint) => {
        mocks.errors.activation = message;
        mocks.errors.activation_code = code;

        const wrapper = mountIndex(true);

        const error = wrapper.get('[data-test="activation-error"]');
        expect(error.text()).toContain(message);
        expect(wrapper.get('[data-test="activation-hint"]').text()).toBe(hint);

        delete mocks.errors.activation;
        delete mocks.errors.activation_code;
    });

    it.each([
        ['not_a_draft', 'Só uma versão em preparação pode ser tornada disponível.'],
        ['unsupported_rule', 'A regra «accumulated_mode = last_period_only» ainda não está implementada no cálculo.'],
        ['no_preparation_version', 'Não há nenhuma versão em preparação para tornar disponível.'],
        ['codigo_desconhecido', 'Outra causa.'],
    ])('com o código %s, mostra só a mensagem do servidor, sem dica', (code, message) => {
        mocks.errors.activation = message;
        mocks.errors.activation_code = code;

        const wrapper = mountIndex(true);

        const error = wrapper.get('[data-test="activation-error"]');
        expect(error.text()).toBe(message);
        expect(wrapper.find('[data-test="activation-hint"]').exists()).toBe(false);

        delete mocks.errors.activation;
        delete mocks.errors.activation_code;
    });

    it('nos erros de arquivar ou recuperar diz só o que é verdade em ambos', () => {
        mocks.errors.archive = 'Este perfil já tem outra versão disponível. Só pode haver uma de cada vez: arquive essa primeiro, se quiser recuperar esta.';

        const wrapper = mountIndex(true);

        const error = wrapper.get('[data-test="archive-error"]');
        expect(error.text()).toContain('arquive essa primeiro');
        expect(error.text()).toContain('Nada foi alterado.');
        expect(error.text()).not.toContain('Recarregue');

        delete mocks.errors.archive;
    });
});

/** Ensaio transversal de 31/12/2026: depois de «Tornar disponível», o caminho de volta à turma. */
describe('Perfis de avaliação — regresso à turma que pediu o perfil', () => {
    const ULID = '01mb703z5wvgcy8wg1q89vndnr';

    async function activateFrom(search: string) {
        window.sessionStorage.clear();
        window.history.replaceState({}, '', `/assessment-profiles${search}`);
        mocks.post.mockReset();
        mocks.post.mockImplementation((_url: string, options: { onSuccess?: () => void; onFinish?: () => void }) => {
            options.onSuccess?.();
            options.onFinish?.();
        });
        const wrapper = mountIndex(true);
        await wrapper.get('[data-test="make-available"]').trigger('click');
        await wrapper.get('[data-test="confirm-make-available"]').trigger('click');

        return wrapper;
    }

    it('vindo da turma, mostra a ligação de volta depois de tornar o perfil disponível', async () => {
        const wrapper = await activateFrom(`?turma=${ULID}&nome=${encodeURIComponent('7.º A')}`);
        const banner = wrapper.get('[data-test="return-to-class"]');

        expect(banner.text()).toContain('Voltar à turma 7.º A');
        expect(banner.get('a').attributes('href')).toBe(`/classes/${ULID}`);
    });

    it('sem turma de origem, não mostra nada', async () => {
        const wrapper = await activateFrom('');

        expect(wrapper.find('[data-test="return-to-class"]').exists()).toBe(false);
    });

    it('ignora um identificador que não é de uma turma', async () => {
        const wrapper = await activateFrom('?turma=../../admin&nome=x');

        expect(wrapper.find('[data-test="return-to-class"]').exists()).toBe(false);
    });
});
