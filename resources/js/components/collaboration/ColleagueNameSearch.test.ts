import { flushPromises, mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reactive } from 'vue';
import type { FoundColleague } from '@/lib/colleagueSearch';
import ColleagueDiscoverySettings from './ColleagueDiscoverySettings.vue';
import ColleagueNameSearch from './ColleagueNameSearch.vue';

/**
 * Procurar um colega pelo nome e a autorização para ser encontrado: só ao submeter, o estado vazio
 * honesto, o convite a partir do resultado e a pré-visualização do que os outros veem.
 */
type Form = Record<string, unknown> & {
    post: ReturnType<typeof vi.fn>;
    errors: Record<string, string>;
};

const mocks = vi.hoisted(() => ({ forms: [] as unknown[] }));

vi.mock('@inertiajs/vue3', () => ({
    useForm: (data: Record<string, unknown>) => {
        const form = reactive({
            ...data,
            errors: {},
            processing: false,
            post: vi.fn(),
            reset: vi.fn(),
            clearErrors: vi.fn(),
        });
        mocks.forms.push(form);

        return form;
    },
}));

const lastForm = (): Form => mocks.forms[mocks.forms.length - 1] as Form;

function person(overrides: Partial<FoundColleague> = {}): FoundColleague {
    return {
        reference: 'ref-1',
        name: 'Maria Fictícia',
        info: 'Português, 3.º ciclo',
        status: 'available',
        available_from: null,
        ...overrides,
    };
}

function respond(body: unknown, status = 200) {
    const fetchMock = vi.fn().mockResolvedValue({
        ok: status < 400,
        status,
        json: () => Promise.resolve(body),
    });
    vi.stubGlobal('fetch', fetchMock);

    return fetchMock;
}

async function searched(body: unknown, status = 200) {
    const fetchMock = respond(body, status);
    const wrapper = mount(ColleagueNameSearch, {
        props: { minLetters: 3, introductionMax: 140, dataNotice: 'AVISO' },
    });
    await wrapper.get('[data-testid="name-search-input"]').setValue('Maria');
    expect(fetchMock).not.toHaveBeenCalled();
    await wrapper.get('form').trigger('submit');
    await flushPromises();

    return { wrapper, fetchMock };
}

describe('collaboration/ColleagueNameSearch', () => {
    beforeEach(() => {
        mocks.forms.length = 0;
    });

    it('searches only on submit, by POST, with the name in the body', async () => {
        const { fetchMock } = await searched({ results: [], more: false });

        expect(fetchMock).toHaveBeenCalledTimes(1);
        const [url, options] = fetchMock.mock.calls[0];
        expect(url).toBe('/colaboracao/colegas/pesquisa');
        expect(options.method).toBe('POST');
        expect(JSON.parse(options.body)).toEqual({ name: 'Maria' });
    });

    it('says honestly when nobody is found, and shows a refusal of the server as it came', async () => {
        const empty = await searched({ results: [], more: false });
        expect(
            empty.wrapper
                .get('[data-testid="name-search-empty"]')
                .text()
                .replace(/\s+/g, ' '),
        ).toBe(
            'Não encontrámos ninguém com esse nome. Só aparecem professores que autorizaram ser encontrados; pode convidar por email ou com um código.',
        );

        const refused = await searched(
            { errors: { name: ['Fez muitas pesquisas seguidas.'] } },
            422,
        );
        expect(refused.wrapper.text()).toContain(
            'Fez muitas pesquisas seguidas.',
        );
        expect(
            refused.wrapper.find('[data-testid="name-search-empty"]').exists(),
        ).toBe(false);
    });

    it('never says how many there are, and asks for a fuller name', async () => {
        const { wrapper } = await searched({ results: [person()], more: true });

        expect(wrapper.get('[data-testid="name-search-more"]').text()).toBe(
            'Há mais resultados. Escreva o nome mais completo.',
        );
    });

    it('invites from a result and then shows it as invited', async () => {
        const { wrapper } = await searched({
            results: [
                person({ name: 'Outra', reference: 'ref-0' }),
                person(),
            ],
            more: false,
        });

        const button = wrapper.findAll('[data-testid="name-search-invite"]')[1];
        expect(button.attributes('aria-label')).toBe(
            'Convidar Maria Fictícia, Português, 3.º ciclo',
        );
        await button.trigger('click');
        await wrapper
            .get('[data-testid="name-search-introduction"]')
            .setValue('Olá');
        await wrapper
            .get('[data-testid="name-search-invite-form"]')
            .trigger('submit');

        const form = lastForm();
        expect(form.reference).toBe('ref-1');
        expect(form.introduction).toBe('Olá');
        const [url, options] = form.post.mock.calls[0];
        expect(url).toBe('/colaboracao/colegas/convites/pessoa');
        options.onSuccess();
        await flushPromises();

        const row = wrapper.findAll('[data-testid="name-search-result"]')[1];
        expect(row.text()).toContain('Convite enviado');
        expect(row.find('button').exists()).toBe(false);
    });

    it('offers no invitation where there is nothing to invite, and warns about equal names', async () => {
        const { wrapper } = await searched({
            results: [
                person({ status: 'colleague', reference: null, info: null }),
                person({ status: 'invited', reference: null, info: null }),
                person({
                    status: 'waiting',
                    reference: null,
                    available_from: '2026-11-28',
                }),
            ],
            more: false,
        });

        expect(wrapper.find('[data-testid="name-search-invite"]').exists()).toBe(
            false,
        );
        expect(wrapper.text()).toContain('Já colaboram');
        expect(wrapper.text()).toContain('Convite enviado');
        expect(wrapper.text()).toContain('Pode voltar a convidar a partir de');
        expect(
            wrapper.find('[data-testid="name-search-ambiguous"]').exists(),
        ).toBe(true);
    });
});

describe('collaboration/ColleagueDiscoverySettings', () => {
    const settings = {
        name: 'Maria Fictícia',
        findable: false,
        professionalInfo: null,
        professionalInfoMax: 80,
        acceptsInvitations: true,
    };

    it('starts off and shows exactly what others see when switched on', async () => {
        const wrapper = mount(ColleagueDiscoverySettings, { props: settings });
        const box = wrapper.get('[data-testid="discovery-findable"]');

        expect((box.element as HTMLInputElement).checked).toBe(false);
        expect(wrapper.find('[data-testid="discovery-preview"]').exists()).toBe(
            false,
        );
        expect(wrapper.text().replace(/\s+/g, ' ')).toContain(
            'Nunca vê o seu email, contactos, turmas ou alunos.',
        );

        await box.setValue(true);
        await wrapper
            .get('[data-testid="discovery-info"]')
            .setValue('  Português,  3.º ciclo ');
        expect(wrapper.get('[data-testid="discovery-preview"]').text()).toBe(
            'Maria FictíciaPortuguês, 3.º ciclo',
        );
    });

    it('says why a person who refuses invitations still does not appear', () => {
        const wrapper = mount(ColleagueDiscoverySettings, {
            props: { ...settings, findable: true, acceptsInvitations: false },
        });

        expect(
            wrapper
                .find('[data-testid="discovery-needs-invitations"]')
                .exists(),
        ).toBe(true);
    });
});
