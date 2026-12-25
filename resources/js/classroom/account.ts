/**
 * A ligação da Sala de Aula à CONTA do professor (opção C): as preferências e os
 * textos reutilizáveis (frases próprias, mensagem de fecho, leitura, «As minhas
 * atividades») gravam-se no servidor, ligados à pessoa. O navegador fica sem
 * nenhum texto do professor.
 *
 * Cada alteração é um pedido; o temporizador e a projeção não fazem pedidos.
 * Os pedidos seguem uma fila, um de cada vez e pela ordem em que se fizeram (um
 * item criado ainda sem ulid pode ser alterado logo a seguir).
 */

export type ClassroomItemKind = 'phrase' | 'activity' | 'reading' | 'closing';

export type ClassroomAccountItem = {
    ulid: string;
    kind: ClassroomItemKind;
    /** Numa frase, a categoria; numa atividade ou leitura, o nome. */
    title: string | null;
    body: string | null;
    duration_minutes: number | null;
    ambient: string | null;
    position: number;
    revision: number;
};

export type ClassroomAccount = {
    preferences: Record<string, unknown> | null;
    revision: number;
    items: ClassroomAccountItem[];
};

export type ClassroomItemPayload = Omit<
    ClassroomAccountItem,
    'ulid' | 'revision'
>;

export type SyncResult<T> =
    { ok: true; data: T } | { ok: false; status: number; data: unknown };

/** O transporte, separado para se poder simular nos testes. */
export type ClassroomTransport = {
    saveSettings(
        preferences: Record<string, unknown>,
        revision: number,
    ): Promise<
        SyncResult<{ preferences: Record<string, unknown>; revision: number }>
    >;
    createItem(
        payload: ClassroomItemPayload,
    ): Promise<SyncResult<{ item: ClassroomAccountItem }>>;
    updateItem(
        ulid: string,
        payload: ClassroomItemPayload & { revision: number },
    ): Promise<SyncResult<{ item: ClassroomAccountItem }>>;
    deleteItem(ulid: string): Promise<SyncResult<null>>;
};

export function emptyAccount(): ClassroomAccount {
    return { preferences: null, revision: 0, items: [] };
}

function xsrfToken(): string {
    if (typeof document === 'undefined') {
        return '';
    }

    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

async function send<T>(
    method: 'POST' | 'PUT' | 'DELETE',
    url: string,
    body?: unknown,
): Promise<SyncResult<T>> {
    try {
        const response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': xsrfToken(),
            },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        const data =
            response.status === 204
                ? null
                : await response.json().catch(() => null);

        return response.ok
            ? { ok: true, data: data as T }
            : { ok: false, status: response.status, data };
    } catch {
        // Sem ligação: status 0.
        return { ok: false, status: 0, data: null };
    }
}

export const httpTransport: ClassroomTransport = {
    saveSettings: (preferences, revision) =>
        send('PUT', '/sala-de-aula/preferencias', { preferences, revision }),
    createItem: (payload) => send('POST', '/sala-de-aula/itens', payload),
    updateItem: (ulid, payload) =>
        send('PUT', `/sala-de-aula/itens/${encodeURIComponent(ulid)}`, payload),
    deleteItem: (ulid) =>
        send('DELETE', `/sala-de-aula/itens/${encodeURIComponent(ulid)}`),
};

/** Mensagens ao professor (pt-PT, sem «tu» nem «você»). */
export const SYNC_MESSAGES = {
    offline:
        'Sem ligação: a alteração à Sala de Aula fica por guardar. Volta a tentar-se quando houver ligação.',
    expired:
        'A sessão terminou: a alteração à Sala de Aula não foi guardada. Depois de voltar a entrar, é preciso repeti-la.',
    refused: 'A alteração à Sala de Aula não foi aceite e não ficou guardada.',
} as const;

/**
 * Uma fila de pedidos, um de cada vez. Se um pedido falha por falta de ligação
 * (ou erro do servidor), fica à cabeça e volta a tentar-se com `retry()` (a
 * página chama-o quando a ligação volta). Uma sessão expirada (401/419) ou uma
 * recusa (403/422) não se repetem: o pedido sai da fila e avisa-se. O texto nunca
 * fica guardado no navegador à espera — fica só na memória desta página.
 */
export function createSyncQueue(notify: (message: string) => void) {
    type Job = () => Promise<'done' | 'retry' | 'drop'>;
    const jobs: Job[] = [];
    let current: Promise<void> | null = null;
    let blocked = false;

    async function run(): Promise<void> {
        while (jobs.length > 0 && !blocked) {
            let outcome: 'done' | 'retry' | 'drop';

            try {
                outcome = await jobs[0]();
            } catch {
                outcome = 'retry';
            }

            if (outcome === 'retry') {
                blocked = true;
                break;
            }

            jobs.shift();
        }
    }

    /** Um só ciclo de cada vez; quem chega a meio espera pelo mesmo. */
    function drain(): Promise<void> {
        current ??= run().finally(() => {
            current = null;

            // Um pedido que chegou mesmo no fim do ciclo não fica esquecido.
            if (jobs.length > 0 && !blocked) {
                void drain();
            }
        });

        return current;
    }

    return {
        push(job: Job): Promise<void> {
            jobs.push(job);

            return drain();
        },
        retry(): Promise<void> {
            blocked = false;

            return drain();
        },
        /** Resolve quando a fila esvazia ou para à espera de ligação (testes). */
        idle(): Promise<void> {
            return drain();
        },
        get pending(): number {
            return jobs.length;
        },
        /** Classifica uma falha e avisa uma vez. */
        failure(status: number): 'retry' | 'drop' {
            if (status === 0 || status >= 500) {
                if (!blocked) {
                    notify(SYNC_MESSAGES.offline);
                }

                return 'retry';
            }

            notify(
                status === 401 || status === 419
                    ? SYNC_MESSAGES.expired
                    : SYNC_MESSAGES.refused,
            );

            return 'drop';
        },
    };
}

export type SyncQueue = ReturnType<typeof createSyncQueue>;
