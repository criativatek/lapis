/**
 * O que a Sala de Aula deixa no navegador e como se apaga (opção C). Um módulo
 * pequeno de propósito: o menu do utilizador importa-o para limpar ao terminar
 * a sessão, sem trazer a Sala de Aula toda para o resto da aplicação.
 */

/** A chave antiga (tudo, com textos, no localStorage): apaga-se ao abrir a página. */
export const LEGACY_STORAGE_PREFIX = 'lapispro.classroom.v1';
/** A configuração do equipamento: sem pessoa, sem texto. */
export const DEVICE_STORAGE_KEY = 'lapispro.classroom.device.v2';
/** A referência da atividade em curso, no sessionStorage do separador. */
export const RUN_STORAGE_PREFIX = 'lapispro.classroom.run.v2';

export function runStorageKey(scope: string): string {
    return `${RUN_STORAGE_PREFIX}:${scope}`;
}

function resolve(
    kind: 'local' | 'session',
    storage?: Storage | null,
): Storage | null {
    if (storage !== undefined) {
        return storage;
    }

    try {
        if (typeof window === 'undefined') {
            return null;
        }

        return kind === 'local' ? window.localStorage : window.sessionStorage;
    } catch {
        return null;
    }
}

function keysStartingWith(target: Storage, prefix: string): string[] {
    const keys: string[] = [];

    for (let index = 0; index < target.length; index++) {
        const key = target.key(index);

        if (key?.startsWith(prefix)) {
            keys.push(key);
        }
    }

    return keys;
}

function removeKeys(target: Storage | null, prefix: string): void {
    if (!target) {
        return;
    }

    try {
        for (const key of keysStartingWith(target, prefix)) {
            target.removeItem(key);
        }
    } catch {
        // Bloqueado: não havia nada para apagar.
    }
}

// ── Limpezas ────────────────────────────────────────────

/**
 * Ao abrir a página: a chave `v1` (com textos, de qualquer pessoa que tenha usado
 * este navegador) apaga-se. Não se migra para lado nenhum: com a flag desligada
 * não houve uso real.
 */
export function purgeLegacyClassroomStorage(storage?: Storage | null): void {
    removeKeys(resolve('local', storage), `${LEGACY_STORAGE_PREFIX}:`);
}

/**
 * Ao terminar a sessão: apaga a referência da atividade em curso deste
 * separador (de qualquer pessoa) e o que restasse da versão antiga. A
 * configuração do equipamento fica: não é de ninguém e não tem texto.
 */
export function forgetClassroomBrowserData(
    storages: { local?: Storage | null; session?: Storage | null } = {},
): void {
    removeKeys(resolve('session', storages.session), RUN_STORAGE_PREFIX);
    purgeLegacyClassroomStorage(storages.local);
}

/** «Esquecer este computador»: também a configuração do equipamento. */
export function forgetThisDevice(
    storages: { local?: Storage | null; session?: Storage | null } = {},
): void {
    forgetClassroomBrowserData(storages);

    const local = resolve('local', storages.local);

    try {
        local?.removeItem(DEVICE_STORAGE_KEY);
    } catch {
        // Bloqueado: nada a apagar.
    }
}
