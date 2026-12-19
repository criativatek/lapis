import { computed, shallowRef } from 'vue';

/**
 * Anular / Refazer, pequeno e genérico (E16 — Produtividade docente).
 *
 * Não é um sistema de anulação da aplicação: guarda, para UM contexto de trabalho (a grelha de um
 * elemento de avaliação), as últimas alterações a valores identificados por uma chave. Quem o usa
 * continua a ser dono da gravação: anular/refazer chamam `apply`, que deve passar pelo mesmo caminho
 * que a edição normal (marcar por guardar, gravação automática, validações do servidor).
 *
 * - Uma entrada pode ter várias alterações (ação em bloco): anula-se e refaz-se de uma vez.
 * - Uma ação nova depois de anular descarta o que havia para refazer.
 * - Antes de aplicar, compara o valor ATUAL de cada chave com o esperado (o `after` ao anular, o
 *   `before` ao refazer). Se algum divergir (alteração concorrente, resposta do servidor, outro
 *   separador), nada é aplicado, a entrada é descartada e devolve-se `conflict`.
 * - Nada persiste: vive enquanto o componente viver; `clear()` limpa ao mudar de contexto.
 */
export type UndoChange<V> = { key: string; before: V; after: V };

export type UndoEntry<V> = { label: string; changes: UndoChange<V>[] };

export type UndoOutcome =
    | { status: 'empty' }
    | { status: 'conflict'; label: string }
    | { status: 'refused'; label: string; reason: string }
    | { status: 'applied'; label: string; count: number };

export type UndoHistoryOptions<V> = {
    /** O valor atual de uma chave (o que está em ecrã/estado local). */
    read: (key: string) => V;
    /** Escreve um valor, pelo caminho normal de gravação. */
    apply: (key: string, value: V) => void;
    equals?: (first: V, second: V) => boolean;
    /** Recusa uma entrada inteira (permissões, bloqueios); devolve o motivo ou `null` se pode aplicar. */
    refuse?: (changes: UndoChange<V>[]) => string | null;
    /** Máximo de entradas guardadas; as mais antigas saem primeiro. */
    limit?: number;
};

export const DEFAULT_UNDO_LIMIT = 100;

export function useUndoHistory<V>(options: UndoHistoryOptions<V>) {
    const equals = options.equals ?? ((first: V, second: V) => JSON.stringify(first) === JSON.stringify(second));
    const limit = options.limit ?? DEFAULT_UNDO_LIMIT;

    const undoStack = shallowRef<UndoEntry<V>[]>([]);
    const redoStack = shallowRef<UndoEntry<V>[]>([]);

    const canUndo = computed(() => undoStack.value.length > 0);
    const canRedo = computed(() => redoStack.value.length > 0);
    const undoLabel = computed(() => undoStack.value.at(-1)?.label ?? null);
    const redoLabel = computed(() => redoStack.value.at(-1)?.label ?? null);

    /** Regista uma alteração (ou um bloco). Alterações sem efeito não entram; uma ação nova limpa o «refazer». */
    function record(label: string, changes: UndoChange<V>[]): void {
        const effective = changes.filter((change) => !equals(change.before, change.after));

        if (effective.length === 0) {
            return;
        }

        undoStack.value = [...undoStack.value, { label, changes: effective }].slice(-limit);

        redoStack.value = [];
    }

    function run(from: typeof undoStack, to: typeof undoStack, direction: 'undo' | 'redo'): UndoOutcome {
        const entry = from.value.at(-1);

        if (entry === undefined) {
            return { status: 'empty' };
        }

        const expected = (change: UndoChange<V>) => (direction === 'undo' ? change.after : change.before);
        const target = (change: UndoChange<V>) => (direction === 'undo' ? change.before : change.after);

        const refusal = options.refuse?.(entry.changes) ?? null;

        if (refusal !== null) {
            // A entrada fica onde está: o bloqueio pode levantar-se, e nada mudou.
            return { status: 'refused', label: entry.label, reason: refusal };
        }

        if (entry.changes.some((change) => !equals(options.read(change.key), expected(change)))) {
            from.value = from.value.slice(0, -1);

            return { status: 'conflict', label: entry.label };
        }

        for (const change of entry.changes) {
            options.apply(change.key, target(change));
        }

        from.value = from.value.slice(0, -1);
        to.value = [...to.value, entry];

        return { status: 'applied', label: entry.label, count: entry.changes.length };
    }

    const undo = (): UndoOutcome => run(undoStack, redoStack, 'undo');
    const redo = (): UndoOutcome => run(redoStack, undoStack, 'redo');

    function clear(): void {
        undoStack.value = [];
        redoStack.value = [];
    }

    return { canUndo, canRedo, undoLabel, redoLabel, record, undo, redo, clear };
}

export type UndoShortcut = 'undo' | 'redo';

/**
 * Que ação pede um atalho de teclado: Ctrl/Cmd+Z anula; Ctrl/Cmd+Shift+Z e Ctrl+Y refazem.
 * (Cmd+Y fica de fora: no macOS abre o histórico do browser.) Com Alt, ou sem Ctrl/Cmd, não é connosco.
 */
export function undoShortcutFor(event: Pick<KeyboardEvent, 'key' | 'ctrlKey' | 'metaKey' | 'shiftKey' | 'altKey'>): UndoShortcut | null {
    if (event.altKey || !(event.ctrlKey || event.metaKey)) {
        return null;
    }

    const key = event.key.toLowerCase();

    if (key === 'z') {
        return event.shiftKey ? 'redo' : 'undo';
    }

    if (key === 'y' && event.ctrlKey && !event.metaKey && !event.shiftKey) {
        return 'redo';
    }

    return null;
}

/** Um campo onde se escreve texto: aí o Ctrl+Z nativo do browser é de quem escreve. */
export function isTextEditingTarget(target: EventTarget | null): boolean {
    if (!(target instanceof HTMLElement)) {
        return false;
    }

    if (target.isContentEditable || target instanceof HTMLTextAreaElement) {
        return true;
    }

    if (target instanceof HTMLInputElement) {
        return !['checkbox', 'radio', 'button', 'submit', 'reset', 'range', 'color', 'file', 'image'].includes(target.type);
    }

    return false;
}
