import { flushPromises, mount } from '@vue/test-utils';
import type { VueWrapper } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import { resetUnsavedFormsForTests } from '@/composables/useUnsavedForms';
import type { InertiaFake } from '@/testing/inertiaFake';
import Grid from './Grid.vue';

/**
 * RETIRAR UMA PARTILHA ENTRE CONTAS A PARTIR DA GRELHA (reverificação de usabilidade da #539).
 *
 * O diálogo «Partilhar» grava pela fila da página (queuePageWrite). Com o pedido na fila, a grelha
 * tem «trabalho por gravar», e a guarda de saída só deixa passar os pedidos da própria página
 * (`/instruments/{ulid}/…`). Retirar por `/colaboracao/materiais/{share}/retirar` ficava travado à
 * espera de si próprio: nenhum POST saía e o botão ficava desativado. Retira-se agora debaixo do
 * elemento, como a partilha na escola.
 */

type Options = {
    onSuccess?: (page: unknown) => void;
    onError?: (errors: Record<string, string>) => void;
    onFinish?: () => void;
};

const inertia = vi.hoisted(() => ({
    fake: null as unknown,
    posts: [] as Array<{ url: string; data: unknown; options: Options }>,
    page: {
        props: {
            auth: {
                user: { id: 17 },
                organization: { ulid: 'organization-a' },
            },
        },
    },
}));

vi.mock('@inertiajs/vue3', async () => {
    const { createInertiaFake } = await import('@/testing/inertiaFake');
    const fake = createInertiaFake();

    inertia.fake = fake;

    return {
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
        router: {
            on: fake.router.on,
            visit: fake.router.visit,
            // Como no Inertia: cada pedido passa pelo `before`; um prevenido não sai.
            post: (url: string, data: unknown, options: Options) => {
                if (fake.fireBefore('post', url, { data })) {
                    inertia.posts.push({ url, data, options });
                }
            },
            put: vi.fn(),
            delete: vi.fn(),
            reload: (options: Options) => {
                options.onFinish?.();
            },
        },
        useForm: () => ({
            reason: '',
            errors: {},
            processing: false,
            reset: vi.fn(),
            clearErrors: vi.fn(),
            post: vi.fn(),
        }),
        usePage: () => inertia.page,
    };
});

function fake(): InertiaFake {
    return inertia.fake as InertiaFake;
}

const item = {
    id: 31,
    code: 'Q1',
    label: 'Questão 1',
    points_possible: 20,
    is_bonus: false,
    domains: [{ domain_id: 4, name: 'Conhecimento', percent: 100 }],
};

function props() {
    return {
        instrument: {
            ulid: 'instrument-a',
            title: 'Teste',
            applied_on: '2026-08-24',
            status_label: 'Em correção',
            is_completed: false,
            can_complete: false,
            pending_count: 1,
            applicable_count: 1,
            completed_count: 0,
            completed_at: null,
            pending_students: ['Aluno Teste'],
            status: 'applied',
            cancellation_reason: null,
            total_points: 20,
            class_label: '7.º A',
            class_ulid: 'class-a',
            period: '1.º período',
        },
        items: [item],
        students: [
            {
                enrollment_id: 11,
                name: 'Aluno Teste',
                photo_url: null,
                class_number: 1,
                enrolled_on: '2026-01-01',
                is_late_entry: false,
                joined_after_instrument: false,
            },
        ],
        scores: [
            {
                enrollment_id: 11,
                instrument_item_id: 31,
                result_state: 'pending',
                points_earned: null,
                state_reason: null,
                lock_version: 7,
            },
        ],
        states: [
            {
                value: 'pending',
                label: 'Por avaliar',
                carries_value: false,
                resolves: false,
            },
            {
                value: 'assessed',
                label: 'Avaliado',
                carries_value: true,
                resolves: true,
            },
            {
                value: 'absent',
                label: 'Faltou',
                carries_value: false,
                resolves: true,
            },
        ],
        scaleBands: [
            {
                label: 'Insuficiente',
                band_min: '0',
                band_max: '49.4',
                sequence: 1,
                is_negative: true,
            },
            {
                label: 'Suficiente',
                band_min: '49.5',
                band_max: '100',
                sequence: 2,
                is_negative: false,
            },
        ],
        official: {
            status: 'official' as 'official' | 'provisional',
            label: 'Desempenho por domínio',
            threshold: '49.5' as string | null,
            domains: [{ key: 'd4', id: 4, name: 'Conhecimento' }],
            students: {
                11: {
                    status: 'classified',
                    status_label: 'Classificado',
                    global: {
                        value: '72.4',
                        value_precise: null as string | null,
                        exact: '72.399123',
                        band: {
                            key: 'suf',
                            code: 'Suf',
                            label: 'Suficiente',
                            sequence: 2,
                            is_negative: false,
                        },
                        below_threshold: false,
                        is_partial: false,
                    },
                    weighted: {
                        value: '72.4',
                        value_precise: null as string | null,
                        exact: '72.399123',
                        band: {
                            key: 'suf',
                            code: 'Suf',
                            label: 'Suficiente',
                            sequence: 2,
                            is_negative: false,
                        },
                        below_threshold: false,
                        is_partial: false,
                    },
                    domains: {
                        d4: {
                            value: '72.4',
                            value_precise: null as string | null,
                            exact: '72.399123',
                            band: {
                                key: 'suf',
                                code: 'Suf',
                                label: 'Suficiente',
                                sequence: 2,
                                is_negative: false,
                            },
                            below_threshold: false,
                            is_partial: false,
                        },
                    },
                },
            },
        },
    };
}

const accountSharing = {
    message_max: 500,
    shares: [
        {
            ulid: 'S1',
            title: 'Teste',
            status: 'pending' as const,
            status_label: 'À espera de resposta',
            recipient: 'colega@example.test',
            sent_on: '2026-10-15',
            can_revoke: true,
            waiting_until: '2026-10-29',
            revoke_repeat_from: '2026-11-28',
        },
    ],
};

function body(testid: string): HTMLElement | null {
    return document.body.querySelector(`[data-testid="${testid}"]`);
}

describe('instruments/Grid — retirar uma partilha com outra conta', () => {
    let wrapper: VueWrapper;

    beforeEach(() => {
        resetUnsavedFormsForTests();
        fake().reset();
        inertia.posts.length = 0;
        localStorage.clear();
        Object.defineProperty(navigator, 'onLine', {
            configurable: true,
            value: true,
        });
        wrapper = mount(Grid, {
            props: {
                ...props(),
                accountSharingSummary: { count: 1 },
                accountSharing,
            },
            attachTo: document.body,
        });
    });

    afterEach(() => {
        wrapper.unmount();
        document.body.innerHTML = '';
        vi.restoreAllMocks();
    });

    it('o pedido sai pela fila da página, debaixo do elemento, e o diálogo volta a ficar livre', async () => {
        await wrapper.get('[data-testid="share-instrument"]').trigger('click');
        await flushPromises();

        (body('account-share-revoke') as HTMLButtonElement).click();
        await flushPromises();
        (
            body('account-share-revoke-confirm-confirm') as HTMLButtonElement
        ).click();
        await flushPromises();

        // Com o próprio pedido na fila (trabalho por gravar), a guarda deixa-o passar.
        expect(inertia.posts.map((post) => post.url)).toEqual([
            '/instruments/instrument-a/partilhas-externas/S1/retirar',
        ]);

        inertia.posts[0].options.onSuccess?.({});
        inertia.posts[0].options.onFinish?.();
        await flushPromises();
        await nextTick();

        // A fila esvaziou: nada fica «por gravar» e uma saída segue sem perguntas.
        expect(fake().router.visit('/classes/class-a')).toBe(true);
    });

    it('com uma nota por gravar, a guarda deixa passar o retirar do elemento e trava o de Materiais', async () => {
        await wrapper.get('input[data-cell="0-0"]').setValue('13');

        expect(
            fake().fireBefore(
                'post',
                '/instruments/instrument-a/partilhas-externas/S1/retirar',
            ),
        ).toBe(true);
        expect(
            fake().fireBefore('post', '/colaboracao/materiais/S1/retirar'),
        ).toBe(false);
    });

    it('os outros gestos do diálogo também saem: pré-visualizar (fetch) e enviar, pela mesma fila', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({
                ok: true,
                status: 200,
                json: async () => ({
                    content: {
                        title: 'Teste',
                        subject_label: null,
                        total_points: 20,
                        allow_bonus: false,
                        items: [],
                    },
                    warnings: [],
                    snapshot_hash: 'a'.repeat(64),
                }),
            })),
        );
        await wrapper.get('[data-testid="share-instrument"]').trigger('click');
        await flushPromises();

        const email = body('account-share-email') as HTMLInputElement;
        email.value = 'outra@example.test';
        email.dispatchEvent(new Event('input'));
        await flushPromises();
        (body('account-share-preview') as HTMLButtonElement).click();
        await flushPromises();
        (body('account-share-send') as HTMLButtonElement).click();
        await flushPromises();

        expect(inertia.posts.map((post) => post.url)).toEqual([
            '/instruments/instrument-a/partilhas-externas',
        ]);
        vi.unstubAllGlobals();
    });
});
