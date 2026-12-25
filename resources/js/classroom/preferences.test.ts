import { beforeEach, describe, expect, it } from 'vitest';
import { createSession } from './engine';
import {
    createClassroomStore,
    defaultPreferences,
    defaultState,
    loadState,
    parsePreferences,
    saveState,
    storageKey,
} from './preferences';

beforeEach(() => {
    localStorage.clear();
});

describe('classroom preferences', () => {
    it('stores under a key per scope', () => {
        expect(storageKey('abc123')).toBe('lapispro.classroom.v1:abc123');

        const state = defaultState();

        state.prefs.ambiente = 'marcador';
        saveState('abc123', state);

        expect(localStorage.getItem('lapispro.classroom.v1:abc123')).toContain(
            '"marcador"',
        );
        expect(loadState('abc123').prefs.ambiente).toBe('marcador');
    });

    it('different scopes (teachers sharing a school PC) do not see each other', () => {
        const teacherA = createClassroomStore('scope-a');
        const teacherB = createClassroomStore('scope-b');

        teacherA.load();
        teacherB.load();
        teacherA.updatePrefs({ ambiente: 'imaginacao', som: 'gotas' });
        teacherA.saveActivity({
            id: 'x',
            nome: 'Trabalho de pares',
            dur: 10,
            instr: '',
            amb: 'pref',
        });

        const reloadedB = createClassroomStore('scope-b');

        reloadedB.load();
        expect(reloadedB.state.prefs.ambiente).toBe('minimal');
        expect(reloadedB.state.minhas).toEqual([]);

        const reloadedA = createClassroomStore('scope-a');

        reloadedA.load();
        expect(reloadedA.state.prefs.ambiente).toBe('imaginacao');
        expect(reloadedA.state.minhas).toHaveLength(1);
    });

    it('falls back to defaults for invalid values', () => {
        const parsed = parsePreferences({
            ambiente: 'discoteca',
            som: 'sirene',
            volume: 7,
            rotacao: 3,
            esconderApos: 'nunca',
            genero: 'x',
            inicial: 'tudo',
            mostrarHora: 'sim',
        });

        expect(parsed).toEqual({ ...defaultPreferences(), volume: 1 });
    });

    it('survives corrupted JSON and wrong versions', () => {
        localStorage.setItem(storageKey('s'), '{not json');
        expect(loadState('s')).toEqual(defaultState());

        localStorage.setItem(storageKey('s'), JSON.stringify({ v: 9 }));
        expect(loadState('s')).toEqual(defaultState());
    });

    it('defaults match the approved decisions', () => {
        const state = defaultState();

        expect(state.prefs).toMatchObject({
            ambiente: 'minimal',
            som: 'cristal',
            volume: 0.55,
            rotacao: 0,
            depoisDoFim: 'manter',
            inicial: 'leitura',
        });
        expect(state.leitura).toEqual({
            nome: 'Leitura individual',
            eyebrow: '',
            dur: 15,
            amb: 'biblioteca',
        });
    });
});

describe('classroom store — restoring the saved session', () => {
    const start = Date.UTC(2026, 11, 23, 9, 0, 0);
    const save = (lessonUlid: string | null, curtain = true) => {
        const store = createClassroomStore('restore');

        store.setRun({
            ...createSession(
                { kind: 'timer', name: 'T', durationMinutes: 10 },
                start,
                { ambient: 'minimal', showClock: false, lessonUlid, curtain },
            ),
        });
        // setRun stamps savedAt with the real clock: pin it for the test.
        const raw = JSON.parse(localStorage.getItem(storageKey('restore'))!);

        raw.run.savedAt = start;
        localStorage.setItem(storageKey('restore'), JSON.stringify(raw));
    };
    const reload = (lessonUlid: string | null, now: number) => {
        const store = createClassroomStore('restore');

        store.load(lessonUlid, now);

        return store;
    };

    it('restores the session of the same lesson', () => {
        save('L1');
        expect(reload('L1', start + 60_000).state.run?.curtain).toBe(true);
    });

    it('discards a session of another lesson, and the curtain with it', () => {
        save('L1');

        const store = reload('L2', start + 60_000);

        expect(store.state.run).toBeNull();
        expect(loadState('restore').run).toBeNull();
    });

    it('discards a session saved more than 4 h ago', () => {
        save(null);
        expect(reload(null, start + 4 * 3_600_000 + 1).state.run).toBeNull();
    });

    it('discards a countdown that ended more than 30 min ago', () => {
        save('L1');
        expect(reload('L1', start + 41 * 60_000).state.run).toBeNull();
        save('L1');
        expect(reload('L1', start + 20 * 60_000).state.run).not.toBeNull();
    });
});
