import { mount } from '@vue/test-utils';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick, reactive } from 'vue';
import Index from './Index.vue';

const puts = vi.hoisted(
    () => [] as { url: string; data: Record<string, unknown> }[],
);
const posts = vi.hoisted(
    () =>
        [] as {
            url: string;
            data: Record<string, unknown>;
            options?: { onSuccess?: () => void };
        }[],
);
const pageProps = vi.hoisted(() => ({
    current: {} as Record<string, unknown>,
}));

vi.mock('@inertiajs/vue3', () => ({
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        props: { href: { type: String, default: '' } },
        setup:
            (props, { slots }) =>
            () =>
                h('a', { href: props.href }, slots.default?.()),
    }),
    usePage: () => ({ url: '/superior', props: pageProps.current }),
    // Reativo, como o do Inertia: o que um botão escreve no formulário vê-se no campo.
    useForm: (data: Record<string, unknown>) =>
        reactive({
            ...data,
            errors: {},
            processing: false,
            reset: vi.fn(),
            clearErrors: vi.fn(),
            post(url: string, options?: { onSuccess?: () => void }) {
                posts.push({ url, data: { ...this }, options });
            },
            put(url: string) {
                puts.push({ url, data: { ...this } });
            },
        }),
}));

const year = {
    ulid: 'y1',
    label: '2026/2027',
    starts_on: '2026-09-01',
    ends_on: '2027-07-31',
    institution_name: null,
    units: [
        {
            ulid: 'u1',
            name: 'Unidade Teste',
            code: 'UT1',
            label: '1.º semestre',
            students_count: 2,
            has_regime: false,
        },
    ],
};

const suggestion = {
    label: '2026/2027',
    starts_on: '2026-09-01',
    ends_on: '2027-08-31',
    institution_name: null,
};

describe('higher-education/Index', () => {
    beforeEach(() => {
        pageProps.current = {};
        posts.length = 0;
        document.body.innerHTML = '';
    });

    it('sem anos guia: criar o ano, depois a unidade', () => {
        const wrapper = mount(Index, {
            props: { years: [], subjects: [], canCreate: true },
        });

        expect(wrapper.text()).not.toContain('Experimental');
        expect(wrapper.get('[data-test="first-year"]').text()).toContain(
            'Criar o ano letivo',
        );
        // Decisão de 23/12: o aviso uniforme, texto exato.
        expect(wrapper.get('[data-test="pauta-notice"]').text()).toBe(
            'Documento de apoio à avaliação. Não substitui a pauta oficial da instituição.',
        );
    });

    it('mostra as unidades com «Regime por definir» e a ligação à UC', () => {
        const wrapper = mount(Index, {
            props: { years: [year], subjects: [], canCreate: true },
        });

        expect(wrapper.text()).toContain('Regime por definir');
        expect(wrapper.text()).toContain('2 estudantes');
        expect(wrapper.get('a[href="/superior/unidades/u1"]').text()).toContain(
            'Unidade Teste',
        );
    });

    it('nos anos letivos corrige-se um ano já criado, com o que lá está', async () => {
        const wrapper = mount(Index, {
            props: {
                years: [year],
                subjects: [],
                canCreate: true,
                view: 'anos',
            },
            attachTo: document.body,
        });

        await wrapper.get('[data-test="edit-year-y1"]').trigger('click');

        expect(document.body.textContent).toContain('Editar ano letivo');
        document.body
            .querySelector('[role="dialog"] form')!
            .dispatchEvent(new Event('submit'));

        expect(puts.at(-1)?.url).toBe('/superior/anos/y1');
        expect(puts.at(-1)?.data.label).toBe('2026/2027');
        expect(puts.at(-1)?.data.starts_on).toBe('2026-09-01');
        wrapper.unmount();
    });
    it('o primeiro ano abre com a sugestão e, criado, segue logo para a primeira unidade curricular', async () => {
        const wrapper = mount(Index, {
            props: {
                years: [],
                subjects: [],
                canCreate: true,
                yearSuggestion: suggestion,
            },
            attachTo: document.body,
        });

        await wrapper.get('[data-test="first-year"]').trigger('click');
        expect(
            document.querySelector<HTMLInputElement>('#year-label')?.value,
        ).toBe('2026/2027');
        expect(
            document.querySelector<HTMLInputElement>('#year-start')?.value,
        ).toBe('2026-09-01');
        expect(
            document.querySelector('[data-test="year-suggestion-hint"]')
                ?.textContent,
        ).toContain('Confirme-as com o calendário da instituição');

        document
            .querySelector('[role="dialog"] form')!
            .dispatchEvent(new Event('submit'));
        expect(posts.at(-1)?.url).toBe('/superior/anos');
        expect(posts.at(-1)?.data.ends_on).toBe('2027-08-31');

        // O servidor responde com o ano criado: abre-se a primeira unidade curricular, nesse ano.
        await wrapper.setProps({ years: [{ ...year, units: [] }] });
        posts.at(-1)?.options?.onSuccess?.();
        await nextTick();
        await nextTick();

        expect(document.body.textContent).toContain(
            'Agora, a primeira unidade curricular',
        );
        expect(
            document.querySelector('[data-test="unit-dialog-description"]')
                ?.textContent,
        ).toContain('O ano letivo 2026/2027 está criado.');
        expect(
            document.querySelector<HTMLSelectElement>('#unit-year')?.value,
        ).toBe('y1');
        // O ano já vem escolhido: o cursor está no nome da unidade curricular.
        await vi.waitFor(() =>
            expect(document.activeElement?.id).toBe('unit-name'),
        );
        wrapper.unmount();
    });

    it('«Nova unidade curricular», no topo, abre já no ano mais recente', async () => {
        const wrapper = mount(Index, {
            props: { years: [year], subjects: [], canCreate: true },
            attachTo: document.body,
        });

        await wrapper.get('[data-test="new-unit"]').trigger('click');

        expect(
            document.querySelector<HTMLSelectElement>('#unit-year')?.value,
        ).toBe('y1');
        wrapper.unmount();
    });

    it('a edição escolhe-se com um toque: 1.º semestre, 2.º semestre ou anual', async () => {
        const wrapper = mount(Index, {
            props: {
                years: [{ ...year, units: [] }],
                subjects: [],
                canCreate: true,
            },
            attachTo: document.body,
        });

        // Um ano sem unidades oferece logo a primeira, sem ir ao topo da página.
        await wrapper.get('[data-test="first-unit-y1"]').trigger('click');
        document
            .querySelector<HTMLButtonElement>(
                '[data-test="edition-2.º semestre"]',
            )!
            .click();
        await nextTick();

        expect(
            document.querySelector<HTMLInputElement>('#unit-label')?.value,
        ).toBe('2.º semestre');
        expect(
            document
                .querySelector('[data-test="edition-2.º semestre"]')
                ?.getAttribute('aria-pressed'),
        ).toBe('true');

        // Outra sugestão troca a sugestão; texto próprio nunca se perde, acrescenta-se.
        document
            .querySelector<HTMLButtonElement>(
                '[data-test="edition-1.º semestre"]',
            )!
            .click();
        await nextTick();
        const input = document.querySelector<HTMLInputElement>('#unit-label')!;
        expect(input.value).toBe('1.º semestre');
        input.value = 'Turma A';
        input.dispatchEvent(new Event('input'));
        await nextTick();
        document
            .querySelector<HTMLButtonElement>('[data-test="edition-Anual"]')!
            .click();
        await nextTick();
        expect(input.value).toBe('Turma A, Anual');

        // Outra sugestão substitui a anterior, sem se acumularem, e o «premido» acompanha.
        document
            .querySelector<HTMLButtonElement>(
                '[data-test="edition-1.º semestre"]',
            )!
            .click();
        await nextTick();
        expect(input.value).toBe('Turma A, 1.º semestre');
        expect(
            document
                .querySelector('[data-test="edition-1.º semestre"]')
                ?.getAttribute('aria-pressed'),
        ).toBe('true');
        expect(
            document
                .querySelector('[data-test="edition-Anual"]')
                ?.getAttribute('aria-pressed'),
        ).toBe('false');

        // Acima dos 64 caracteres não se muda nada: cortar perdia texto.
        const long =
            'Turma do mestrado integrado em engenharia, horário pós-laboral';
        input.value = long;
        input.dispatchEvent(new Event('input'));
        await nextTick();
        document
            .querySelector<HTMLButtonElement>(
                '[data-test="edition-2.º semestre"]',
            )!
            .click();
        await nextTick();
        expect(input.value).toBe(long);
        wrapper.unmount();
    });

    it('com a instituição do ano anterior pré-preenchida, a nota di-lo', async () => {
        const wrapper = mount(Index, {
            props: {
                years: [],
                subjects: [],
                canCreate: true,
                yearSuggestion: {
                    ...suggestion,
                    institution_name: 'Instituição Fictícia',
                },
            },
            attachTo: document.body,
        });

        await wrapper.get('[data-test="first-year"]').trigger('click');

        expect(
            document.querySelector<HTMLInputElement>('#year-institution')
                ?.value,
        ).toBe('Instituição Fictícia');
        expect(
            document.querySelector('[data-test="year-suggestion-hint"]')
                ?.textContent,
        ).toContain('a instituição é a do ano anterior');
        wrapper.unmount();
    });

    it('sem a autenticação em dois passos, o primeiro passo é ativá-la, e não um formulário que não grava', () => {
        pageProps.current = {
            higherExperiment: {
                twoFactorRequired: true,
                conditionsPending: false,
            },
        };
        const wrapper = mount(Index, {
            props: { years: [], subjects: [], canCreate: true },
        });

        expect(
            wrapper.get('[data-test="first-unlock"]').attributes('href'),
        ).toBe('/settings/security');
        expect(wrapper.find('[data-test="first-year"]').exists()).toBe(false);
        // Depois da 2FA podem vir as condições: o percurso di-lo.
        expect(
            wrapper.get('[data-test="first-step-conditions"]').text(),
        ).toContain('Aceitar as condições');
        // O cabeçalho não oferece um «Novo ano letivo» que não grava: o desbloqueio é o primeiro botão
        // (a faixa de cima só tem a ligação no meio do texto).
        expect(wrapper.find('[data-test="new-year"]').exists()).toBe(false);
        expect(
            wrapper.findAll('[data-slot="button"]')[0].attributes('data-test'),
        ).toBe('first-unlock');
    });

    it('em acesso técnico sem 2FA, o primeiro passo não aponta para a Segurança, que é recusada', () => {
        pageProps.current = {
            impersonating: { name: 'Docente Fictícia' },
            higherExperiment: {
                twoFactorRequired: true,
                conditionsPending: false,
            },
        };
        const wrapper = mount(Index, {
            props: { years: [], subjects: [], canCreate: true },
        });

        expect(wrapper.find('[data-test="first-unlock"]').exists()).toBe(false);
        expect(wrapper.get('[data-test="first-step-unlock"]').text()).toContain(
            'Em acesso técnico só se pode consultar.',
        );
    });

    it('com as condições por aceitar, o primeiro passo leva às condições', () => {
        pageProps.current = {
            higherExperiment: {
                twoFactorRequired: false,
                conditionsPending: true,
            },
        };
        const wrapper = mount(Index, {
            props: { years: [], subjects: [], canCreate: true },
        });

        expect(
            wrapper.get('[data-test="first-unlock"]').attributes('href'),
        ).toBe('/superior/condicoes');
        expect(wrapper.get('[data-test="first-unlock"]').text()).toBe(
            'Ler e aceitar as condições',
        );
    });

    it('quem não pode criar não fica com um passo a passo sem saída', () => {
        const wrapper = mount(Index, {
            props: { years: [], subjects: [], canCreate: false },
        });

        expect(wrapper.find('[data-test="first-steps"]').exists()).toBe(false);
        expect(wrapper.text()).toContain(
            'Quando houver um ano letivo com unidades curriculares em que leciona, aparecem aqui.',
        );
    });
});
