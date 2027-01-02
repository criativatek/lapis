import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import InstrumentForm from './InstrumentForm.vue';

// «Partilhados comigo»: um elemento que um colega da escola partilhou copia-se pela mesma importação.
enableAutoUnmount(afterEach);

const inertia = vi.hoisted(() => ({
    submit: vi.fn(),
    payload: null as Record<string, unknown> | null,
}));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            transform(
                callback: (
                    value: Record<string, unknown>,
                ) => Record<string, unknown>,
            ) {
                inertia.payload = callback(form);

                return form;
            },
            submit: inertia.submit,
            defaults: vi.fn(),
        });

        return form;
    },
    router: { on: () => vi.fn() },
    usePage: () => ({
        props: { auth: { user: { id: 1 }, organization: { ulid: 'org' } } },
    }),
}));

const item = (n: number, withNote = false, code = `Q${n}`) => ({
    ulid: `q${n}`,
    has_criterion_note: withNote,
    code,
    label: `Conteúdo ${n}`,
    points_possible: 50,
    is_bonus: false,
    domains: [{ domain_id: 7, allocation_percent: 100 }],
});

const own = {
    ulid: 'own-1',
    title: 'O meu teste',
    class_label: '7.º B',
    applied_on: '2026-10-01',
    total_points: 100,
    allow_bonus: false,
    items: [item(1), item(2)],
};

const shared = {
    ulid: 'colleague-instrument',
    share_ulid: 'share-1',
    shared_by_name: 'Colega Fictícia',
    subject_label: 'Português',
    title: 'Teste da colega',
    applied_on: '2026-10-05',
    total_points: 100,
    allow_bonus: false,
    items: [item(3, true, 'Q1'), item(4, false, 'Q2')],
};

function mountForm(extra: Record<string, unknown> = {}) {
    return mount(InstrumentForm, {
        props: {
            schoolClass: { ulid: 'class-a', label: '7.º A' },
            periods: [{ id: 3, label: '1.º período' }],
            types: [{ id: 5, label: 'Teste', default_purpose: 'summative' }],
            domains: [{ id: 7, label: 'Leitura' }],
            submitUrl: '/classes/class-a/instruments',
            method: 'post' as const,
            defaultAcademicPeriodId: 3,
            ...extra,
        },
    });
}

function button(wrapper: ReturnType<typeof mountForm>, label: string) {
    return wrapper
        .findAll('button')
        .find((candidate) => candidate.text().includes(label))!;
}

function replyWith(notes: Record<string, string>) {
    return vi.fn<(url: string, init?: RequestInit) => Promise<Response>>(
        async () =>
            new Response(JSON.stringify({ notes }), {
                status: 200,
                headers: { 'Content-Type': 'application/json' },
            }),
    );
}

describe('InstrumentForm — Partilhados comigo', () => {
    beforeEach(() => {
        inertia.submit.mockReset();
        inertia.payload = null;
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('mostra a caixa só com partilhas, e separa os meus elementos dos partilhados', () => {
        const onlyShared = mountForm({
            importableInstruments: [],
            sharedInstruments: [shared],
        });
        expect(onlyShared.find('[data-testid="import-box"]').exists()).toBe(
            true,
        );
        expect(
            onlyShared.find('[data-testid="import-shared-group"]').exists(),
        ).toBe(true);

        const both = mountForm({
            importableInstruments: [own],
            sharedInstruments: [shared],
        });
        const groups = both
            .findAll('optgroup')
            .map((group) => group.attributes('label'));
        expect(groups).toEqual(['Os meus elementos', 'Partilhados comigo']);
        expect(
            both.get('[data-testid="import-shared-group"]').text(),
        ).toContain(
            'Teste da colega · Português · partilhado por Colega Fictícia',
        );
    });

    it('copia a estrutura partilhada, lê as notas pela partilha e envia de onde veio', async () => {
        const fetchMock = replyWith({ q3: 'Critério da colega' });
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mountForm({
            importableInstruments: [own],
            sharedInstruments: [shared],
        });

        await wrapper
            .get('[data-testid="import-select"]')
            .setValue('partilha:share-1');
        expect(wrapper.get('[data-testid="import-apply"]').text()).toBe(
            'Copiar para esta turma',
        );
        expect(
            wrapper.get('[data-testid="import-shared-help"]').text(),
        ).toContain('nenhum dado de alunos');
        await button(wrapper, 'Copiar para esta turma').trigger('click');

        expect(fetchMock.mock.calls[0][0]).toBe(
            '/classes/class-a/instruments/create/shared/share-1/notes',
        );
        await flushPromises();
        expect(
            (wrapper.get('#quick-title').element as HTMLInputElement).value,
        ).toBe('Teste da colega');

        await wrapper.get('form').trigger('submit');
        expect(inertia.submit).toHaveBeenCalledTimes(1);
        expect(inertia.payload?.shared_source).toBe('share-1');
        const items = inertia.payload?.items as Array<{
            code: string;
            label: string;
            criterion_note: string;
        }>;
        expect(items.map((row) => row.label)).toEqual([
            'Conteúdo 3',
            'Conteúdo 4',
        ]);
        expect(items[0].criterion_note).toBe('Critério da colega');
    });

    it('uma importação dos meus elementos não envia partilha nenhuma, mesmo depois de uma partilhada', async () => {
        vi.stubGlobal('fetch', replyWith({}));
        const wrapper = mountForm({
            importableInstruments: [own],
            sharedInstruments: [shared],
        });

        await wrapper
            .get('[data-testid="import-select"]')
            .setValue('partilha:share-1');
        await button(wrapper, 'Copiar para esta turma').trigger('click');
        await flushPromises();
        await wrapper.get('[data-testid="import-select"]').setValue('own-1');
        await button(wrapper, 'Importar questões').trigger('click');
        await flushPromises();

        await wrapper.get('form').trigger('submit');
        expect(inertia.payload).not.toBeNull();
        expect(inertia.payload).not.toHaveProperty('shared_source');
    });
    it('na criação avançada também avisa quando há questões sem domínio nesta turma', async () => {
        vi.stubGlobal('fetch', replyWith({}));
        const withoutDomain = {
            ...shared,
            items: [
                { ...item(3, false, 'Q1'), domains: [] },
                item(4, false, 'Q2'),
            ],
        };
        const wrapper = mountForm({
            importableInstruments: [],
            sharedInstruments: [withoutDomain],
        });

        await button(wrapper, 'Criação avançada').trigger('click');
        await wrapper
            .get('[data-testid="import-select"]')
            .setValue('partilha:share-1');
        await button(wrapper, 'Copiar para esta turma').trigger('click');
        await flushPromises();

        expect(wrapper.get('[data-testid="import-note"]').text()).toContain(
            'Algumas questões avaliavam domínios que esta turma não tem',
        );
    });

    it('chegando de «Copiar para esta turma» (?partilha=), aplica a importação logo, sem gravar nada', async () => {
        const fetchMock = replyWith({ q3: 'Critério da colega' });
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mountForm({
            importableInstruments: [own],
            sharedInstruments: [shared],
            preselectedShare: 'share-1',
        });
        await flushPromises();

        // Já importado: título, questões e critérios, sem clicar outra vez em «Copiar para esta turma».
        expect(
            (wrapper.get('#quick-title').element as HTMLInputElement).value,
        ).toBe('Teste da colega');
        expect(fetchMock.mock.calls[0][0]).toBe(
            '/classes/class-a/instruments/create/shared/share-1/notes',
        );
        // Nada gravado até o professor submeter.
        expect(inertia.submit).not.toHaveBeenCalled();
    });

    it('sem ?partilha= nada se importa sozinho', async () => {
        const fetchMock = replyWith({});
        vi.stubGlobal('fetch', fetchMock);
        const wrapper = mountForm({
            importableInstruments: [own],
            sharedInstruments: [shared],
        });
        await flushPromises();

        expect(fetchMock).not.toHaveBeenCalled();
        expect(
            (wrapper.get('#quick-title').element as HTMLInputElement).value,
        ).toBe('');
    });
});

describe('InstrumentForm — a importação mantém os grupos', () => {
    beforeEach(() => {
        inertia.submit.mockReset();
        inertia.payload = null;
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    const grouped = {
        ...own,
        ulid: 'own-grouped',
        title: 'Teste com a Escrita por parâmetros',
        groups: [{ label: 'Leitura' }, { label: 'Escrita' }],
        items: [
            { ...item(1), group_index: 0 },
            { ...item(2, false, 'P1'), points_possible: 30, group_index: 1 },
            { ...item(3, false, 'P2'), points_possible: 20, group_index: 1 },
        ],
    };

    it('copia os grupos da fonte (nome, ordem e questões de cada um) e segue para a criação avançada', async () => {
        vi.stubGlobal('fetch', replyWith({}));
        const wrapper = mountForm({ importableInstruments: [grouped] });

        await wrapper.get('[data-testid="import-select"]').setValue('own-grouped');
        await button(wrapper, 'Importar questões').trigger('click');
        await flushPromises();

        expect(wrapper.get('[data-testid="import-note"]').text()).toContain('Importado com os grupos do original');

        await wrapper.get('form').trigger('submit');
        expect(inertia.submit).toHaveBeenCalledTimes(1);
        expect(inertia.payload?.groups).toEqual([{ label: 'Leitura' }, { label: 'Escrita' }]);
        const items = inertia.payload?.items as Array<{ code: string; group_index: number }>;
        expect(items.map((row) => [row.code, row.group_index])).toEqual([
            ['Q1', 0],
            ['P1', 1],
            ['P2', 1],
        ]);
    });

    it('uma fonte sem grupos continua num só grupo sem nome', async () => {
        vi.stubGlobal('fetch', replyWith({}));
        const wrapper = mountForm({ importableInstruments: [own] });

        await wrapper.get('[data-testid="import-select"]').setValue('own-1');
        await button(wrapper, 'Importar questões').trigger('click');
        await flushPromises();

        await wrapper.get('form').trigger('submit');
        expect(inertia.payload?.groups).toEqual([{ label: null }]);
        const items = inertia.payload?.items as Array<{ group_index: number }>;
        expect(items.map((row) => row.group_index)).toEqual([0, 0]);
    });
});
