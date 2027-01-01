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
        payload: ClassroomItemPayload & { client_key?: string },
    ): Promise<SyncResult<{ item: ClassroomAccountItem }>>;
    updateItem(
        ulid: string,
        payload: ClassroomItemPayload & { revision: number },
    ): Promise<SyncResult<{ item: ClassroomAccountItem }>>;
    deleteItem(ulid: string, revision?: number): Promise<SyncResult<null>>;
};

/**
 * Uma chave aleatória (UUID v4) para cada criação: se a resposta se perder e o
 * pedido se repetir, o servidor devolve o item já criado em vez de o duplicar.
 * O `crypto.randomUUID` só existe em contextos seguros; fora deles, o mesmo a
 * partir de `getRandomValues`.
 */
export function newClientKey(): string {
    if (
        typeof crypto !== 'undefined' &&
        typeof crypto.randomUUID === 'function'
    ) {
        return crypto.randomUUID();
    }

    const bytes = new Uint8Array(16);

    crypto.getRandomValues(bytes);
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;

    const hex = [...bytes].map((byte) => byte.toString(16).padStart(2, '0'));

    return `${hex.slice(0, 4).join('')}-${hex.slice(4, 6).join('')}-${hex.slice(6, 8).join('')}-${hex.slice(8, 10).join('')}-${hex.slice(10).join('')}`;
}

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
    scope: string,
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
                // O servidor recusa (409) se outra pessoa entretanto entrou neste navegador.
                'X-Classroom-Scope': scope,
            },
            body: body === undefined ? undefined : JSON.stringify(body),
        });

        // Redirecionado para uma página (sessão terminada, conta desligada): não gravou.
        if (response.redirected) {
            return { ok: false, status: 401, data: null };
        }

        const data =
            response.status === 204
                ? null
                : await response.json().catch(() => undefined);

        if (data === undefined) {
            return {
                ok: false,
                status: response.ok ? 401 : response.status,
                data: null,
            };
        }

        return response.ok
            ? { ok: true, data: data as T }
            : { ok: false, status: response.status, data };
    } catch {
        // Sem ligação: status 0.
        return { ok: false, status: 0, data: null };
    }
}

export function createHttpTransport(scope: string): ClassroomTransport {
    return {
        saveSettings: (preferences, revision) =>
            send(scope, 'PUT', '/sala-de-aula/preferencias', {
                preferences,
                revision,
            }),
        createItem: (payload) =>
            send(scope, 'POST', '/sala-de-aula/itens', payload),
        updateItem: (ulid, payload) =>
            send(
                scope,
                'PUT',
                `/sala-de-aula/itens/${encodeURIComponent(ulid)}`,
                payload,
            ),
        // Com a revisão vista: o servidor recusa (409) apagar o que outro
        // dispositivo alterou entretanto.
        deleteItem: (ulid, revision) =>
            send(
                scope,
                'DELETE',
                `/sala-de-aula/itens/${encodeURIComponent(ulid)}${revision !== undefined ? `?revision=${revision}` : ''}`,
            ),
    };
}

/** Mensagens ao professor (pt-PT, sem «tu» nem «você»). */
export const SYNC_MESSAGES = {
    offline:
        'Sem ligação: a alteração à Sala de Aula fica por guardar. Volta a tentar-se quando houver ligação.',
    unavailable:
        'Não foi possível guardar a alteração à Sala de Aula. Volta a tentar-se daqui a pouco; não feche a página entretanto.',
    changed:
        'A sessão mudou desde que a página foi aberta: a alteração à Sala de Aula não foi guardada.',
    expired:
        'A sessão terminou: a alteração à Sala de Aula não foi guardada. Depois de voltar a entrar, é preciso repeti-la.',
    refused: 'A alteração à Sala de Aula não foi aceite e não ficou guardada.',
    legalAcceptance:
        'Para guardar alterações à Sala de Aula, aceite primeiro as condições de utilização atualizadas. A alteração fica por guardar.',
} as const;

/**
 * Uma fila de pedidos, um de cada vez. Se um pedido falha por falta de ligação
 * (ou erro do servidor), fica à cabeça e volta a tentar-se sozinho, com intervalos
 * crescentes (5 s até 60 s), a cada alteração nova e com `retry()` (a página
 * chama-o quando a ligação volta). Uma sessão expirada (401/419) ou uma
 * recusa (403/422) não se repetem: o pedido sai da fila e avisa-se. O texto nunca
 * fica guardado no navegador à espera — fica só na memória desta página.
 */
export function createSyncQueue(
    notify: (message: string) => void,
    delays: readonly number[] = [5_000, 15_000, 30_000, 60_000],
) {
    // `hold`: fica à cabeça, sem novas tentativas sozinhas, até uma alteração nova ou uma chamada a `retry()` (a página
    // chama-o quando a ligação volta). A Sala de Aula ainda não tem ligação para aceitar as condições (docs/legal.md).
    type Job = () => Promise<'done' | 'retry' | 'drop' | 'hold'>;
    const jobs: Job[] = [];
    let current: Promise<void> | null = null;
    let blocked = false;
    let attempts = 0;
    let notified = false;
    let timer: ReturnType<typeof setTimeout> | null = null;

    function scheduleRetry(): void {
        if (timer || delays.length === 0) {
            return;
        }

        const delay = delays[Math.min(attempts, delays.length - 1)];

        attempts += 1;
        timer = setTimeout(() => {
            timer = null;
            blocked = false;
            void drain();
        }, delay);
    }

    function unblock(): void {
        blocked = false;

        if (timer) {
            clearTimeout(timer);
            timer = null;
        }
    }

    async function run(): Promise<void> {
        while (jobs.length > 0 && !blocked) {
            let outcome: 'done' | 'retry' | 'drop' | 'hold';

            try {
                outcome = await jobs[0]();
            } catch {
                outcome = 'retry';
            }

            if (outcome === 'retry') {
                blocked = true;
                scheduleRetry();
                break;
            }

            if (outcome === 'hold') {
                blocked = true;
                break;
            }

            attempts = 0;
            notified = false;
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
            // Uma alteração nova é também uma nova tentativa para o que esperava.
            unblock();

            return drain();
        },
        retry(): Promise<void> {
            unblock();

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
        failure(status: number, data?: unknown): 'retry' | 'drop' | 'hold' {
            // As condições de utilização por aceitar: o pedido não se perde em silêncio — fica na fila e diz porquê.
            if (
                status === 403 &&
                typeof data === 'object' &&
                data !== null &&
                (data as { reason?: unknown }).reason === 'legal_acceptance'
            ) {
                notify(SYNC_MESSAGES.legalAcceptance);

                return 'hold';
            }

            if (status === 0 || status >= 500) {
                if (!notified) {
                    notified = true;
                    notify(
                        status === 0
                            ? SYNC_MESSAGES.offline
                            : SYNC_MESSAGES.unavailable,
                    );
                }

                return 'retry';
            }

            notify(
                status === 401 || status === 419
                    ? SYNC_MESSAGES.expired
                    : status === 409
                      ? SYNC_MESSAGES.changed
                      : SYNC_MESSAGES.refused,
            );

            return 'drop';
        },
    };
}

export type SyncQueue = ReturnType<typeof createSyncQueue>;
