import { onBeforeUnmount, ref } from 'vue';

/**
 * Uma leitura pedida só quando alguém a abre: a lista de medidas é longa e cada uma destas pede o
 * cálculo da turma. Um pedido novo abandona o anterior.
 */
export function useLazyJson<T>(url: () => string) {
    const data = ref<T | null>(null);
    const failed = ref(false);
    let controller: AbortController | null = null;

    async function load(): Promise<void> {
        controller?.abort();
        const request = new AbortController();
        controller = request;
        failed.value = false;

        try {
            const reply = await fetch(url(), {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: request.signal,
            });

            if (!reply.ok) {
                throw new Error(String(reply.status));
            }

            data.value = (await reply.json()) as T;
        } catch {
            failed.value = controller === request && !request.signal.aborted;
        }
    }

    onBeforeUnmount(() => controller?.abort());

    return { data, failed, load };
}
