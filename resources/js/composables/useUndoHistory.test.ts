import { describe, expect, it } from 'vitest';

import { DEFAULT_UNDO_LIMIT, isTextEditingTarget, undoShortcutFor, useUndoHistory } from './useUndoHistory';

function setup(options: { limit?: number; refuse?: (keys: string[]) => string | null } = {}) {
    const store: Record<string, number | null> = { a: 1, b: 2 };
    const writes: string[] = [];
    const history = useUndoHistory<number | null>({
        read: (key) => store[key] ?? null,
        apply: (key, value) => {
            store[key] = value;
            writes.push(key);
        },
        limit: options.limit,
        refuse: options.refuse ? (changes) => options.refuse!(changes.map((change) => change.key)) : undefined,
    });

    function set(key: string, value: number | null, label = `set ${key}`): void {
        const before = store[key] ?? null;

        store[key] = value;
        history.record(label, [{ key, before, after: value }]);
    }

    return { store, writes, history, set };
}

describe('useUndoHistory', () => {
    it('undoes and redoes several successive changes in order', () => {
        const { store, history, set } = setup();

        set('a', 5);
        set('a', 9);
        set('b', 7);

        expect(history.undo()).toMatchObject({ status: 'applied', label: 'set b' });
        expect(history.undo()).toMatchObject({ status: 'applied', label: 'set a' });
        expect(store).toEqual({ a: 5, b: 2 });
        expect(history.redo()).toMatchObject({ status: 'applied' });
        expect(store.a).toBe(9);
        expect(history.canRedo.value).toBe(true);
    });

    it('restores a cleared value (delete) and redoes the clearing', () => {
        const { store, history, set } = setup();

        set('a', null);
        history.undo();

        expect(store.a).toBe(1);

        history.redo();

        expect(store.a).toBeNull();
    });

    it('invalidates redo when a new action is recorded', () => {
        const { history, set } = setup();

        set('a', 5);
        history.undo();

        expect(history.canRedo.value).toBe(true);

        set('a', 6);

        expect(history.canRedo.value).toBe(false);
        expect(history.redo()).toEqual({ status: 'empty' });
    });

    it('reports empty stacks and ignores no-op changes', () => {
        const { history, set } = setup();

        expect(history.undo()).toEqual({ status: 'empty' });
        expect(history.canUndo.value).toBe(false);

        set('a', 1);

        expect(history.canUndo.value).toBe(false);
    });

    it('drops the oldest entries beyond the limit', () => {
        const { store, history, set } = setup({ limit: 3 });

        for (let value = 10; value < 15; value++) {
            set('a', value);
        }

        expect(DEFAULT_UNDO_LIMIT).toBeGreaterThan(3);

        history.undo();
        history.undo();
        history.undo();

        expect(history.canUndo.value).toBe(false);
        expect(store.a).toBe(11);
    });

    it('treats a block as one entry, undone and redone together', () => {
        const { store, writes, history } = setup();

        store.a = 0;
        store.b = 0;
        history.record('linha toda', [
            { key: 'a', before: 1, after: 0 },
            { key: 'b', before: 2, after: 0 },
        ]);

        history.undo();

        expect(store).toEqual({ a: 1, b: 2 });
        expect(writes).toEqual(['a', 'b']);
        expect(history.canUndo.value).toBe(false);

        history.redo();

        expect(store).toEqual({ a: 0, b: 0 });
    });

    it('does not apply anything when a value changed meanwhile, and says so', () => {
        const { store, writes, history, set } = setup();

        set('a', 5);
        store.a = 99; // outro separador / resposta do servidor

        expect(history.undo()).toEqual({ status: 'conflict', label: 'set a' });
        expect(store.a).toBe(99);
        expect(writes).toEqual([]);
        expect(history.canUndo.value).toBe(false);
    });

    it('is all-or-nothing for a block when one cell diverged', () => {
        const { store, writes, history } = setup();

        store.a = 0;
        store.b = 0;
        history.record('bloco', [
            { key: 'a', before: 1, after: 0 },
            { key: 'b', before: 2, after: 0 },
        ]);
        store.b = 4;

        expect(history.undo().status).toBe('conflict');
        expect(writes).toEqual([]);
        expect(store).toEqual({ a: 0, b: 4 });
    });

    it('refuses without touching anything and keeps the entry when blocked', () => {
        let blocked: string | null = 'A correção está fechada.';
        const { store, writes, history, set } = setup({ refuse: () => blocked });

        set('a', 5);

        expect(history.undo()).toEqual({ status: 'refused', label: 'set a', reason: 'A correção está fechada.' });
        expect(store.a).toBe(5);
        expect(writes).toEqual([]);
        expect(history.canUndo.value).toBe(true);

        blocked = null;

        expect(history.undo().status).toBe('applied');
    });

    it('clears both stacks when the context changes', () => {
        const { history, set } = setup();

        set('a', 5);
        history.undo();
        set('b', 8);
        history.clear();

        expect(history.canUndo.value).toBe(false);
        expect(history.canRedo.value).toBe(false);
    });
});

describe('undoShortcutFor', () => {
    const key = (value: string, flags: Partial<KeyboardEvent> = {}) => ({
        key: value,
        ctrlKey: false,
        metaKey: false,
        shiftKey: false,
        altKey: false,
        ...flags,
    });

    it('maps Ctrl/Cmd+Z to undo and the redo variants to redo', () => {
        expect(undoShortcutFor(key('z', { ctrlKey: true }))).toBe('undo');
        expect(undoShortcutFor(key('z', { metaKey: true }))).toBe('undo');
        expect(undoShortcutFor(key('Z', { ctrlKey: true, shiftKey: true }))).toBe('redo');
        expect(undoShortcutFor(key('Z', { metaKey: true, shiftKey: true }))).toBe('redo');
        expect(undoShortcutFor(key('y', { ctrlKey: true }))).toBe('redo');
    });

    it('ignores plain keys, Alt combinations and Cmd+Y', () => {
        expect(undoShortcutFor(key('z'))).toBeNull();
        expect(undoShortcutFor(key('z', { ctrlKey: true, altKey: true }))).toBeNull();
        expect(undoShortcutFor(key('y', { metaKey: true }))).toBeNull();
        expect(undoShortcutFor(key('a', { ctrlKey: true }))).toBeNull();
    });
});

describe('isTextEditingTarget', () => {
    it('is true for text fields and textareas, false for buttons, checkboxes and selects', () => {
        const input = document.createElement('input');
        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';

        expect(isTextEditingTarget(input)).toBe(true);
        expect(isTextEditingTarget(document.createElement('textarea'))).toBe(true);
        expect(isTextEditingTarget(checkbox)).toBe(false);
        expect(isTextEditingTarget(document.createElement('select'))).toBe(false);
        expect(isTextEditingTarget(document.createElement('button'))).toBe(false);
        expect(isTextEditingTarget(null)).toBe(false);
    });
});
