import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h } from 'vue';
import type { DemoProfileStarter as Starter } from '@/lib/demo';
import DemoProfileStarter from './DemoProfileStarter.vue';

const mocks = vi.hoisted(() => ({
    reload: vi.fn(),
    post: vi.fn(),
    workContext: { academicYear: '2026/2027' as string | null },
}));

vi.mock('@inertiajs/vue3', async () => {
    const { reactive: makeReactive } = await import('vue');

    return {
        Link: defineComponent({
            inheritAttrs: false,
            props: { href: { type: String, default: '' } },
            setup: (props, { attrs, slots }) => () => h('a', { ...attrs, href: props.href }, slots.default?.()),
        }),
        router: { reload: mocks.reload },
        usePage: () => ({ props: { workContext: mocks.workContext } }),
        useForm: <T extends object>(data: T) => {
            const form = makeReactive({
                ...data,
                errors: {} as Record<string, string>,
                processing: false,
                post: (url: string, options: unknown) => mocks.post(url, { ...data, ...pick(form, Object.keys(data)) }, options),
                clearErrors: () => {
                    form.errors = {};
                },
            });

            return form;
        },
    };
});

function pick(source: Record<string, unknown>, keys: string[]): Record<string, unknown> {
    return Object.fromEntries(keys.map((key) => [key, source[key]]));
}

// O diálogo real teleporta para fora da árvore; aqui renderiza-se inline, e só enquanto está aberto.
vi.mock('@/components/ui/dialog', () => {
    const passthrough = defineComponent({ setup: (_, { slots }) => () => h('div', slots.default?.()) });

    return {
        Dialog: defineComponent({
            props: { open: { type: Boolean, default: false } },
            setup: (props, { slots }) => () => (props.open ? h('div', { role: 'dialog' }, slots.default?.()) : null),
        }),
        DialogContent: passthrough,
        DialogDescription: passthrough,
        DialogFooter: passthrough,
        DialogHeader: passthrough,
        DialogTitle: defineComponent({ setup: (_, { slots }) => () => h('h2', slots.default?.()) }),
    };
});

function starter(overrides: Partial<Starter> = {}): Starter {
    return {
        reason: null,
        message: null,
        structure: {
            domains: [
                { name: 'Oralidade', weight: '20' },
                { name: 'Leitura', weight: '25' },
                { name: 'Educação Literária', weight: '20' },
                { name: 'Escrita', weight: '20' },
                { name: 'Gramática', weight: '15' },
            ],
            scale: 'Escala 1 a 5',
            subject: 'Português',
            grade_level: '7.º',
        },
        academicYears: [
            { id: 11, label: '2027/2028' },
            { id: 10, label: '2026/2027' },
        ],
        subjects: [
            { id: 21, label: 'Matemática' },
            { id: 20, label: 'Português' },
        ],
        subjectDomains: {},
        existingProfiles: [{ ulid: '01JPERFILEXISTENTE000000000', name: 'Perfil antigo' }],
        defaultName: 'Português – 7.º ano (ponto de partida)',
        ...overrides,
    };
}

const wrappers: VueWrapper[] = [];

/** Monta, abre o diálogo e simula a chegada da prop opcional (a recarga parcial). */
async function opened(props: { starter?: Starter } = {}, arriving: Starter | null = starter()) {
    const wrapper = mount(DemoProfileStarter, { props, attachTo: document.body });
    wrappers.push(wrapper);
    await wrapper.get('[data-testid="demo-profile-starter-open"]').trigger('click');

    if (arriving !== null) {
        await wrapper.setProps({ starter: arriving });
    }

    await flushPromises();

    return wrapper;
}

beforeEach(() => {
    mocks.reload.mockReset();
    mocks.post.mockReset();
    mocks.workContext.academicYear = '2026/2027';
});

afterEach(() => {
    wrappers.splice(0).forEach((wrapper) => wrapper.unmount());
});

describe('DemoProfileStarter — «Usar este perfil como ponto de partida» (D13)', () => {
    it('é uma ação discreta que só abre o diálogo e pede a prop opcional', async () => {
        const wrapper = mount(DemoProfileStarter, { props: {}, attachTo: document.body });
        wrappers.push(wrapper);

        expect(wrapper.find('[data-testid="demo-profile-starter-dialog"]').exists()).toBe(false);
        expect(mocks.reload).not.toHaveBeenCalled();

        await wrapper.get('[data-testid="demo-profile-starter-open"]').trigger('click');

        expect(mocks.reload).toHaveBeenCalledWith(expect.objectContaining({ only: ['profileStarter'] }));
        expect(wrapper.get('[data-testid="demo-profile-starter-loading"]').text()).toBe('A preparar o perfil…');
        expect(mocks.post).not.toHaveBeenCalled();
    });

    it('mostra a estrutura, a escala de sistema e o aviso sobre as ponderações', async () => {
        const wrapper = await opened();
        const structure = wrapper.get('[data-testid="demo-profile-structure"]');
        const rows = structure
            .findAll('li')
            .map((row) => `${row.get('[data-testid="demo-profile-domain-name"]').text()} ${row.get('[data-testid="demo-profile-domain-weight"]').text()}`);

        expect(rows).toEqual(['Oralidade 20 %', 'Leitura 25 %', 'Educação Literária 20 %', 'Escrita 20 %', 'Gramática 15 %']);
        expect(structure.text()).toContain('Escala: Escala 1 a 5 (escala de sistema).');
        expect(wrapper.get('[data-testid="demo-profile-weights-note"]').text()).toContain('As ponderações são um exemplo, ajuste-as ao seu contexto.');
        expect(wrapper.text()).toContain('Nada da turma fictícia é copiado');
    });

    it('propõe o destino: o nome, o ano do contexto, a disciplina do exemplo e o ano de escolaridade', async () => {
        const wrapper = await opened();

        expect((wrapper.get('#demo-profile-name').element as HTMLInputElement).value).toBe('Português – 7.º ano (ponto de partida)');
        expect((wrapper.get('#demo-profile-year').element as HTMLSelectElement).value).toBe('10');
        expect((wrapper.get('#demo-profile-subject').element as HTMLSelectElement).value).toBe('20');
        expect((wrapper.get('#demo-profile-grade-level').element as HTMLInputElement).value).toBe('7.º');
    });

    it('sem a confirmação explícita não cria', async () => {
        const wrapper = await opened();
        const submit = wrapper.get('[data-testid="demo-profile-starter-submit"]');

        expect(submit.attributes('disabled')).toBeDefined();
        await wrapper.get('[data-testid="demo-profile-starter-form"]').trigger('submit');
        expect(mocks.post).not.toHaveBeenCalled();

        await wrapper.get('[data-testid="demo-profile-confirm"]').setValue(true);
        expect(submit.attributes('disabled')).toBeUndefined();
    });

    it('com a confirmação envia só o nome e o destino', async () => {
        const wrapper = await opened();

        await wrapper.get('#demo-profile-name').setValue('Português 7 — o meu');
        await wrapper.get('[data-testid="demo-profile-confirm"]').setValue(true);
        await wrapper.get('[data-testid="demo-profile-starter-form"]').trigger('submit');

        expect(mocks.post).toHaveBeenCalledTimes(1);
        const [url, payload] = mocks.post.mock.calls[0];
        expect(url).toBe('/demonstracao/perfil');
        expect(payload).toEqual({ name: 'Português 7 — o meu', academic_year_id: 10, subject_id: 20, grade_level: '7.º', confirmed: true });
    });

    it('com um nome repetido avisa, oferece abrir o existente e não deixa criar', async () => {
        const wrapper = await opened();

        await wrapper.get('#demo-profile-name').setValue('  perfil   ANTIGO ');
        await wrapper.get('[data-testid="demo-profile-confirm"]').setValue(true);

        const warning = wrapper.get('[data-testid="demo-profile-duplicate"]');
        expect(warning.text()).toContain('Já existe um perfil com o nome «Perfil antigo». O perfil existente não é alterado.');
        expect(warning.get('[data-testid="demo-profile-duplicate-open"]').attributes('href')).toBe('/assessment-profiles/01JPERFILEXISTENTE000000000/edit');
        expect(wrapper.get('#demo-profile-name').attributes('aria-invalid')).toBe('true');
        expect(wrapper.get('[data-testid="demo-profile-starter-submit"]').attributes('disabled')).toBeDefined();

        await wrapper.get('[data-testid="demo-profile-starter-form"]').trigger('submit');
        expect(mocks.post).not.toHaveBeenCalled();

        await wrapper.get('#demo-profile-name').setValue('Perfil novo');
        expect(wrapper.find('[data-testid="demo-profile-duplicate"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="demo-profile-starter-submit"]').attributes('disabled')).toBeUndefined();
    });

    it.each([
        ['permission', 'Só quem gere a organização pode criar perfis de avaliação. Pode continuar a explorar a demonstração.', null],
        ['module', 'O plano atual não inclui os perfis de avaliação, por isso não é possível criar um perfil a partir da demonstração.', null],
        ['no_year', 'Ainda não existe nenhum ano letivo. Crie primeiro o ano letivo onde o perfil vai ficar.', '/academic-years'],
        ['no_subject', 'Ainda não existe nenhuma disciplina. Crie primeiro a disciplina do perfil.', '/subjects'],
    ] as const)('sem poder criar (%s) explica porquê e não oferece criar', async (reason, message, link) => {
        const wrapper = await opened({}, starter({ reason, message, academicYears: [], subjects: [], existingProfiles: [] }));
        const unavailable = wrapper.get('[data-testid="demo-profile-starter-unavailable"]');

        expect(unavailable.text()).toContain(message);
        expect(wrapper.find('[data-testid="demo-profile-starter-form"]').exists()).toBe(false);
        expect(wrapper.find('[data-testid="demo-profile-starter-submit"]').exists()).toBe(false);
        expect(wrapper.get('[data-testid="demo-profile-starter-cancel"]').text()).toBe('Fechar');

        if (link === null) {
            expect(wrapper.find('[data-testid="demo-profile-starter-setup-link"]').exists()).toBe(false);
        } else {
            expect(wrapper.get('[data-testid="demo-profile-starter-setup-link"]').attributes('href')).toBe(link);
        }
    });

    it('quando a página volta sem a prop opcional (erro de validação), o diálogo mantém o que tinha', async () => {
        const wrapper = await opened();

        await wrapper.get('#demo-profile-name').setValue('O meu nome');
        await wrapper.setProps({ starter: undefined });

        expect(wrapper.find('[data-testid="demo-profile-starter-form"]').exists()).toBe(true);
        expect((wrapper.get('#demo-profile-name').element as HTMLInputElement).value).toBe('O meu nome');

        // Uma recarga posterior (para os duplicados) também não apaga o que se escreveu.
        await wrapper.setProps({ starter: starter({ existingProfiles: [] }) });
        expect((wrapper.get('#demo-profile-name').element as HTMLInputElement).value).toBe('O meu nome');
    });

    it('quando o formulário chega, o foco vai para o nome do perfil', async () => {
        const wrapper = await opened();

        expect(document.activeElement).toBe(wrapper.get('#demo-profile-name').element);
    });

    it('ao reabrir com a oferta já carregada, o foco vai logo para o nome', async () => {
        const wrapper = await opened();

        await wrapper.get('[data-testid="demo-profile-starter-cancel"]').trigger('click');
        (document.body as HTMLElement).focus();
        await wrapper.get('[data-testid="demo-profile-starter-open"]').trigger('click');
        await flushPromises();

        expect(document.activeElement).toBe(wrapper.get('#demo-profile-name').element);
    });

    it('sem poder criar, o foco não é desviado para um campo que não existe', async () => {
        const wrapper = await opened({}, starter({ reason: 'permission', message: 'Só quem gere a organização pode criar perfis de avaliação.', academicYears: [], subjects: [], existingProfiles: [] }));

        expect(wrapper.find('#demo-profile-name').exists()).toBe(false);
        expect(document.activeElement?.id ?? '').not.toBe('demo-profile-name');
    });

    it('mostra os erros do servidor junto do campo', async () => {
        const wrapper = await opened();
        const vm = wrapper.vm as unknown as { $: { setupState: { form: { errors: Record<string, string> } } } };

        vm.$.setupState.form.errors = { subject_id: 'O registo selecionado é inválido.', request: 'Este pedido só aceita o nome e o destino do perfil.' };
        await flushPromises();

        expect(wrapper.text()).toContain('O registo selecionado é inválido.');
        expect(wrapper.text()).toContain('Este pedido só aceita o nome e o destino do perfil.');
    });

    it('acessibilidade: campos com rótulo, título do diálogo e alvos de 44 px', async () => {
        const wrapper = await opened();

        for (const id of ['demo-profile-name', 'demo-profile-year', 'demo-profile-subject', 'demo-profile-grade-level']) {
            expect(wrapper.find(`label[for="${id}"]`).exists(), id).toBe(true);
        }

        expect(wrapper.get('h2').text()).toBe('Usar este perfil como ponto de partida');
        expect(wrapper.get('[data-testid="demo-profile-confirm-label"]').classes()).toContain('min-h-11');
        expect(wrapper.get('[data-testid="demo-profile-starter-submit"]').classes()).toContain('min-h-11');
        expect(wrapper.get('[data-testid="demo-profile-starter-cancel"]').classes()).toContain('min-h-11');
    });

    it('com um domínio que já existe na disciplina, mostra o nome que lá tem (é esse o que o perfil recebe) e avisa que os novos ficam na disciplina', async () => {
        const wrapper = await opened({}, starter({ subjectDomains: { '20': { '0': 'Expressão oral', '3': 'Escrita' } } }));
        const row = (index: number) => wrapper.get(`[data-testid="demo-profile-domain-${index}"]`);

        expect(row(0).get('[data-testid="demo-profile-domain-name"]').text()).toBe('Expressão oral');
        expect(row(0).get('[data-testid="demo-profile-domain-origin"]').text()).toBe('Já existe nesta disciplina com este nome (no exemplo: Oralidade).');
        expect(row(1).get('[data-testid="demo-profile-domain-origin"]').text()).toBe('Novo nesta disciplina.');
        expect(row(3).get('[data-testid="demo-profile-domain-origin"]').text()).toBe('Já existe nesta disciplina.');
        expect(wrapper.get('[data-testid="demo-profile-domains-note"]').text()).toBe('Os domínios novos ficam criados na disciplina escolhida, mesmo que o rascunho venha a ser apagado.');

        // Outra disciplina, sem esses domínios: o nome do exemplo, e todos novos.
        await wrapper.get('#demo-profile-subject').setValue('21');
        expect(row(0).get('[data-testid="demo-profile-domain-name"]').text()).toBe('Oralidade');
        expect(row(0).get('[data-testid="demo-profile-domain-origin"]').text()).toBe('Novo nesta disciplina.');
    });
});
