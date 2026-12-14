import { onBeforeUnmount, ref, watch } from 'vue';
import type { AssessmentAdaptations } from '@/lib/assessmentAdaptations';

const DELAY_MS = 300;

/**
 * As adaptações em vigor na data que o professor tem no formulário, ANTES de gravar.
 *
 * SÓ A ÚLTIMA DATA CONTA: cada mudança aborta o pedido anterior, e enquanto a resposta da data
 * nova não chega não fica à vista a de outra — uma lista de outra data seria uma lista errada.
 * Uma falha nunca impede preparar o elemento: diz-se, e pode tentar-se outra vez.
 */
export function useElementAdaptations(options: {
    classUlid: () => string;
    date: () => string;
    /** O elemento já gravado, quando existe: traz os pedidos de colaboração feitos a partir dele. */
    element?: () => string | undefined;
    /** A leitura que veio com a página e a data dela: nessa data não se volta a perguntar. */
    initial?: AssessmentAdaptations;
    initialDate?: string;
}) {
    const adaptations = ref<AssessmentAdaptations | null>(options.initial ?? null);
    const loading = ref(false);
    const failed = ref(false);

    let timer: ReturnType<typeof setTimeout> | null = null;
    let controller: AbortController | null = null;

    function cancel(): void {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }

        controller?.abort();
        controller = null;
        loading.value = false;
    }

    async function load(): Promise<void> {
        cancel();
        const request = new AbortController();
        controller = request;
        loading.value = true;
        failed.value = false;

        const query = new URLSearchParams({ data: options.date() });
        const element = options.element?.();

        if (element) {
            query.set('elemento', element);
        }

        try {
            const reply = await fetch(`/classes/${options.classUlid()}/instruments/adaptacoes?${query}`, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: request.signal,
            });

            if (!reply.ok) {
                throw new Error(String(reply.status));
            }

            const body = (await reply.json()) as { adaptations: AssessmentAdaptations | null };

            if (controller === request) {
                adaptations.value = body.adaptations;
                loading.value = false;
            }
        } catch {
            if (controller === request) {
                failed.value = true;
                loading.value = false;
            }
        }
    }

    watch(
        [options.classUlid, options.date] as const,
        ([, date], previous) => {
            if (previous[1] === undefined && date === options.initialDate) {
                return;
            }

            cancel();
            failed.value = false;
            adaptations.value = null;

            // Uma data a meio de ser escrita («0002-01-14») ainda não é a data do elemento.
            if (/^[12]\d{3}-\d{2}-\d{2}$/.test(date)) {
                timer = setTimeout(() => void load(), DELAY_MS);
            }
        },
        { immediate: true },
    );

    onBeforeUnmount(cancel);

    return { adaptations, loading, failed, retry: load };
}
