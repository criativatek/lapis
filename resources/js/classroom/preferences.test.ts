import { beforeEach, describe, expect, it, vi } from 'vitest';
import type {
    ClassroomAccount,
    ClassroomAccountItem,
    ClassroomItemPayload,
    ClassroomTransport,
} from './account';
import { createSyncQueue, SYNC_MESSAGES } from './account';
import {
    messageConfig,
    myActivityConfig,
    onceActivityConfig,
    quickTimerConfig,
    readingConfig,
    summaryConfig,
} from './activities';
import { createSession } from './engine';
import type { StageConfig } from './engine';
import {
    accountPreferencesOf,
    createClassroomStore,
    defaultPreferences,
    defaultState,
    DEVICE_STORAGE_KEY,
    forgetClassroomBrowserData,
    forgetThisDevice,
    LEGACY_STORAGE_PREFIX,
    parsePreferences,
    runStorageKey,
    stateFromAccount,
} from './preferences';

/** Um servidor de mentira, com o mesmo contrato do ClassroomItemController. */
function fakeServer(initial: Partial<ClassroomAccount> = {}) {
    const items = new Map<string, ClassroomAccountItem>(
        (initial.items ?? []).map((item) => [item.ulid, { ...item }]),
    );
    const settings = {
        preferences: initial.preferences ?? null,
        revision: initial.revision ?? 0,
    };
    let next = 1;
    const calls: string[] = [];
    let offline = false;
    let status: number | null = null;
    let loseNextResponse = false;
    let loseNextUpdate = false;
    let loseNextSettings = false;
    const byClientKey = new Map<string, string>();

    const transport: ClassroomTransport = {
        async saveSettings(preferences, revision) {
            calls.push('settings');

            if (offline) {
                return { ok: false, status: 0, data: null };
            }

            if (status) {
                return { ok: false, status, data: null };
            }

            if (revision !== settings.revision) {
                return {
                    ok: false,
                    status: 409,
                    data: { message: 'Alteradas noutra janela.', ...settings },
                };
            }

            settings.preferences = preferences;
            settings.revision += 1;

            if (loseNextSettings) {
                loseNextSettings = false;

                return { ok: false, status: 0, data: null };
            }

            return {
                ok: true,
                data: { revision: settings.revision, preferences },
            };
        },
        async createItem(
            payload: ClassroomItemPayload & { client_key?: string },
        ) {
            calls.push(`create:${payload.kind}`);

            if (offline) {
                return { ok: false, status: 0, data: null };
            }

            const repeated = payload.client_key
                ? byClientKey.get(payload.client_key)
                : undefined;

            if (repeated) {
                // Como o servidor: aplica o conteúdo desta tentativa.
                const latest: Partial<typeof payload> = { ...payload };

                delete latest.client_key;
                const current = items.get(repeated)!;

                if (current.revision !== 1) {
                    return {
                        ok: false,
                        status: 409,
                        data: {
                            message: 'Alterado noutro sítio.',
                            item: current,
                        },
                    };
                }

                const item = { ...current, ...latest };

                items.set(repeated, item);

                return { ok: true, data: { item } };
            }

            if (
                payload.kind === 'activity' &&
                [...items.values()].filter((item) => item.kind === 'activity')
                    .length >= 50
            ) {
                return { ok: false, status: 422, data: { message: 'Limite.' } };
            }

            const existing = [...items.values()].find(
                (item) =>
                    item.kind === payload.kind &&
                    (payload.kind === 'reading' || payload.kind === 'closing'),
            );

            if (existing) {
                return {
                    ok: false,
                    status: 409,
                    data: { message: 'Já existe.', item: existing },
                };
            }

            const { client_key: clientKey, ...fields } = payload;
            const item = {
                ...fields,
                ulid: `01SERVER${String(next++).padStart(4, '0')}`,
                revision: 1,
            };

            items.set(item.ulid, item);

            if (clientKey) {
                byClientKey.set(clientKey, item.ulid);
            }

            // Gravou, mas a resposta perdeu-se pelo caminho.
            if (loseNextResponse) {
                loseNextResponse = false;

                return { ok: false, status: 0, data: null };
            }

            return { ok: true, data: { item } };
        },
        async updateItem(ulid, payload) {
            calls.push(`update:${payload.kind}`);

            const current = items.get(ulid);

            if (!current) {
                return { ok: false, status: 404, data: null };
            }

            if (current.revision !== payload.revision) {
                return {
                    ok: false,
                    status: 409,
                    data: { message: 'Alterado noutra janela.', item: current },
                };
            }

            const rest: Partial<typeof payload> = { ...payload };

            delete rest.revision;
            const item = {
                ...current,
                ...rest,
                // Como o TrimStrings do servidor.
                title: rest.title?.trim() || null,
                body: rest.body?.trim() || null,
                revision: current.revision + 1,
            };

            items.set(ulid, item);

            if (loseNextUpdate) {
                loseNextUpdate = false;

                return { ok: false, status: 0, data: null };
            }

            return { ok: true, data: { item } };
        },
        async deleteItem(ulid, revision) {
            calls.push('delete');

            const current = items.get(ulid);

            if (current && revision && current.revision !== revision) {
                return {
                    ok: false,
                    status: 409,
                    data: { message: 'Alterado noutro sítio.', item: current },
                };
            }

            items.delete(ulid);

            return { ok: true, data: null };
        },
    };

    return {
        transport,
        items,
        settings,
        calls,
        goOffline: (value = true) => (offline = value),
        loseNextResponse: () => (loseNextResponse = true),
        loseNextUpdate: () => (loseNextUpdate = true),
        loseNextSettings: () => (loseNextSettings = true),
        failWith: (code: number | null) => (status = code),
        account: (): ClassroomAccount => ({
            preferences: settings.preferences,
            revision: settings.revision,
            items: [...items.values()],
        }),
    };
}

/** Todo o texto que ficou no navegador, de todas as chaves. */
function everythingInTheBrowser(): string {
    const dump: string[] = [];

    for (const storage of [localStorage, sessionStorage]) {
        for (let index = 0; index < storage.length; index++) {
            const key = storage.key(index)!;

            dump.push(key, storage.getItem(key) ?? '');
        }
    }

    return dump.join('\n');
}

beforeEach(() => {
    localStorage.clear();
    sessionStorage.clear();
});

describe('classroom preferences — valores', () => {
    it('falls back to defaults for invalid values', () => {
        const parsed = parsePreferences({
            ambiente: 'discoteca',
            som: 'sirene',
            volume: 7,
            rotacao: 3,
            esconderApos: 'nunca',
            genero: 'x',
            inicial: 'tudo',
            mostrarHora: 'sim',
        });

        expect(parsed).toEqual({ ...defaultPreferences(), volume: 1 });
    });

    it('defaults match the approved decisions', () => {
        const state = defaultState();

        expect(state.prefs).toMatchObject({
            ambiente: 'minimal',
            som: 'cristal',
            volume: 0.55,
            rotacao: 0,
            depoisDoFim: 'manter',
            inicial: 'leitura',
        });
        expect(state.leitura).toEqual({
            nome: 'Leitura individual',
            eyebrow: '',
            dur: 15,
            amb: 'biblioteca',
        });
    });

    it('D-7: «depois do fim: sumário» já não existe — passa a ecrã neutro', () => {
        expect(parsePreferences({ depoisDoFim: 'sumario' }).depoisDoFim).toBe(
            'neutro',
        );
    });
});

describe('opção C — o que vai para a conta', () => {
    it('as preferências da conta não levam a configuração do equipamento nem textos', () => {
        const state = defaultState();

        state.prefs.agradecimentoProprio = 'Obrigado, leitores!';
        state.frases.fav = ['L001'];

        const payload = accountPreferencesOf(state);

        expect(Object.keys(payload).sort()).toEqual(
            [
                'ambiente',
                'som',
                'mostrarHora',
                'aviso30',
                'fraseModo',
                'fraseFixa',
                'rotacao',
                'depoisDoFim',
                'genero',
                'fraseFimFixa',
                'inicial',
                'inicialDestaque',
                'marcadorFecho',
                'fav',
                'ocultas',
            ].sort(),
        );
        expect(JSON.stringify(payload)).not.toContain('Obrigado');
    });

    it('o estado monta-se a partir da conta: frases, atividades, leitura e fecho', () => {
        const state = stateFromAccount({
            preferences: { ambiente: 'noite', fav: ['01P'], ocultas: [] },
            revision: 3,
            items: [
                {
                    ulid: '01P',
                    kind: 'phrase',
                    title: 'leitura',
                    body: 'Ler é viajar.',
                    duration_minutes: null,
                    ambient: null,
                    position: 0,
                    revision: 1,
                },
                {
                    ulid: '01A',
                    kind: 'activity',
                    title: 'Trabalho de pares',
                    body: 'Ler a página 12.',
                    duration_minutes: 10,
                    ambient: null,
                    position: 0,
                    revision: 1,
                },
                {
                    ulid: '01R',
                    kind: 'reading',
                    title: 'Prazer de Ler',
                    body: 'PLA',
                    duration_minutes: 12,
                    ambient: 'natureza',
                    position: 0,
                    revision: 1,
                },
                {
                    ulid: '01C',
                    kind: 'closing',
                    title: null,
                    body: 'Até amanhã!',
                    duration_minutes: null,
                    ambient: null,
                    position: 0,
                    revision: 1,
                },
            ],
        });

        expect(state.prefs.ambiente).toBe('noite');
        expect(state.prefs.agradecimentoProprio).toBe('Até amanhã!');
        expect(state.frases.fav).toEqual(['01P']);
        expect(state.frases.proprias).toEqual([
            {
                id: '01P',
                category: 'leitura',
                text: 'Ler é viajar.',
                origin: 'professor',
            },
        ]);
        expect(state.minhas).toEqual([
            {
                id: '01A',
                nome: 'Trabalho de pares',
                dur: 10,
                instr: 'Ler a página 12.',
                amb: 'pref',
            },
        ]);
        expect(state.leitura).toEqual({
            nome: 'Prazer de Ler',
            eyebrow: 'PLA',
            dur: 12,
            amb: 'natureza',
        });
    });

    it('guardar uma atividade, uma frase, a leitura e o fecho grava na conta; o navegador fica sem texto', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.load();
        store.saveActivity({
            id: 'Atemp',
            nome: 'Apoio ao aluno Martim',
            dur: 10,
            instr: 'Ler a página 12.',
            amb: 'pref',
        });
        store.updatePhrases({
            proprias: [
                {
                    id: 'Ptemp',
                    category: 'leitura',
                    text: 'Frase muito própria',
                    origin: 'professor',
                },
            ],
            fav: ['Ptemp'],
        });
        store.updateReading({ nome: 'Leitura do Martim', eyebrow: 'Clube' });
        store.updatePrefs({
            genero: 'propria',
            agradecimentoProprio: 'Obrigado, leitores do 7.º B!',
            volume: 0.3,
            contraste: true,
        });
        await store.settled();

        // Os ids provisórios passaram a ulids, também nas favoritas.
        expect(store.state.minhas[0].id).toMatch(/^01SERVER/);
        expect(store.state.frases.proprias[0].id).toMatch(/^01SERVER/);
        expect(store.state.frases.fav).toEqual([
            store.state.frases.proprias[0].id,
        ]);
        expect(
            [...server.items.values()].map((item) => item.kind).sort(),
        ).toEqual(['activity', 'closing', 'phrase', 'reading']);
        expect(server.settings.preferences).toMatchObject({
            genero: 'propria',
            fav: [store.state.frases.proprias[0].id],
        });

        // O navegador: só o equipamento, sem texto nenhum.
        const browser = everythingInTheBrowser();

        expect(browser).not.toContain('Martim');
        expect(browser).not.toContain('Frase muito própria');
        expect(browser).not.toContain('Obrigado');
        expect(browser).not.toContain('Clube');
        expect(JSON.parse(localStorage.getItem(DEVICE_STORAGE_KEY)!)).toEqual({
            volume: 0.3,
            ecraInteiro: true,
            contraste: true,
            esconderApos: 3,
        });
    });

    it('uma alteração feita logo a seguir a criar vai para o mesmo item (sem duplicar)', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.saveActivity({
            id: 'Atemp',
            nome: 'A',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        store.saveActivity({
            id: 'Atemp',
            nome: 'B',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await store.settled();

        expect(server.items.size).toBe(1);
        expect([...server.items.values()][0].title).toBe('B');
        expect(store.state.minhas).toHaveLength(1);
    });

    it('apagar uma atividade e esvaziar a mensagem final apagam na conta', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.saveActivity({
            id: 'Atemp',
            nome: 'A',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        store.updatePrefs({ agradecimentoProprio: 'Até já' });
        await store.settled();
        expect(server.items.size).toBe(2);

        store.removeActivity(store.state.minhas[0].id);
        store.updatePrefs({ agradecimentoProprio: '' });
        await store.settled();
        expect(server.items.size).toBe(0);
    });

    it('outro professor no mesmo navegador não recebe nada: a conta é dele e o navegador não tem texto', async () => {
        const serverA = fakeServer();
        const teacherA = createClassroomStore('scope-a', {
            transport: serverA.transport,
        });

        teacherA.load();
        teacherA.updatePrefs({ ambiente: 'imaginacao', som: 'gotas' });
        teacherA.saveActivity({
            id: 'x',
            nome: 'Trabalho de pares',
            dur: 10,
            instr: '',
            amb: 'pref',
        });
        await teacherA.settled();

        const teacherB = createClassroomStore('scope-b', {
            account: fakeServer().account(),
            transport: fakeServer().transport,
        });

        teacherB.load();
        expect(teacherB.state.prefs.ambiente).toBe('minimal');
        expect(teacherB.state.minhas).toEqual([]);

        // A mesma pessoa noutro computador encontra tudo (vem da conta).
        const teacherAElsewhere = createClassroomStore('scope-a', {
            account: serverA.account(),
            transport: serverA.transport,
        });

        expect(teacherAElsewhere.state.prefs.ambiente).toBe('imaginacao');
        expect(teacherAElsewhere.state.minhas).toHaveLength(1);
    });

    it('a chave antiga (v1, com textos) apaga-se ao abrir a página', () => {
        localStorage.setItem(
            `${LEGACY_STORAGE_PREFIX}:outra-pessoa`,
            JSON.stringify({
                v: 1,
                minhas: [{ id: 'x', nome: 'Apoio ao Martim' }],
            }),
        );
        localStorage.setItem('outra.chave', 'fica');

        createClassroomStore('scope-a', {
            transport: fakeServer().transport,
        }).load();

        expect(
            localStorage.getItem(`${LEGACY_STORAGE_PREFIX}:outra-pessoa`),
        ).toBeNull();
        expect(localStorage.getItem('outra.chave')).toBe('fica');
    });

    it('revisão antiga nas preferências: fica o que está no servidor e avisa-se', async () => {
        const server = fakeServer({
            preferences: {
                ...accountPreferencesOf(defaultState()),
                ambiente: 'noite',
            },
            revision: 5,
        });
        const notify = vi.fn();
        // A página foi aberta com a revisão 4: outra janela gravou entretanto.
        const store = createClassroomStore('scope-a', {
            account: { ...server.account(), revision: 4 },
            transport: server.transport,
            notify,
        });

        store.updatePrefs({ ambiente: 'marcador' });
        await store.settled();

        expect(store.state.prefs.ambiente).toBe('noite');
        expect(notify).toHaveBeenCalledWith('Alteradas noutra janela.');
    });

    it('sem ligação, a alteração fica na fila (só em memória) e segue quando a ligação volta', async () => {
        const server = fakeServer();
        const notify = vi.fn();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
            notify,
        });

        server.goOffline();
        store.saveActivity({
            id: 'A1',
            nome: 'Pares',
            dur: 5,
            instr: 'Texto',
            amb: 'pref',
        });
        await store.settled();

        expect(notify).toHaveBeenCalledWith(SYNC_MESSAGES.offline);
        expect(store.pendingSync).toBe(1);
        expect(everythingInTheBrowser()).not.toContain('Pares');

        server.goOffline(false);
        await store.retrySync();
        expect(store.pendingSync).toBe(0);
        expect(server.items.size).toBe(1);
    });

    it('sessão expirada (419): não se repete e diz que é preciso voltar a fazer', async () => {
        const server = fakeServer();
        const notify = vi.fn();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
            notify,
        });

        server.failWith(419);
        store.updatePrefs({ ambiente: 'noite' });
        await store.settled();

        expect(notify).toHaveBeenCalledWith(SYNC_MESSAGES.expired);
        expect(store.pendingSync).toBe(0);
    });

    it('começar uma atividade não faz pedidos (as recentes ficam em memória)', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.updatePhrases({ recentes: ['L001'] });
        store.setRun(
            createSession(readingConfig(store.state), Date.now(), {
                ambient: 'minimal',
                showClock: false,
            }),
        );
        await store.settled();

        expect(server.calls).toEqual([]);
    });
});

describe('opção C — revisão independente (correções)', () => {
    it('editar com o id provisório (antes de o servidor responder) não duplica nem perde a edição', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.saveActivity({
            id: 'Atemp',
            nome: 'A',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await store.settled();
        // O formulário ficou com o id provisório.
        store.saveActivity({
            id: 'Atemp',
            nome: 'A editada',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await store.settled();

        expect(store.state.minhas).toHaveLength(1);
        expect(server.items.size).toBe(1);
        expect([...server.items.values()][0].title).toBe('A editada');

        store.removeActivity('Atemp');
        await store.settled();
        expect(server.items.size).toBe(0);
    });

    it('a nova atividade fica primeiro também depois de recarregar (posições gravadas)', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.saveActivity({
            id: 'A1',
            nome: 'Pares',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await store.settled();
        store.saveActivity({
            id: 'A2',
            nome: 'Debate',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await store.settled();

        const reloaded = stateFromAccount({
            ...server.account(),
            items: [...server.items.values()].sort(
                (a, b) => a.position - b.position,
            ),
        });

        expect(reloaded.minhas.map((item) => item.nome)).toEqual([
            'Debate',
            'Pares',
        ]);
    });

    it('um erro do servidor (503) volta a tentar-se sozinho, sem esperar pelo evento «online»', async () => {
        vi.useFakeTimers();

        let fail = true;
        const calls: number[] = [];
        const notify = vi.fn();
        const queue = createSyncQueue(notify, [1_000]);

        void queue.push(async () => {
            calls.push(Date.now());

            return fail ? queue.failure(503) : 'done';
        });
        await vi.advanceTimersByTimeAsync(0);
        expect(queue.pending).toBe(1);
        expect(notify).toHaveBeenCalledWith(SYNC_MESSAGES.unavailable);

        fail = false;
        await vi.advanceTimersByTimeAsync(1_000);
        expect(queue.pending).toBe(0);
        expect(calls).toHaveLength(2);
        vi.useRealTimers();
    });

    it('as condições de utilização por aceitar: o pedido fica na fila, diz porquê e não se repete sozinho', async () => {
        vi.useFakeTimers();

        let refuse = true;
        const calls: number[] = [];
        const notify = vi.fn();
        const queue = createSyncQueue(notify, [1_000]);

        void queue.push(async () => {
            calls.push(Date.now());

            return refuse
                ? queue.failure(403, { reason: 'legal_acceptance' })
                : 'done';
        });
        await vi.advanceTimersByTimeAsync(0);
        expect(queue.pending).toBe(1);
        expect(notify).toHaveBeenCalledWith(SYNC_MESSAGES.legalAcceptance);

        // Não volta a tentar sozinho…
        await vi.advanceTimersByTimeAsync(60_000);
        expect(calls).toHaveLength(1);

        // …mas, aceites as condições, «Tentar outra vez» guarda o que ficou.
        refuse = false;
        await queue.retry();
        expect(queue.pending).toBe(0);
        expect(calls).toHaveLength(2);
        vi.useRealTimers();
    });

    it('com as condições por aceitar, uma alteração nova não duplica o pedido que espera na fila', async () => {
        const notify = vi.fn();
        let calls = 0;
        const transport: ClassroomTransport = {
            ...fakeServer().transport,
            saveSettings: async () => {
                calls += 1;

                return {
                    ok: false,
                    status: 403,
                    data: {
                        reason: 'legal_acceptance',
                        message: 'Aceite primeiro as condições.',
                    },
                };
            },
        };
        const store = createClassroomStore('scope-a', { transport, notify });

        store.updatePrefs({ ambiente: 'noite' });
        await store.settled();
        store.updatePrefs({ ambiente: 'imaginacao' });
        await store.settled();

        expect(calls).toBe(1);
        expect(store.state.prefs.ambiente).toBe('imaginacao');
        expect(notify).toHaveBeenCalledWith(SYNC_MESSAGES.legalAcceptance);
    });

    it('uma recusa por a sessão ter mudado (409 sem revisão) não apaga as preferências locais', async () => {
        const notify = vi.fn();
        const transport: ClassroomTransport = {
            ...fakeServer().transport,
            saveSettings: async () => ({
                ok: false,
                status: 409,
                data: { message: 'A sessão mudou.' },
            }),
        };
        const store = createClassroomStore('scope-a', { transport, notify });

        store.updatePrefs({ ambiente: 'noite' });
        await store.settled();

        expect(store.state.prefs.ambiente).toBe('noite');
        expect(notify).toHaveBeenCalledWith(SYNC_MESSAGES.changed);
    });
});

describe('opção C — pontos baixos da revisão', () => {
    it('uma criação cuja resposta se perdeu repete-se com a mesma chave e não duplica', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        server.loseNextResponse();
        store.saveActivity({
            id: 'A1',
            nome: 'Pares',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await store.settled();
        expect(store.pendingSync).toBe(1);

        await store.retrySync();
        expect(server.items.size).toBe(1);
        expect(store.state.minhas[0].id).toMatch(/^01SERVER/);
    });

    it('a 51.ª atividade é recusada sem tirar nenhuma da lista', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        for (let index = 0; index < 50; index++) {
            expect(
                store.saveActivity({
                    id: `A${index}`,
                    nome: `Atividade ${index}`,
                    dur: 5,
                    instr: '',
                    amb: 'pref',
                }),
            ).toBe(true);
        }

        await store.settled();
        expect(
            store.saveActivity({
                id: 'A50',
                nome: 'A mais',
                dur: 5,
                instr: '',
                amb: 'pref',
            }),
        ).toBe(false);
        expect(store.state.minhas).toHaveLength(50);
        expect(
            store.state.minhas.some((item) => item.nome === 'Atividade 0'),
        ).toBe(true);
        // Alterar uma das 50 continua a poder-se.
        expect(
            store.saveActivity({ ...store.state.minhas[0], nome: 'Alterada' }),
        ).toBe(true);
    });
});

describe('opção C — respostas perdidas, apagar e limites (revisão de e46ac39e)', () => {
    it('criação sem resposta e edição a seguir: a repetição grava a edição (não a versão antiga)', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        server.loseNextResponse();
        store.saveActivity({
            id: 'A1',
            nome: 'Pares',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await store.settled();
        store.saveActivity({
            id: 'A1',
            nome: 'Pares, editada',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await store.retrySync();
        await store.settled();

        expect(server.items.size).toBe(1);
        expect([...server.items.values()][0].title).toBe('Pares, editada');
        expect(store.state.minhas[0].nome).toBe('Pares, editada');
    });

    it('alteração sem resposta e outra a seguir: o 409 da repetição não repõe a versão antiga', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.saveActivity({
            id: 'A1',
            nome: 'V1',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await store.settled();
        const id = store.state.minhas[0].id;

        server.loseNextUpdate();
        store.saveActivity({ id, nome: 'V2', dur: 5, instr: '', amb: 'pref' });
        await store.settled();
        store.saveActivity({ id, nome: 'V3', dur: 5, instr: '', amb: 'pref' });
        await store.retrySync();
        await store.settled();

        expect(store.state.minhas[0].nome).toBe('V3');
        expect(server.items.get(id)!.title).toBe('V3');
    });

    it('preferências sem resposta e outra alteração: o 409 da repetição não repõe as antigas', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        server.loseNextSettings();
        store.updatePrefs({ ambiente: 'noite' });
        await store.settled();
        store.updatePrefs({ ambiente: 'marcador' });
        await store.retrySync();
        await store.settled();

        expect(store.state.prefs.ambiente).toBe('marcador');
        expect(server.settings.preferences).toMatchObject({
            ambiente: 'marcador',
        });
    });

    it('o 409 da própria gravação reconhece-se mesmo com espaços nas pontas (o servidor apara-os)', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.saveActivity({
            id: 'A1',
            nome: 'V1',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await store.settled();
        const id = store.state.minhas[0].id;

        server.loseNextUpdate();
        store.saveActivity({
            id,
            nome: 'V2  ',
            dur: 5,
            instr: ' passo 1 ',
            amb: 'pref',
        });
        await store.settled();
        store.saveActivity({ id, nome: 'V3', dur: 5, instr: '', amb: 'pref' });
        await store.retrySync();
        await store.settled();

        expect(store.state.minhas[0].nome).toBe('V3');
        expect(server.items.get(id)!.title).toBe('V3');
    });

    it('uma repetição atrasada de uma criação já alterada noutro sítio não a sobrescreve', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        server.loseNextResponse();
        store.saveActivity({
            id: 'A1',
            nome: 'Daqui',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await store.settled();
        // Outro dispositivo alterou-a entretanto (revisão 2).
        const [ulid, item] = [...server.items.entries()][0];
        server.items.set(ulid, { ...item, title: 'Do outro', revision: 2 });

        await store.retrySync();
        await store.settled();

        expect(server.items.get(ulid)!.title).toBe('Do outro');
        expect(store.state.minhas[0].nome).toBe('Do outro');
    });

    it('«Eliminar» depois de uma criação sem resposta apaga também no servidor', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        server.loseNextResponse();
        store.saveActivity({
            id: 'A1',
            nome: 'Apoio',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await store.settled();
        expect(server.items.size).toBe(1);

        store.removeActivity('A1');
        await store.retrySync();
        await store.settled();

        expect(server.items.size).toBe(0);
        expect(store.state.minhas).toEqual([]);
    });

    it('a 201.ª frase própria é recusada e não fica só na página', () => {
        const store = createClassroomStore('scope-a', {
            transport: fakeServer().transport,
        });
        const phrases = Array.from({ length: 200 }, (_, index) => ({
            id: `P${index}`,
            category: 'leitura' as const,
            text: `Frase ${index}`,
            origin: 'professor' as const,
        }));

        expect(store.updatePhrases({ proprias: phrases })).toBe(true);
        expect(
            store.updatePhrases({
                proprias: [
                    ...phrases,
                    {
                        id: 'P200',
                        category: 'leitura',
                        text: 'A mais',
                        origin: 'professor',
                    },
                ],
            }),
        ).toBe(false);
        expect(store.state.frases.proprias).toHaveLength(200);
    });

    it('apagar uma frase entre muitas faz um só pedido (as outras não se regravam)', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.updatePhrases({
            proprias: Array.from({ length: 5 }, (_, index) => ({
                id: `P${index}`,
                category: 'leitura' as const,
                text: `Frase ${index}`,
                origin: 'professor' as const,
            })),
        });
        await store.settled();
        server.calls.length = 0;

        store.updatePhrases({ proprias: store.state.frases.proprias.slice(1) });
        await store.settled();

        expect(server.calls).toEqual(['delete']);
    });

    it('a linha de estado: pedidos por fazer e a última falha', async () => {
        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        server.goOffline();
        store.updatePrefs({ ambiente: 'noite' });
        await store.settled();
        await Promise.resolve();
        expect(store.sync.pending).toBe(1);
        expect(store.sync.problem).toBe(SYNC_MESSAGES.offline);

        server.goOffline(false);
        await store.retrySync();
        await Promise.resolve();
        expect(store.sync.pending).toBe(0);
        expect(store.sync.problem).toBeNull();
    });
});

describe('dois dispositivos: nada se perde em silêncio (DEC-RESP-20261225-N §5)', () => {
    it('criação sem resposta, alterada noutro dispositivo, e «Eliminar»: volta a versão mais recente com um aviso', async () => {
        const server = fakeServer();
        const notify = vi.fn();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
            notify,
        });

        server.loseNextResponse();
        store.saveActivity({
            id: 'A1',
            nome: 'Daqui',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await store.settled();
        const [ulid, item] = [...server.items.entries()][0];

        server.items.set(ulid, {
            ...item,
            title: 'Do outro dispositivo',
            revision: 2,
        });
        store.removeActivity('A1');
        await store.retrySync();
        await store.settled();

        expect(server.items.has(ulid)).toBe(true);
        expect(store.state.minhas.map((activity) => activity.nome)).toEqual([
            'Do outro dispositivo',
        ]);
        expect(notify).toHaveBeenCalledWith(
            expect.stringContaining('alterado noutro aparelho'),
        );
        expect(notify).not.toHaveBeenCalledWith(SYNC_MESSAGES.changed);

        // Apagá-la outra vez, já a conhecer essa versão, apaga.
        store.removeActivity(ulid);
        await store.settled();
        expect(server.items.size).toBe(0);
    });

    it('«Eliminar» uma frase alterada noutro dispositivo não a apaga: volta a mais recente', async () => {
        const server = fakeServer({
            items: [
                {
                    ulid: '01P',
                    kind: 'phrase',
                    title: 'leitura',
                    body: 'Antiga',
                    duration_minutes: null,
                    ambient: null,
                    position: 0,
                    revision: 1,
                },
            ],
        });
        const store = createClassroomStore('scope-a', {
            account: server.account(),
            transport: server.transport,
        });

        server.items.set('01P', {
            ...server.items.get('01P')!,
            body: 'Nova, do outro',
            revision: 2,
        });
        store.updatePhrases({ proprias: [] });
        await store.settled();

        expect(server.items.has('01P')).toBe(true);
        expect(
            store.state.frases.proprias.map((phrase) => phrase.text),
        ).toEqual(['Nova, do outro']);
    });

    it('a leitura criada noutro dispositivo: em vez de a sobrescrever, o professor escolhe', async () => {
        const server = fakeServer({
            items: [
                {
                    ulid: '01R',
                    kind: 'reading',
                    title: 'Do outro',
                    body: null,
                    duration_minutes: 10,
                    ambient: 'noite',
                    position: 0,
                    revision: 1,
                },
            ],
        });
        // Esta página abriu antes de o outro dispositivo criar a leitura.
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.updateReading({ nome: 'Daqui' });
        await store.settled();

        expect(server.items.get('01R')!.title).toBe('Do outro');
        expect(store.conflicts).toHaveLength(1);
        expect(store.conflicts[0]).toMatchObject({
            kind: 'reading',
            mine: { title: 'Daqui' },
            theirs: { title: 'Do outro' },
        });

        // Outra alteração enquanto o conflito espera: continua sem sobrescrever.
        store.updateReading({ nome: 'Daqui 2' });
        await store.settled();
        expect(server.items.get('01R')!.title).toBe('Do outro');

        store.resolveConflict('01R', 'mine');
        await store.settled();
        expect(server.items.get('01R')!.title).toBe('Daqui 2');
        expect(store.conflicts).toHaveLength(0);
    });

    it('a mensagem final alterada nos dois sítios: «a do outro dispositivo» fica e substitui a daqui', async () => {
        const server = fakeServer({
            items: [
                {
                    ulid: '01C',
                    kind: 'closing',
                    title: null,
                    body: 'Original',
                    duration_minutes: null,
                    ambient: null,
                    position: 0,
                    revision: 1,
                },
            ],
        });
        const store = createClassroomStore('scope-a', {
            account: server.account(),
            transport: server.transport,
        });

        server.items.set('01C', {
            ...server.items.get('01C')!,
            body: 'Do outro',
            revision: 2,
        });
        store.updatePrefs({ agradecimentoProprio: 'Daqui' });
        await store.settled();

        expect(store.conflicts).toHaveLength(1);
        store.resolveConflict('01C', 'theirs');
        expect(store.state.prefs.agradecimentoProprio).toBe('Do outro');
        expect(server.items.get('01C')!.body).toBe('Do outro');
    });

    it('a mesma leitura nos dois sítios não é conflito', async () => {
        const server = fakeServer({
            items: [
                {
                    ulid: '01R',
                    kind: 'reading',
                    title: 'Igual',
                    body: null,
                    duration_minutes: 15,
                    ambient: 'biblioteca',
                    position: 0,
                    revision: 1,
                },
            ],
        });
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.updateReading({ nome: 'Igual' });
        await store.settled();
        expect(store.conflicts).toHaveLength(0);
    });
});

describe('conflitos: nada se envia até à escolha (revisão de 3c9e18d7)', () => {
    const closingAccount = () => ({
        items: [
            {
                ulid: '01C',
                kind: 'closing' as const,
                title: null,
                body: 'Do outro aparelho',
                duration_minutes: null,
                ambient: null,
                position: 0,
                revision: 1,
            },
        ],
    });

    it('mensagem final criada noutro aparelho e depois esvaziada aqui: não se apaga em silêncio', async () => {
        const server = fakeServer(closingAccount());
        // Esta página abriu antes de o outro aparelho a criar.
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.updatePrefs({ agradecimentoProprio: 'Daqui' });
        await store.settled();
        expect(store.conflicts).toHaveLength(1);

        server.calls.length = 0;
        store.updatePrefs({ agradecimentoProprio: '' });
        await store.settled();

        expect(server.calls).toEqual([]);
        expect(server.items.get('01C')!.body).toBe('Do outro aparelho');
        expect(store.conflicts).toHaveLength(1);

        // Escolher «a deste aparelho» (vazia) apaga — com a revisão vista.
        store.resolveConflict('01C', 'mine');
        await store.settled();
        expect(server.items.has('01C')).toBe(false);
    });

    it('depois de adiar, editar a leitura não envia nada (nem 422) e a escolha continua por fazer', async () => {
        const server = fakeServer({
            items: [
                {
                    ulid: '01R',
                    kind: 'reading',
                    title: 'Do outro',
                    body: null,
                    duration_minutes: 10,
                    ambient: 'noite',
                    position: 0,
                    revision: 1,
                },
            ],
        });
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.updateReading({ nome: 'Daqui' });
        await store.settled();
        server.calls.length = 0;

        store.updateReading({ nome: 'Daqui 2' });
        store.updateReading({ amb: 'marcador' });
        await store.settled();

        expect(server.calls).toEqual([]);
        expect(store.conflicts).toHaveLength(1);
        expect(store.sync.problem).toBeNull();
    });

    it('a diferença só de ambiente também é conflito (e as duas versões diferem)', async () => {
        const server = fakeServer({
            items: [
                {
                    ulid: '01R',
                    kind: 'reading',
                    title: 'Leitura individual',
                    body: null,
                    duration_minutes: 15,
                    ambient: 'noite',
                    position: 0,
                    revision: 1,
                },
            ],
        });
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.updateReading({ amb: 'marcador' });
        await store.settled();

        expect(store.conflicts).toHaveLength(1);
        expect(store.conflicts[0].mine.ambient).toBe('marcador');
        expect(store.conflicts[0].theirs.ambient).toBe('noite');
    });
});

describe('apagar com «Anular»', () => {
    it('a atividade sai já da lista; «Anular» devolve-a sem pedido nenhum', async () => {
        vi.useFakeTimers();

        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.saveActivity({
            id: 'A1',
            nome: 'Pares',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        store.saveActivity({
            id: 'A2',
            nome: 'Debate',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await vi.runAllTimersAsync();
        server.calls.length = 0;

        const id = store.state.minhas[1].id;
        const undo = store.removeActivityWithUndo(id);

        expect(store.state.minhas.map((item) => item.nome)).toEqual(['Debate']);
        undo();
        expect(store.state.minhas.map((item) => item.nome)).toEqual([
            'Debate',
            'Pares',
        ]);
        await vi.advanceTimersByTimeAsync(9000);
        expect(server.calls).toEqual([]);
        vi.useRealTimers();
    });

    it('sem ligação: editar, «Eliminar» e «Anular» depois de a fila correr — a edição volta à fila e chega ao servidor', async () => {
        vi.useFakeTimers();

        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.saveActivity({
            id: 'A1',
            nome: 'V1',
            dur: 5,
            instr: '',
            amb: 'pref',
        });
        await vi.runAllTimersAsync();
        const id = store.state.minhas[0].id;

        server.goOffline();
        store.saveActivity({ id, nome: 'V2', dur: 5, instr: '', amb: 'pref' });
        await vi.advanceTimersByTimeAsync(0);
        const undo = store.removeActivityWithUndo(id);

        // A ligação volta e a fila corre (sem o item, que saiu da página).
        server.goOffline(false);
        await store.retrySync();
        undo();
        await vi.runAllTimersAsync();
        await store.settled();

        expect(server.items.get(id)!.title).toBe('V2');
        expect(store.pendingSync).toBe(0);
        vi.useRealTimers();
    });

    it('no limite de 50, apagar e acrescentar dentro dos 8 s não dá 422: o apagar vai primeiro', async () => {
        vi.useFakeTimers();

        const server = fakeServer();
        const notify = vi.fn();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
            notify,
        });

        for (let index = 0; index < 50; index++) {
            store.saveActivity({
                id: `A${index}`,
                nome: `Atividade ${index}`,
                dur: 5,
                instr: '',
                amb: 'pref',
            });
        }

        await vi.runAllTimersAsync();
        store.removeActivityWithUndo(store.state.minhas[0].id);
        expect(
            store.saveActivity({
                id: 'NEW',
                nome: 'Nova',
                dur: 5,
                instr: '',
                amb: 'pref',
            }),
        ).toBe(true);
        await vi.runAllTimersAsync();
        await store.settled();

        expect(notify).not.toHaveBeenCalled();
        expect(
            [...server.items.values()].some((item) => item.title === 'Nova'),
        ).toBe(true);
        expect(
            [...server.items.values()].filter(
                (item) => item.kind === 'activity',
            ),
        ).toHaveLength(50);
        vi.useRealTimers();
    });

    it('sem «Anular», apaga no servidor ao fim de alguns segundos', async () => {
        vi.useFakeTimers();

        const server = fakeServer();
        const store = createClassroomStore('scope-a', {
            transport: server.transport,
        });

        store.updatePhrases({
            proprias: [
                {
                    id: 'P1',
                    category: 'leitura',
                    text: 'Ler é viajar',
                    origin: 'professor',
                },
            ],
            fav: ['P1'],
        });
        await vi.runAllTimersAsync();
        const id = store.state.frases.proprias[0].id;

        store.removePhraseWithUndo(id);
        expect(store.state.frases.proprias).toEqual([]);
        expect(server.items.size).toBe(1);

        await vi.advanceTimersByTimeAsync(8500);
        await vi.runAllTimersAsync();
        expect(server.items.size).toBe(0);
        expect(store.state.frases.fav).toEqual([]);
        vi.useRealTimers();
    });
});

describe('opção C — a atividade em curso: referência sem texto no separador', () => {
    const start = Date.UTC(2026, 11, 23, 9, 0, 0);
    const context = {
        lesson_ulid: 'L1',
        class_label: '7.º B',
        subject: 'Português',
        lesson_number: 3,
        date_label: '23/12',
        ends_at: null,
        summary: 'Leitura orientada do conto.',
        homework: 'Ler o capítulo 2.',
        lesson_url: '/lessons/L1',
    };

    function save(
        cfg: StageConfig,
        options: {
            lessonUlid?: string | null;
            curtain?: boolean;
            account?: ClassroomAccount;
        } = {},
    ) {
        const store = createClassroomStore('restore', {
            account: options.account,
            context,
            transport: fakeServer().transport,
        });

        store.setRun(
            createSession(cfg, start, {
                ambient: 'minimal',
                showClock: false,
                lessonUlid:
                    options.lessonUlid === undefined
                        ? 'L1'
                        : options.lessonUlid,
                curtain: options.curtain ?? true,
                phrase: { id: 'start', text: 'Frase inicial da atividade' },
            }),
        );

        // setRun carimba savedAt com o relógio real: fixa-o para o teste.
        const raw = JSON.parse(
            sessionStorage.getItem(runStorageKey('restore'))!,
        );

        raw.savedAt = start;
        sessionStorage.setItem(runStorageKey('restore'), JSON.stringify(raw));
    }

    const reload = (
        lessonUlid: string | null,
        now: number,
        account?: ClassroomAccount,
        withContext = true,
    ) => {
        const store = createClassroomStore('restore', {
            account,
            context: withContext ? context : null,
            transport: fakeServer().transport,
        });

        store.load(lessonUlid, now);

        return store;
    };

    it('a referência guardada não tem texto: nem o sumário, nem a mensagem, nem a frase', () => {
        save(summaryConfig(context));
        expect(sessionStorage.getItem(runStorageKey('restore'))).not.toContain(
            'Leitura orientada',
        );
        save(messageConfig('Martim e Eva: falar comigo no fim.'));

        const raw = sessionStorage.getItem(runStorageKey('restore'))!;

        expect(raw).not.toContain('Martim');
        expect(raw).not.toContain('Frase inicial');
        expect(localStorage.length).toBe(0);
    });

    it('o sumário retoma-se com o texto da aula, que a página voltou a receber', () => {
        save(summaryConfig(context));

        const store = reload('L1', start + 60_000);

        expect(store.state.run?.cfg.text).toBe('Leitura orientada do conto.');
        expect(store.restoredWithoutText).toBe(false);
    });

    it('uma atividade minha retoma-se com o texto da conta', () => {
        const account: ClassroomAccount = {
            preferences: null,
            revision: 0,
            items: [
                {
                    ulid: '01A',
                    kind: 'activity',
                    title: 'Pares',
                    body: 'Ler a página 12.',
                    duration_minutes: 10,
                    ambient: null,
                    position: 0,
                    revision: 1,
                },
            ],
        };

        save(
            myActivityConfig({
                id: '01A',
                nome: 'Pares',
                dur: 10,
                instr: 'Ler a página 12.',
                amb: 'pref',
            }),
            { account },
        );

        const store = reload('L1', start + 60_000, account);

        expect(store.state.run?.cfg.instructions).toBe('Ler a página 12.');
        expect(store.state.run?.cfg.name).toBe('Pares');
    });

    it('uma mensagem escrita no momento não se retoma com texto', () => {
        save(messageConfig('Martim e Eva: falar comigo no fim.'));

        const store = reload('L1', start + 60_000);

        expect(store.restoredWithoutText).toBe(true);
        expect(JSON.stringify(store.state.run)).not.toContain('Martim');
    });

    it('uma atividade «só desta vez» retoma o tempo, sem o nome nem as instruções', () => {
        save(
            onceActivityConfig({
                nome: 'Apoio ao Martim',
                dur: 10,
                instr: 'Ver o Martim',
                amb: 'pref',
            }),
        );

        const store = reload('L1', start + 60_000);

        expect(store.restoredWithoutText).toBe(true);
        expect(store.state.run?.kind).toBe('timer');
        expect(JSON.stringify(store.state.run)).not.toContain('Martim');
    });

    it('o sumário de uma aula que já não vem na página não se retoma', () => {
        save(summaryConfig(context));
        expect(
            reload('L1', start + 60_000, undefined, false).state.run,
        ).toBeNull();
    });

    it('restores the session of the same lesson, with the curtain', () => {
        save(readingConfig(defaultState()));
        expect(reload('L1', start + 60_000).state.run?.curtain).toBe(true);
    });

    it('discards a session of another lesson, and the curtain with it', () => {
        save(readingConfig(defaultState()));

        const store = reload('L2', start + 60_000);

        expect(store.state.run).toBeNull();
        expect(sessionStorage.getItem(runStorageKey('restore'))).toBeNull();
    });

    it('discards a session saved more than 4 h ago', () => {
        save(readingConfig(defaultState()), { lessonUlid: null });
        expect(reload(null, start + 4 * 3_600_000 + 1).state.run).toBeNull();
    });

    it('discards a countdown that ended more than 30 min ago', () => {
        save(quickTimerConfig(defaultState(), 10));
        expect(reload('L1', start + 41 * 60_000).state.run).toBeNull();
        save(quickTimerConfig(defaultState(), 10));
        expect(reload('L1', start + 20 * 60_000).state.run).not.toBeNull();
    });

    it('survives corrupted JSON and wrong versions', () => {
        sessionStorage.setItem(runStorageKey('restore'), '{not json');
        expect(reload('L1', start).state.run).toBeNull();

        sessionStorage.setItem(
            runStorageKey('restore'),
            JSON.stringify({ v: 1 }),
        );
        expect(reload('L1', start).state.run).toBeNull();
    });
});

describe('opção C — ao terminar a sessão e «Esquecer este computador»', () => {
    it('terminar a sessão apaga a atividade em curso (de todos) e a chave antiga; o equipamento fica', () => {
        sessionStorage.setItem(runStorageKey('a'), '{}');
        sessionStorage.setItem(runStorageKey('b'), '{}');
        sessionStorage.setItem('outra.chave', 'fica');
        localStorage.setItem(`${LEGACY_STORAGE_PREFIX}:a`, '{"v":1}');
        localStorage.setItem(DEVICE_STORAGE_KEY, '{"volume":0.2}');

        forgetClassroomBrowserData();

        expect(sessionStorage.getItem(runStorageKey('a'))).toBeNull();
        expect(sessionStorage.getItem(runStorageKey('b'))).toBeNull();
        expect(sessionStorage.getItem('outra.chave')).toBe('fica');
        expect(localStorage.getItem(`${LEGACY_STORAGE_PREFIX}:a`)).toBeNull();
        expect(localStorage.getItem(DEVICE_STORAGE_KEY)).not.toBeNull();
    });

    it('«Esquecer este computador» apaga também o equipamento', () => {
        localStorage.setItem(DEVICE_STORAGE_KEY, '{"volume":0.2}');
        forgetThisDevice();
        expect(localStorage.getItem(DEVICE_STORAGE_KEY)).toBeNull();
    });
});

describe('fila de gravação', () => {
    it('um pedido de cada vez, pela ordem', async () => {
        const order: number[] = [];
        const queue = createSyncQueue(() => undefined);

        await Promise.all([
            queue.push(async () => {
                await new Promise((resolve) => setTimeout(resolve, 5));
                order.push(1);

                return 'done';
            }),
            queue.push(async () => {
                order.push(2);

                return 'done';
            }),
        ]);
        await queue.idle();

        expect(order).toEqual([1, 2]);
    });
});
