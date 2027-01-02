import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defineComponent, h, nextTick } from 'vue';
import { runStorageKey } from '@/classroom/preferences';
import { resetProjectionConfirmations } from '@/classroom/privacy';
import Index from './Index.vue';

const { playSound, teacher } = vi.hoisted(() => ({
    playSound: vi.fn(() => Promise.resolve(true)),
    teacher: {
        name: 'Docente Fictício',
        email: 'docente.ficticio@example.test',
    },
}));

vi.mock('@/classroom/sound', async (original) => ({
    ...((await original()) as Record<string, unknown>),
    playSound,
}));

vi.mock('@inertiajs/vue3', () => ({
    // Sessão iniciada: nada disto pode chegar ao ecrã projetado.
    usePage: () => ({ props: { auth: { user: teacher } } }),
    Head: defineComponent({ setup: () => () => null }),
    Link: defineComponent({
        inheritAttrs: false,
        setup:
            (_, { attrs, slots }) =>
            () =>
                h('a', attrs, slots.default?.()),
    }),
}));

const context = {
    lesson_ulid: '01JTEST',
    class_label: '7.º B',
    subject: 'Português',
    lesson_number: 42,
    date_label: 'hoje',
    ends_at: null,
    summary: 'Leitura orientada.',
    homework: null,
    lesson_url: '/lessons/01JTEST',
};

beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
    playSound.mockClear();
});
afterEach(() => {
    document.body.innerHTML = '';
});

describe('classroom/Index', () => {
    it(
        'sem aula diz como chegar ao sumário e ao TPC; com aula não diz nada',
        { timeout: 20_000 },
        async () => {
            const without = mount(Index, {
                props: { context: null, storage_scope: 'scope' },
                attachTo: document.body,
            });

            await nextTick();
            expect(
                without.find('[data-test="classroom-no-lesson-hint"]').text(),
            ).toBe(
                'Para mostrar o sumário e o TPC, abra a Sala de Aula a partir da página da aula.',
            );
            without.unmount();

            const withContext = mount(Index, {
                props: { context, storage_scope: 'scope' },
                attachTo: document.body,
            });

            await nextTick();
            expect(
                withContext
                    .find('[data-test="classroom-no-lesson-hint"]')
                    .exists(),
            ).toBe(false);
        },
    );

    // O primeiro mount arranca a frio (o palco e os diálogos): com a suite em paralelo passa dos 5 s.
    it(
        'shows the lesson context and the summary only with a context',
        { timeout: 20_000 },
        async () => {
            const withContext = mount(Index, {
                props: { context, storage_scope: 'scope' },
                attachTo: document.body,
            });

            await nextTick();
            expect(
                withContext.find('[data-test="classroom-context"]').text(),
            ).toBe('7.º B · Português · Aula n.º 42 · hoje');
            expect(
                withContext
                    .find('[data-test="classroom-project-summary"]')
                    .exists(),
            ).toBe(true);
            withContext.unmount();

            const without = mount(Index, {
                props: { context: null, storage_scope: 'scope' },
                attachTo: document.body,
            });

            await nextTick();
            expect(
                without.find('[data-test="classroom-context"]').exists(),
            ).toBe(false);
            expect(
                without
                    .find('[data-test="classroom-project-summary"]')
                    .exists(),
            ).toBe(false);
            without.unmount();
        },
    );

    it('starts a timer from the hub and keeps only a text-free reference in the tab', async () => {
        const wrapper = mount(Index, {
            props: { context: null, storage_scope: 'scope-x' },
            attachTo: document.body,
        });

        await nextTick();
        await wrapper.find('[data-test="classroom-quick-5"]').trigger('click');
        await nextTick();

        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).not.toBeNull();
        expect(sessionStorage.getItem(runStorageKey('scope-x'))).toContain(
            '"origin":"quick"',
        );
        // Nada da Sala de Aula fica no localStorage: o equipamento só se grava
        // quando muda.
        expect(localStorage.length).toBe(0);
        wrapper.unmount();
    });
});

describe('classroom/Index — texto livre com o que parece um dado pessoal', () => {
    afterEach(() => resetProjectionConfirmations());

    const flush = async () => {
        for (let index = 0; index < 4; index++) {
            await nextTick();
        }
    };

    it('o sumário com um contacto pergunta antes; recusar não projeta nada', async () => {
        const wrapper = mount(Index, {
            props: {
                context: {
                    ...context,
                    summary: 'Falar com o encarregado de educação.',
                },
                storage_scope: 'scope',
            },
            attachTo: document.body,
        });

        await flush();
        await wrapper
            .find('[data-test="classroom-project-summary"]')
            .trigger('click');
        await flush();

        const check = document.querySelector(
            '[data-test="classroom-projection-check"]',
        );

        expect(check).not.toBeNull();
        expect(check?.textContent).toContain('um contacto ou dado da família');
        expect(check?.textContent).not.toContain('Falar com');
        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).toBeNull();

        (
            document.querySelector(
                '[data-test="classroom-projection-cancel"]',
            ) as HTMLElement
        ).click();
        await flush();
        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).toBeNull();

        await wrapper
            .find('[data-test="classroom-project-summary"]')
            .trigger('click');
        await flush();
        (
            document.querySelector(
                '[data-test="classroom-projection-confirm"]',
            ) as HTMLElement
        ).click();
        await flush();
        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).not.toBeNull();
        wrapper.unmount();
    });

    it('um sumário normal projeta-se sem pergunta', async () => {
        const wrapper = mount(Index, {
            props: { context, storage_scope: 'scope' },
            attachTo: document.body,
        });

        await flush();
        await wrapper
            .find('[data-test="classroom-project-summary"]')
            .trigger('click');
        await flush();
        expect(
            document.querySelector('[data-test="classroom-projection-check"]'),
        ).toBeNull();
        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).not.toBeNull();
        wrapper.unmount();
    });

    it('as instruções de uma atividade mostram o aviso enquanto se escreve, sem impedir', async () => {
        const wrapper = mount(Index, {
            props: { context: null, storage_scope: 'scope' },
            attachTo: document.body,
        });

        await flush();
        expect(
            wrapper.find('[data-test="classroom-privacy-note"]').exists(),
        ).toBe(false);
        await wrapper
            .find('#classroom-activity-instructions')
            .setValue('O aluno Rui lê primeiro.');
        await flush();
        expect(
            wrapper.find('[data-test="classroom-privacy-note"]').text(),
        ).toContain('o que parece o nome de um aluno');
        await wrapper
            .find('[data-test="classroom-activity-name"]')
            .setValue('Leitura');
        await wrapper
            .find('[data-test="classroom-activity-once"]')
            .trigger('click');
        await wrapper.find('form').trigger('submit');
        await flush();
        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).not.toBeNull();
        wrapper.unmount();
    });
});

describe('classroom/Index — nada começa sozinho', () => {
    it('abrir a página não inicia nenhuma atividade; «Nenhuma» tira o destaque', async () => {
        const wrapper = mount(Index, {
            props: {
                context,
                storage_scope: 'scope-n',
                // As preferências vêm da conta (opção C).
                account: {
                    preferences: { inicial: 'nenhuma' },
                    revision: 1,
                    items: [],
                },
            },
            attachTo: document.body,
        });

        await nextTick();
        await nextTick();
        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).toBeNull();
        expect(wrapper.find('[data-test="classroom-initial"]').exists()).toBe(
            false,
        );
        wrapper.unmount();
    });
});

describe('classroom/Index — controlo explícito e ocultação imediata', () => {
    const flushAll = async () => {
        for (let index = 0; index < 4; index++) {
            await nextTick();
        }
    };

    async function reloadAfterStarting(
        withCurtain: boolean,
        {
            start = 'classroom-quick-5',
            pause = false,
            lesson = null as typeof context | null,
            ended = false,
            expired = false,
        } = {},
    ) {
        const first = mount(Index, {
            props: { context: lesson, storage_scope: 'scope-r' },
            attachTo: document.body,
        });

        await flushAll();
        await first.find(`[data-test="${start}"]`).trigger('click');
        await flushAll();

        if (pause) {
            (
                document.querySelector(
                    '[data-test="stage-toggle"]',
                ) as HTMLButtonElement
            ).click();
            await flushAll();
        }

        if (withCurtain) {
            document.dispatchEvent(
                new KeyboardEvent('keydown', {
                    key: '.',
                    ctrlKey: true,
                    bubbles: true,
                }),
            );
            await flushAll();
        }

        first.unmount();
        document.body.innerHTML = '';

        if (ended) {
            const key = 'lapispro.classroom.run.v2:scope-r';
            const stored = window.sessionStorage.getItem(key) ?? '';
            window.sessionStorage.setItem(
                key,
                stored.replace('"state":"running"', '"state":"ended"'),
            );
            expect(window.sessionStorage.getItem(key)).toContain(
                '"state":"ended"',
            );
        }

        if (expired) {
            // Continua guardado como «running», mas o fim já passou.
            const key = 'lapispro.classroom.run.v2:scope-r';
            const stored = window.sessionStorage.getItem(key) ?? '';
            const past = stored.replace(
                /"endAt":\d+/,
                `"endAt":${Date.now() - 1000}`,
            );
            expect(past).not.toBe(stored);
            window.sessionStorage.setItem(key, past);
        }

        const second = mount(Index, {
            props: { context: lesson, storage_scope: 'scope-r' },
            attachTo: document.body,
        });

        await flushAll();

        return second;
    }

    it('depois de recarregar, nada volta ao ecrã sem «Retomar»', async () => {
        const wrapper = await reloadAfterStarting(false);

        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).toBeNull();
        expect(wrapper.find('[data-test="classroom-restore"]').exists()).toBe(
            true,
        );

        await wrapper
            .find('[data-test="classroom-restore-resume"]')
            .trigger('click');
        await flushAll();
        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).not.toBeNull();
        wrapper.unmount();
    });

    it('a faixa não diz que a página foi recarregada (também serve a quem voltou à Sala)', async () => {
        const wrapper = await reloadAfterStarting(false);
        const strip = wrapper.find('[data-test="classroom-restore"]').text();

        expect(strip).toContain('Ficou a meio');
        expect(strip).toContain('a contagem continuou');
        expect(strip).not.toContain('recarregada');
        wrapper.unmount();
    });

    it('com o temporizador em pausa, a faixa não diz que a contagem continuou', async () => {
        const wrapper = await reloadAfterStarting(false, { pause: true });
        const strip = wrapper.find('[data-test="classroom-restore"]').text();

        expect(strip).toContain('Nada volta ao ecrã sem o seu gesto.');
        expect(strip).not.toContain('a contagem continuou');
        wrapper.unmount();
    });

    it('com o temporizador terminado, a faixa não diz que a contagem continuou', async () => {
        const wrapper = await reloadAfterStarting(false, { ended: true });
        const strip = wrapper.find('[data-test="classroom-restore"]').text();

        expect(strip).toContain('Nada volta ao ecrã sem o seu gesto.');
        expect(strip).not.toContain('a contagem continuou');
        wrapper.unmount();
    });

    it('com o temporizador expirado fora da Sala, a faixa não diz que a contagem continuou', async () => {
        const wrapper = await reloadAfterStarting(false, { expired: true });
        const strip = wrapper.find('[data-test="classroom-restore"]').text();

        expect(strip).toContain('Nada volta ao ecrã sem o seu gesto.');
        expect(strip).not.toContain('a contagem continuou');
        wrapper.unmount();
    });

    it('sem contagem (o sumário), a faixa não fala em contagem', async () => {
        const wrapper = await reloadAfterStarting(false, {
            start: 'classroom-project-summary',
            lesson: context,
        });
        const strip = wrapper.find('[data-test="classroom-restore"]').text();

        expect(strip).toContain('Nada volta ao ecrã sem o seu gesto.');
        expect(strip).not.toContain('a contagem continuou');
        wrapper.unmount();
    });

    it('«Descartar» esquece a sessão', async () => {
        const wrapper = await reloadAfterStarting(false);

        await wrapper
            .find('[data-test="classroom-restore-discard"]')
            .trigger('click');
        await flushAll();
        expect(wrapper.find('[data-test="classroom-restore"]').exists()).toBe(
            false,
        );
        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).toBeNull();
        wrapper.unmount();
    });

    it('se a cortina estava posta, o ecrã volta tapado', async () => {
        const wrapper = await reloadAfterStarting(true);

        expect(
            document.querySelector('[data-test="stage-curtain"]'),
        ).not.toBeNull();
        wrapper.unmount();
    });

    it('no hub, B ou Ctrl+. tapam o ecrã já; B dentro de um campo não', async () => {
        const wrapper = mount(Index, {
            props: { context: null, storage_scope: 'scope-b' },
            attachTo: document.body,
        });

        await flushAll();
        const field = wrapper.find('#classroom-activity-instructions');

        await field.trigger('keydown', { key: 'b' });
        await flushAll();
        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).toBeNull();

        document.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'b', bubbles: true }),
        );
        await flushAll();
        expect(
            document.querySelector('[data-test="stage-curtain"]'),
        ).not.toBeNull();
        wrapper.unmount();
    });
});

describe('classroom/Index — o que o ecrã projetado não mostra nem faz', () => {
    const mountHub = async () => {
        const wrapper = mount(Index, {
            props: { context, storage_scope: 'scope' },
            attachTo: document.body,
        });

        await nextTick();

        return wrapper;
    };
    const stage = () => document.querySelector('[data-test="classroom-stage"]');
    const assertNoTeacherIdentity = () => {
        expect(document.body.innerHTML).not.toContain(teacher.name);
        expect(document.body.innerHTML).not.toContain(teacher.email);
    };

    it('diz só o que é verdade sobre dados de alunos', async () => {
        const wrapper = await mountHub();
        const text = wrapper.text().replace(/\s+/g, ' ');

        expect(text).not.toContain('não mostra dados de alunos');
        expect(text).toContain(
            'O Lapispro não traz dados de alunos para este ecrã. O que escrever aqui fica visível a quem o vir.',
        );
        wrapper.unmount();
    });

    it('nem o hub nem o palco mostram o nome ou o email do docente', async () => {
        const wrapper = await mountHub();

        assertNoTeacherIdentity();
        await wrapper.find('[data-test="classroom-quick-5"]').trigger('click');
        await nextTick();
        expect(stage()).not.toBeNull();
        assertNoTeacherIdentity();
        wrapper.unmount();
    });

    it('iniciar, recarregar e retomar não tocam som', async () => {
        const first = await mountHub();

        await first.find('[data-test="classroom-quick-5"]').trigger('click');
        await nextTick();
        expect(stage()).not.toBeNull();
        expect(playSound).not.toHaveBeenCalled();
        first.unmount();
        document.body.innerHTML = '';

        const reloaded = await mountHub();

        expect(playSound).not.toHaveBeenCalled();
        expect(stage()).toBeNull();
        await reloaded
            .find('[data-test="classroom-restore-resume"]')
            .trigger('click');
        await nextTick();
        expect(stage()).not.toBeNull();
        expect(playSound).not.toHaveBeenCalled();
        reloaded.unmount();
    });
});

describe('classroom/Index — D-7 e opção C', () => {
    const flush = async () => {
        for (let index = 0; index < 4; index++) {
            await nextTick();
        }
    };
    const account = {
        preferences: null,
        revision: 0,
        items: [
            {
                ulid: '01ACTIVITY',
                kind: 'activity' as const,
                title: 'Apoio ao aluno Martim',
                body: 'Ver com o Martim',
                duration_minutes: 10,
                ambient: null,
                position: 0,
                revision: 1,
            },
        ],
    };

    it('a secção chama-se «Mostrar no ecrã» e não há «Projetar»', async () => {
        const wrapper = mount(Index, {
            props: { context, storage_scope: 'scope-d7' },
            attachTo: document.body,
        });

        await flush();
        expect(wrapper.find('#classroom-project').text()).toBe(
            'Mostrar no ecrã',
        );
        expect(wrapper.text()).not.toMatch(/\bProjetar\b/);
        wrapper.unmount();
    });

    it('as atividades guardadas (texto do professor) ficam fechadas até as pedir', async () => {
        const wrapper = mount(Index, {
            props: { context, storage_scope: 'scope-d7', account },
            attachTo: document.body,
        });

        await flush();
        expect(wrapper.text()).not.toContain('Martim');
        expect(
            wrapper.find('[data-test="classroom-my-activities"]').exists(),
        ).toBe(false);

        await wrapper
            .find('[data-test="classroom-my-activities-toggle"]')
            .trigger('click');
        expect(wrapper.text()).toContain('Apoio ao aluno Martim');
        wrapper.unmount();
    });

    it('recarregar a meio de uma mensagem: o texto não volta, e pode escrever-se de novo', async () => {
        const first = mount(Index, {
            props: { context, storage_scope: 'scope-msg' },
            attachTo: document.body,
        });

        await flush();
        await first
            .find('[data-test="classroom-project-message"]')
            .trigger('click');
        await flush();

        const textarea = document.querySelector(
            '#classroom-message',
        ) as HTMLTextAreaElement;

        textarea.value = 'Aviso: amanhã há visita de estudo.';
        textarea.dispatchEvent(new Event('input'));
        await flush();
        (
            document.querySelector(
                '[data-test="classroom-message-project"]',
            ) as HTMLButtonElement
        ).click();
        await flush();
        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).not.toBeNull();
        expect(
            sessionStorage.getItem(runStorageKey('scope-msg')),
        ).not.toContain('visita');
        first.unmount();
        document.body.innerHTML = '';

        const second = mount(Index, {
            props: { context, storage_scope: 'scope-msg' },
            attachTo: document.body,
        });

        await flush();
        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).toBeNull();
        expect(second.find('[data-test="classroom-restore"]').text()).toContain(
            'Por privacidade, o texto não ficou guardado.',
        );
        expect(
            second.find('[data-test="classroom-restore-write-again"]').exists(),
        ).toBe(true);
        expect(document.body.textContent).not.toContain('visita');
        second.unmount();
    });
});

describe('classroom/Index — «Retomar» volta a verificar o sumário', () => {
    const flush = async () => {
        for (let index = 0; index < 4; index++) {
            await nextTick();
        }
    };

    it('um sumário que agora parece ter um dado pessoal pede confirmação antes de voltar ao ecrã', async () => {
        const first = mount(Index, {
            props: { context, storage_scope: 'scope-sum' },
            attachTo: document.body,
        });

        await flush();
        await first
            .find('[data-test="classroom-project-summary"]')
            .trigger('click');
        await flush();
        first.unmount();
        document.body.innerHTML = '';

        // Entretanto o sumário mudou na aula e passou a ter um contacto.
        const changed = {
            ...context,
            summary: 'Ligar ao encarregado: 912 345 678.',
        };
        const second = mount(Index, {
            props: { context: changed, storage_scope: 'scope-sum' },
            attachTo: document.body,
        });

        await flush();
        await second
            .find('[data-test="classroom-restore-resume"]')
            .trigger('click');
        await flush();

        expect(
            document.querySelector('[data-test="classroom-projection-check"]'),
        ).not.toBeNull();
        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).toBeNull();

        (
            document.querySelector(
                '[data-test="classroom-projection-confirm"]',
            ) as HTMLButtonElement
        ).click();
        await flush();
        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).not.toBeNull();
        second.unmount();
    });
});

describe('classroom/Index — saída segura com um diálogo aberto e nomes fora da vista', () => {
    const flush = async () => {
        for (let index = 0; index < 4; index++) {
            await nextTick();
        }
    };

    it('o ecrã neutro de saída fecha as Preferências e a Mensagem (que prendiam o foco e o rato)', async () => {
        const { requestExit, resetSafeExitForTests } =
            await import('@/classroom/safeExit');
        const wrapper = mount(Index, {
            props: { context, storage_scope: 'scope-exit' },
            attachTo: document.body,
        });

        await flush();
        await wrapper
            .find('[data-test="classroom-open-preferences"]')
            .trigger('click');
        await flush();
        expect(document.querySelector('[role="dialog"]')).not.toBeNull();

        requestExit({ kind: 'back' });
        await flush();
        expect(document.querySelector('[role="dialog"]')).toBeNull();

        resetSafeExitForTests();
        await wrapper
            .find('[data-test="classroom-project-message"]')
            .trigger('click');
        await flush();
        expect(document.querySelector('#classroom-message')).not.toBeNull();
        requestExit({ kind: 'visit', href: '/lessons/01JTEST' });
        await flush();
        expect(document.querySelector('#classroom-message')).toBeNull();

        resetSafeExitForTests();
        wrapper.unmount();
    });

    it('«Uma atividade minha» em destaque não mostra o nome com a lista fechada', async () => {
        const wrapper = mount(Index, {
            props: {
                context,
                storage_scope: 'scope-initial',
                account: {
                    preferences: { inicial: 'personalizada' },
                    revision: 1,
                    items: [
                        {
                            ulid: '01ACT',
                            kind: 'activity' as const,
                            title: 'Apoio ao aluno Martim',
                            body: null,
                            duration_minutes: 10,
                            ambient: null,
                            position: 0,
                            revision: 1,
                        },
                    ],
                },
            },
            attachTo: document.body,
        });

        await flush();
        expect(
            wrapper.find('[data-test="classroom-initial"]').text(),
        ).toContain('Uma atividade minha');
        expect(wrapper.text()).not.toContain('Martim');

        await wrapper
            .find('[data-test="classroom-my-activities-toggle"]')
            .trigger('click');
        expect(
            wrapper.find('[data-test="classroom-initial"]').text(),
        ).toContain('Apoio ao aluno Martim');
        wrapper.unmount();
    });

    it('com a cortina posta, recarregar um sumário que agora parece ter um dado pessoal pergunta antes', async () => {
        const first = mount(Index, {
            props: { context, storage_scope: 'scope-curtain' },
            attachTo: document.body,
        });

        await flush();
        await first
            .find('[data-test="classroom-project-summary"]')
            .trigger('click');
        await flush();
        document.dispatchEvent(
            new KeyboardEvent('keydown', {
                key: '.',
                ctrlKey: true,
                bubbles: true,
            }),
        );
        await flush();
        first.unmount();
        document.body.innerHTML = '';

        const changed = {
            ...context,
            summary: 'Telefonar à família: 913 222 111.',
        };
        const second = mount(Index, {
            props: { context: changed, storage_scope: 'scope-curtain' },
            attachTo: document.body,
        });

        await flush();
        expect(
            document.querySelector('[data-test="classroom-projection-check"]'),
        ).not.toBeNull();
        expect(
            document.querySelector('[data-test="classroom-stage"]'),
        ).toBeNull();
        second.unmount();
    });
});

describe('classroom/Index — D-7: nomes escritos pelo professor fora do ecrã de escolha', () => {
    const flush = async () => {
        for (let index = 0; index < 4; index++) {
            await nextTick();
        }
    };
    const account = {
        preferences: { inicial: 'leitura' },
        revision: 1,
        items: [
            {
                ulid: '01ACT',
                kind: 'activity' as const,
                title: 'Apoio ao aluno Martim',
                body: null,
                duration_minutes: 10,
                ambient: null,
                position: 0,
                revision: 1,
            },
            {
                ulid: '01READ',
                kind: 'reading' as const,
                title: 'Leitura do Martim',
                body: 'Clube do Martim',
                duration_minutes: 15,
                ambient: 'biblioteca',
                position: 0,
                revision: 1,
            },
        ],
    };

    it('nem o nome da leitura nem o título discreto aparecem no ecrã de escolha', async () => {
        const wrapper = mount(Index, {
            props: { context, storage_scope: 'scope-read', account },
            attachTo: document.body,
        });

        await flush();
        expect(
            wrapper.find('[data-test="classroom-initial"]').text(),
        ).toContain('Leitura individual');
        expect(wrapper.text()).not.toContain('Martim');
        wrapper.unmount();
    });

    it('recarregar a meio de uma atividade guardada: a faixa «Retomar» não diz o nome com a lista fechada', async () => {
        const first = mount(Index, {
            props: { context, storage_scope: 'scope-mine', account },
            attachTo: document.body,
        });

        await flush();
        await first
            .find('[data-test="classroom-my-activities-toggle"]')
            .trigger('click');
        const use = first
            .findAll('[data-test="classroom-my-activities"] button')
            .find((button) => button.text() === 'Usar');

        await use!.trigger('click');
        await flush();
        first.unmount();
        document.body.innerHTML = '';

        const second = mount(Index, {
            props: { context, storage_scope: 'scope-mine', account },
            attachTo: document.body,
        });

        await flush();
        const strip = second.find('[data-test="classroom-restore"]').text();

        expect(strip).toContain('Uma atividade minha');
        expect(second.text()).not.toContain('Martim');
        second.unmount();
    });
});

describe('classroom/Index — a leitura alterada noutro dispositivo', () => {
    const flush = async () => {
        for (let index = 0; index < 6; index++) {
            await nextTick();
            await Promise.resolve();
        }
    };

    afterEach(() => vi.unstubAllGlobals());

    it('em vez de sobrescrever, pergunta qual das versões fica', async () => {
        const theirs = {
            ulid: '01READ',
            kind: 'reading',
            title: 'Do outro dispositivo',
            body: null,
            duration_minutes: 20,
            ambient: 'noite',
            position: 0,
            revision: 1,
        };

        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({
                ok: false,
                status: 409,
                redirected: false,
                json: async () => ({ message: 'Já existe.', item: theirs }),
            })),
        );

        const wrapper = mount(Index, {
            props: { context, storage_scope: 'scope-conflict' },
            attachTo: document.body,
        });

        await flush();
        await wrapper
            .find('[data-test="classroom-open-preferences"]')
            .trigger('click');
        await flush();

        const input = document.querySelector(
            '#pref-reading-name',
        ) as HTMLInputElement;

        input.value = 'Daqui';
        input.dispatchEvent(new Event('input'));
        input.dispatchEvent(new Event('change'));
        await new Promise((resolve) => setTimeout(resolve, 20));
        await flush();

        // Não abre sozinho (o ecrã pode estar projetado): fica o botão.
        expect(
            document.querySelector('[data-test="classroom-conflict"]'),
        ).toBeNull();
        (
            document.querySelector(
                '[data-test="classroom-preferences-conflict-open"]',
            ) as HTMLButtonElement
        ).click();
        await flush();

        const dialog = document.querySelector(
            '[data-test="classroom-conflict"]',
        ) as HTMLElement;

        expect(dialog).not.toBeNull();
        expect(dialog.textContent).toContain('Do outro dispositivo');
        expect(dialog.textContent).toContain('Ambiente: Minimalista escuro');
        expect(dialog.textContent).toContain('Daqui');

        (
            document.querySelector(
                '[data-test="classroom-conflict-theirs-keep"]',
            ) as HTMLButtonElement
        ).click();
        await flush();
        expect(
            document.querySelector('[data-test="classroom-conflict"]'),
        ).toBeNull();
        expect(
            (document.querySelector('#pref-reading-name') as HTMLInputElement)
                .value,
        ).toBe('Do outro dispositivo');
        wrapper.unmount();
    });
});

describe('classroom/Index — «Começar com» e «Guardado» (DEC-N)', () => {
    const flush = async () => {
        for (let index = 0; index < 6; index++) {
            await nextTick();
            await Promise.resolve();
        }
    };

    afterEach(() => vi.unstubAllGlobals());

    it('com o Temporizador como «Começar com», o temporizador aparece uma só vez, em destaque', async () => {
        const wrapper = mount(Index, {
            props: {
                context,
                storage_scope: 'scope-timer',
                account: {
                    preferences: { inicial: 'temporizador' },
                    revision: 1,
                    items: [],
                },
            },
            attachTo: document.body,
        });

        await flush();
        expect(wrapper.find('[data-test="classroom-initial"]').exists()).toBe(
            false,
        );
        expect(wrapper.findAll('#classroom-timer')).toHaveLength(1);
        expect(wrapper.find('[data-test="classroom-timer"]').text()).toContain(
            'Começar com',
        );
        expect(wrapper.text()).not.toContain('A minha atividade inicial');
        wrapper.unmount();
    });

    it('com a leitura, o cartão diz «Começar com» e o temporizador fica como bloco normal', async () => {
        const wrapper = mount(Index, {
            props: { context, storage_scope: 'scope-reading-first' },
            attachTo: document.body,
        });

        await flush();
        expect(
            wrapper.find('[data-test="classroom-initial"]').text(),
        ).toContain('Começar com');
        expect(
            wrapper.find('[data-test="classroom-timer"]').text(),
        ).not.toContain('Começar com');
        wrapper.unmount();
    });

    it('depois de uma preferência se gravar, aparece «Guardado» (fora do palco), e some sozinho', async () => {
        vi.stubGlobal(
            'fetch',
            vi.fn(async (_url: string, init: { body?: string }) => ({
                ok: true,
                status: 200,
                redirected: false,
                json: async () => ({
                    preferences: JSON.parse(init.body ?? '{}').preferences,
                    revision: 1,
                }),
            })),
        );

        const wrapper = mount(Index, {
            props: { context, storage_scope: 'scope-saved' },
            attachTo: document.body,
        });

        await flush();
        await wrapper
            .find('[data-test="classroom-open-preferences"]')
            .trigger('click');
        await flush();

        const nenhuma = [
            ...document.querySelectorAll('input[name="classroom-initial"]'),
        ].find(
            (input) => (input as HTMLInputElement).value === 'nenhuma',
        ) as HTMLInputElement;

        nenhuma.click();
        await new Promise((resolve) => setTimeout(resolve, 20));
        await flush();

        expect(
            document.querySelector('[data-test="classroom-preferences-saved"]')
                ?.textContent,
        ).toContain('Guardado');
        wrapper.unmount();
    });
});

describe('classroom/Index — ecrã inteiro indisponível (ex.: Safari no iPhone)', () => {
    it('sem a API de ecrã inteiro, a preferência fica desativada, com uma explicação curta', async () => {
        const wrapper = mount(Index, {
            props: { context, storage_scope: 'scope-fs' },
            attachTo: document.body,
        });

        await nextTick();
        await wrapper
            .find('[data-test="classroom-open-preferences"]')
            .trigger('click');

        for (let index = 0; index < 4; index++) {
            await nextTick();
        }

        // O jsdom não tem `requestFullscreen`, como o Safari no iPhone.
        expect(
            document.querySelector('[data-test="pref-fullscreen-unavailable"]')
                ?.textContent,
        ).toContain('Este navegador não permite o ecrã inteiro');
        expect(
            document
                .querySelector('#pref-fullscreen')
                ?.hasAttribute('disabled') ||
                document
                    .querySelector('#pref-fullscreen')
                    ?.getAttribute('data-disabled') !== null,
        ).toBe(true);
        wrapper.unmount();
    });
});

describe('classroom/Index — diferença por resolver: neutra até ao gesto', () => {
    afterEach(() => vi.unstubAllGlobals());

    it('a linha «Há uma diferença por resolver» fica no ecrã de escolha, sem textos, e o recarregar avisa', async () => {
        const theirs = {
            ulid: '01CLOSE',
            kind: 'closing',
            title: null,
            body: 'Mensagem do outro aparelho',
            duration_minutes: null,
            ambient: null,
            position: 0,
            revision: 1,
        };

        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({
                ok: false,
                status: 409,
                redirected: false,
                json: async () => ({ message: 'Já existe.', item: theirs }),
            })),
        );

        const wrapper = mount(Index, {
            props: { context, storage_scope: 'scope-diff' },
            attachTo: document.body,
        });

        for (let index = 0; index < 4; index++) {
            await nextTick();
        }

        // Uma mensagem final escrita aqui, que já existia no outro aparelho.
        const { useExitNote } = await import('@/classroom/safeExit');
        const note = useExitNote();

        (
            wrapper.vm as unknown as {
                $: {
                    setupState: { store: { updatePrefs: (p: object) => void } };
                };
            }
        ).$.setupState.store.updatePrefs({ agradecimentoProprio: 'Daqui' });
        await new Promise((resolve) => setTimeout(resolve, 20));

        for (let index = 0; index < 6; index++) {
            await nextTick();
        }

        const status = wrapper.find('[data-test="classroom-conflict-status"]');

        expect(status.exists()).toBe(true);
        expect(status.text()).not.toContain('Mensagem do outro aparelho');
        expect(
            document.querySelector('[data-test="classroom-conflict"]'),
        ).toBeNull();
        expect(note.value).toContain('diferença por resolver');

        const event = new Event('beforeunload', { cancelable: true });

        window.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);

        await wrapper
            .find('[data-test="classroom-conflict-open"]')
            .trigger('click');

        for (let index = 0; index < 4; index++) {
            await nextTick();
        }

        expect(
            document.querySelector('[data-test="classroom-conflict"]')
                ?.textContent,
        ).toContain('Mensagem do outro aparelho');
        wrapper.unmount();
    });
});

describe('classroom/Index — revisão de 2763cc2c', () => {
    const flush = async () => {
        for (let index = 0; index < 6; index++) {
            await nextTick();
            await Promise.resolve();
        }
    };

    afterEach(() => vi.unstubAllGlobals());

    it('a escolha mostra o texto ATUAL: mensagem esvaziada → «Sem mensagem neste aparelho» e o botão diz que apaga', async () => {
        const theirs = {
            ulid: '01CLOSE',
            kind: 'closing',
            title: null,
            body: 'Mensagem do outro aparelho',
            duration_minutes: null,
            ambient: null,
            position: 0,
            revision: 1,
        };

        vi.stubGlobal(
            'fetch',
            vi.fn(async () => ({
                ok: false,
                status: 409,
                redirected: false,
                json: async () => ({ message: 'Já existe.', item: theirs }),
            })),
        );

        const wrapper = mount(Index, {
            props: { context, storage_scope: 'scope-current' },
            attachTo: document.body,
        });
        const store = (
            wrapper.vm as unknown as {
                $: {
                    setupState: {
                        store: { updatePrefs: (patch: object) => void };
                    };
                };
            }
        ).$.setupState.store;

        await flush();
        store.updatePrefs({ agradecimentoProprio: 'Daqui' });
        await new Promise((resolve) => setTimeout(resolve, 20));
        await flush();
        store.updatePrefs({ agradecimentoProprio: '' });
        await flush();

        await wrapper
            .find('[data-test="classroom-conflict-open"]')
            .trigger('click');
        await flush();

        expect(
            document.querySelector('[data-test="classroom-conflict-mine"]')
                ?.textContent,
        ).toContain('Sem mensagem neste aparelho.');
        expect(
            document.querySelector('[data-test="classroom-conflict"]')
                ?.textContent,
        ).not.toContain('Daqui');
        expect(
            document.querySelector('[data-test="classroom-conflict-mine-keep"]')
                ?.textContent,
        ).toContain('Apagar a mensagem nos dois aparelhos');
        wrapper.unmount();
    });

    it('«Anular» de uma atividade fica junto à lista e recebe o foco', async () => {
        const wrapper = mount(Index, {
            props: {
                context,
                storage_scope: 'scope-undo-activity',
                account: {
                    preferences: null,
                    revision: 0,
                    items: [
                        {
                            ulid: '01ACT',
                            kind: 'activity' as const,
                            title: 'Pares',
                            body: null,
                            duration_minutes: 5,
                            ambient: null,
                            position: 0,
                            revision: 1,
                        },
                    ],
                },
            },
            attachTo: document.body,
        });

        await flush();
        await wrapper
            .find('[data-test="classroom-my-activities-toggle"]')
            .trigger('click');
        await wrapper
            .find('[data-test="classroom-activity-remove"]')
            .trigger('click');
        await flush();

        const undo = wrapper.find('[data-test="classroom-activity-undo"]');

        expect(undo.exists()).toBe(true);
        expect(document.activeElement).toBe(undo.element);
        await undo.trigger('click');
        await flush();
        expect(wrapper.text()).toContain('Pares');
        expect(
            wrapper.find('[data-test="classroom-activity-undo"]').exists(),
        ).toBe(false);
        wrapper.unmount();
    });

    it('«Anular» de uma frase fica DENTRO das Preferências, ao alcance do teclado, e devolve-a', async () => {
        const wrapper = mount(Index, {
            props: {
                context,
                storage_scope: 'scope-undo-phrase',
                account: {
                    preferences: null,
                    revision: 0,
                    items: [
                        {
                            ulid: '01PH',
                            kind: 'phrase' as const,
                            title: 'leitura',
                            body: 'Ler é viajar.',
                            duration_minutes: null,
                            ambient: null,
                            position: 0,
                            revision: 1,
                        },
                    ],
                },
            },
            attachTo: document.body,
        });

        await flush();
        await wrapper
            .find('[data-test="classroom-open-preferences"]')
            .trigger('click');
        await flush();

        const dialog = document.querySelector('[role="dialog"]') as HTMLElement;
        const tab = dialog.querySelector(
            '#pref-phrase-tab',
        ) as HTMLSelectElement;

        tab.value = 'proprias';
        tab.dispatchEvent(new Event('change'));
        await flush();
        const remove = [...dialog.querySelectorAll('button')].find(
            (button) => button.textContent?.trim() === 'Apagar',
        );

        remove?.click();
        await flush();

        const undo = dialog.querySelector(
            '[data-test="pref-phrase-undo"]',
        ) as HTMLButtonElement;

        expect(undo).not.toBeNull();
        expect(dialog.contains(undo)).toBe(true);
        expect(document.activeElement).toBe(undo);
        expect(dialog.textContent).not.toContain('Ler é viajar.');

        undo.click();
        await flush();
        expect(dialog.textContent).toContain('Ler é viajar.');
        wrapper.unmount();
    });
});

describe('classroom/Index — o que o botão «Sumário» anuncia', () => {
    function hint(extra: Record<string, unknown>): string {
        const wrapper = mount(Index, {
            props: {
                context: { ...context, ...extra },
                storage_scope: 'scope-hint',
            },
        });
        const text = wrapper
            .find('[data-test="classroom-project-summary-hint"]')
            .text();

        wrapper.unmount();

        return text;
    }

    it('avisa que o TPC vai junto', () => {
        expect(hint({ homework: 'Página 44.' })).toBe(
            'O sumário já escrito, com o TPC',
        );
        expect(hint({ homework: null })).toBe('O sumário já escrito');
        expect(hint({ summary: null, homework: 'Página 44.' })).toBe(
            'Ainda sem sumário; o TPC também aparece',
        );
    });

    it('não chama «escrito» ao que só está planeado', () => {
        expect(hint({ summary_is_planned: true, homework: null })).toBe(
            'O que está planeado (sem sumário escrito)',
        );
    });
});
