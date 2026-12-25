import type { Ref } from 'vue';
import { computed, reactive } from 'vue';
import type { DemoEntryPreference } from '@/lib/demoEntry';
import { readDemoEntry, writeDemoEntry } from '@/lib/demoEntry';

/**
 * A preferência dos percursos de entrada, partilhada pelos dois sítios do
 * Painel que a leem (os percursos no topo e a ligação discreta no fim): os dois
 * mudam juntos, sem esperar por uma nova visita. Ver `lib/demoEntry.ts`.
 */
const preferences = reactive(new Map<string, DemoEntryPreference>());

function current(key: string): DemoEntryPreference {
    if (!preferences.has(key)) {
        preferences.set(key, readDemoEntry(key));
    }

    return preferences.get(key) as DemoEntryPreference;
}

function update(key: string, change: Partial<DemoEntryPreference>): void {
    const next = { ...current(key), ...change };
    preferences.set(key, next);
    writeDemoEntry(key, next);
}

export function useDemoEntry(storageKey: Ref<string>) {
    const preference = computed(() => current(storageKey.value));

    return {
        explored: computed(() => preference.value.explored),
        hidden: computed(() => preference.value.hidden),
        /** «Explorar livremente»: os percursos saem do topo; a demonstração continua à distância da ligação discreta. */
        explore: (): void => update(storageKey.value, { explored: true }),
        /** «Ocultar a demonstração». Não apaga nada: não há nada guardado da demonstração. */
        hide: (): void => update(storageKey.value, { hidden: true }),
        /** Retomar: a ligação discreta volta. */
        show: (): void => update(storageKey.value, { hidden: false }),
    };
}

/** Só para os testes: esquece o que foi lido do storage. */
export function resetDemoEntryForTests(): void {
    preferences.clear();
}
