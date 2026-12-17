import { onBeforeUnmount, onMounted, ref } from 'vue';
import type { Ref } from 'vue';
import { consumeRedraw, onPersistedRestore } from '@/lib/historyRestoration';

/**
 * Para páginas com nomes, respostas ou códigos de acesso, abertas em computadores
 * partilhados: o que o browser repõe («Atrás», separador reaberto, bfcache) não
 * se mostra. A página é pedida outra vez ao servidor, que diz se ainda pode ser
 * vista. Devolve `true` enquanto o que há no ecrã não é para mostrar.
 */
export function useServerCopyOnly(): Ref<boolean> {
    const stale = ref(consumeRedraw());
    let stop: (() => void) | null = null;

    function ask(): void {
        stale.value = true;
        window.location.reload();
    }

    if (stale.value) {
        ask();
    }

    onMounted(() => {
        stop = onPersistedRestore(ask);
    });
    onBeforeUnmount(() => stop?.());

    return stale;
}
