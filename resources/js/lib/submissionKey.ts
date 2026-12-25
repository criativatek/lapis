/**
 * Uma chave por composição de um formulário de registo (Fase 0, submissões repetidas).
 *
 * O servidor só grava uma vez cada chave: o duplo toque e o reenvio depois de uma falha de
 * ligação chegam com a mesma e não criam um segundo registo. A chave só se renova quando o
 * formulário recomeça (depois de guardar, ou ao limpá-lo).
 *
 * `crypto.randomUUID` só existe em contexto seguro (HTTPS ou localhost); `getRandomValues`
 * existe sempre, e é o que se usa quando falta o primeiro.
 */
export function newSubmissionKey(): string {
    const cryptoApi = globalThis.crypto;

    if (cryptoApi?.randomUUID) {
        return cryptoApi.randomUUID();
    }

    if (cryptoApi?.getRandomValues) {
        const bytes = cryptoApi.getRandomValues(new Uint8Array(16));

        return Array.from(bytes, (byte) =>
            byte.toString(16).padStart(2, '0'),
        ).join('');
    }

    return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}-${Math.random().toString(36).slice(2)}`;
}
