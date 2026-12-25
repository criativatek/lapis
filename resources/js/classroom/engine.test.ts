import { describe, expect, it } from 'vitest';
import type { StageConfig } from './engine';
import {
    add,
    canSubtract,
    createSession,
    endNow,
    finish,
    formatRemaining,
    hasReachedEnd,
    isRestorable,
    markChimed,
    MAX_MINUTES,
    MINUTE,
    noLimit,
    parseSession,
    remaining,
    restart,
    restoreSession,
    setDuration,
    shouldChime,
    sub,
    toggle,
} from './engine';

const T0 = Date.UTC(2026, 11, 23, 9, 0, 0);

const timerCfg = (minutes = 10): StageConfig => ({
    kind: 'timer',
    name: 'Temporizador',
    durationMinutes: minutes,
    ambient: 'pref',
    category: 'nenhuma',
});

const newTimer = (minutes = 10) =>
    createSession(timerCfg(minutes), T0, {
        sid: 's1',
        ambient: 'minimal',
        showClock: false,
    });

describe('classroom engine — anchor', () => {
    it('derives the remaining time from endAt − now, never from a counter', () => {
        const session = newTimer(10);

        expect(session.endAt).toBe(T0 + 10 * MINUTE);
        expect(remaining(session, T0)).toBe(10 * MINUTE);
        expect(remaining(session, T0 + 61_000)).toBe(10 * MINUTE - 61_000);
        // Querying again does not mutate anything: same answer.
        expect(remaining(session, T0 + 61_000)).toBe(10 * MINUTE - 61_000);
        expect(formatRemaining(remaining(session, T0 + 61_000))).toBe('08:59');
    });

    it('never goes negative', () => {
        expect(remaining(newTimer(1), T0 + 5 * MINUTE)).toBe(0);
    });

    it('a timer with no duration is an open session', () => {
        const session = createSession(timerCfg(0), T0, {
            ambient: 'minimal',
            showClock: false,
        });

        expect(session.kind).toBe('open');
        expect(session.state).toBe('open');
    });
});

describe('classroom engine — pause and resume', () => {
    it('freezes the remaining time while paused and re-anchors on resume', () => {
        const paused = toggle(newTimer(10), T0 + 2 * MINUTE);

        expect(paused.state).toBe('paused');
        expect(remaining(paused, T0 + 7 * MINUTE)).toBe(8 * MINUTE);

        const resumed = toggle(paused, T0 + 7 * MINUTE);

        expect(resumed.state).toBe('running');
        expect(resumed.endAt).toBe(T0 + 15 * MINUTE);
        expect(remaining(resumed, T0 + 8 * MINUTE)).toBe(7 * MINUTE);
    });

    it('does not toggle an ended timer', () => {
        const ended = finish(newTimer(1), T0 + MINUTE);

        expect(toggle(ended, T0 + 2 * MINUTE)).toBe(ended);
    });
});

describe('classroom engine — adjust', () => {
    it('adds +1, +5 and +10 minutes while running and while paused', () => {
        let session = add(newTimer(10), 1, T0);

        session = add(session, 5, T0);
        session = add(session, 10, T0);
        expect(remaining(session, T0)).toBe(26 * MINUTE);
        expect(session.total).toBe(26 * MINUTE);

        const paused = add(toggle(newTimer(10), T0 + MINUTE), 5, T0 + MINUTE);

        expect(remaining(paused, T0 + 30 * MINUTE)).toBe(14 * MINUTE);
    });

    it('−1 never goes below zero and is disabled with one minute or less', () => {
        const session = newTimer(2);

        expect(canSubtract(session, 1, T0)).toBe(true);
        expect(remaining(sub(session, 1, T0), T0)).toBe(MINUTE);

        const atOneMinute = sub(session, 1, T0);

        expect(canSubtract(atOneMinute, 1, T0)).toBe(false);
        expect(sub(atOneMinute, 1, T0)).toBe(atOneMinute);

        const almost = newTimer(1);

        expect(canSubtract(almost, 1, T0 + 10_000)).toBe(false);
        expect(remaining(sub(almost, 1, T0 + 10_000), T0 + 10_000)).toBe(
            50_000,
        );
    });

    it('setDuration makes exactly that much remain, also after the end', () => {
        const set = setDuration(newTimer(10), 15, T0 + 3 * MINUTE);

        expect(remaining(set, T0 + 3 * MINUTE)).toBe(15 * MINUTE);

        const ended = finish(newTimer(1), T0 + MINUTE);
        const again = setDuration(ended, 5, T0 + 2 * MINUTE);

        expect(again.state).toBe('running');
        expect(again.chimed).toBe(false);
        expect(remaining(again, T0 + 2 * MINUTE)).toBe(5 * MINUTE);
        expect(setDuration(ended, 0, T0)).toBe(ended);
    });

    it('noLimit leaves the countdown, and adding minutes counts again', () => {
        const open = noLimit(newTimer(10));

        expect(open.kind).toBe('open');
        expect(open.state).toBe('open');
        expect(remaining(open, T0)).toBe(0);
        expect(hasReachedEnd(open, T0 + 60 * MINUTE)).toBe(false);

        const counting = add(open, 5, T0 + 20 * MINUTE);

        expect(counting.kind).toBe('timer');
        expect(counting.state).toBe('running');
        expect(remaining(counting, T0 + 20 * MINUTE)).toBe(5 * MINUTE);
    });

    it('restart goes back to the configured duration', () => {
        const restarted = restart(add(newTimer(10), 5, T0), T0 + 4 * MINUTE);

        expect(remaining(restarted, T0 + 4 * MINUTE)).toBe(10 * MINUTE);
    });
});

describe('classroom engine — end and chime', () => {
    it('reaching zero ends the timer', () => {
        const session = newTimer(1);

        expect(hasReachedEnd(session, T0 + 59_000)).toBe(false);
        expect(hasReachedEnd(session, T0 + MINUTE)).toBe(true);

        const ended = finish(session, T0 + MINUTE, {
            title: 'Tempo terminado.',
            phrase: '',
        });

        expect(ended.state).toBe('ended');
        expect(ended.closing?.title).toBe('Tempo terminado.');
        expect(remaining(ended, T0 + 2 * MINUTE)).toBe(0);
    });

    it('chimes only once, when the end was just crossed', () => {
        const ended = finish(newTimer(1), T0 + MINUTE + 250);

        expect(shouldChime(ended, T0 + MINUTE + 250)).toBe(true);

        const chimed = markChimed(ended);

        expect(shouldChime(chimed, T0 + MINUTE + 500)).toBe(false);
    });

    it('does not chime a session restored long after it ended', () => {
        const stale = newTimer(1);
        const reopened = T0 + 45 * MINUTE;
        const restored = restoreSession(stale, reopened);

        expect(restored.chimed).toBe(true);
        expect(shouldChime(finish(restored, reopened), reopened)).toBe(false);
    });

    it('does not chime even if restored a few seconds after the end', () => {
        const restored = restoreSession(newTimer(1), T0 + MINUTE + 2_000);

        expect(
            shouldChime(
                finish(restored, T0 + MINUTE + 2_000),
                T0 + MINUTE + 2_000,
            ),
        ).toBe(false);
    });

    it('restoring a running session that has not ended keeps it chimeable', () => {
        const restored = restoreSession(newTimer(10), T0 + MINUTE);

        expect(restored.chimed).toBe(false);
        expect(remaining(restored, T0 + MINUTE)).toBe(9 * MINUTE);
    });

    it('a large time jump (laptop suspended) ends without chiming', () => {
        const session = newTimer(10);
        const wake = T0 + 40 * MINUTE;

        expect(hasReachedEnd(session, wake)).toBe(true);
        expect(remaining(session, wake)).toBe(0);

        const ended = finish(session, wake);

        expect(ended.state).toBe('ended');
        expect(shouldChime(ended, wake)).toBe(false);
    });

    it('extends after the end in the same session and chimes at the new end', () => {
        const ended = markChimed(finish(newTimer(1), T0 + MINUTE));
        const extended = add(ended, 5, T0 + 2 * MINUTE);

        expect(extended.state).toBe('running');
        expect(extended.sid).toBe(ended.sid);
        expect(extended.ambient).toBe(ended.ambient);
        expect(extended.closing).toBeNull();
        expect(extended.chimed).toBe(false);
        expect(remaining(extended, T0 + 2 * MINUTE)).toBe(5 * MINUTE);
        expect(
            shouldChime(finish(extended, T0 + 7 * MINUTE), T0 + 7 * MINUTE),
        ).toBe(true);
    });

    it('endNow ends an open session at once, as a gesture that chimes', () => {
        const ended = endNow(noLimit(newTimer(10)), T0 + 3 * MINUTE);

        expect(ended.kind).toBe('timer');
        expect(ended.state).toBe('ended');
        expect(shouldChime(ended, T0 + 3 * MINUTE)).toBe(true);
    });
});

describe('classroom engine — persistence', () => {
    it('round-trips through JSON and rejects malformed sessions', () => {
        const session = newTimer(10);

        expect(parseSession(JSON.parse(JSON.stringify(session)))).toEqual(
            session,
        );
        expect(parseSession(null)).toBeNull();
        expect(parseSession({ ...session, state: 'weird' })).toBeNull();
        expect(parseSession({ ...session, endAt: 'soon' })).toBeNull();
    });
});

describe('classroom engine — limits and restore rules', () => {
    it('caps add() so neither the total nor the remaining time pass 240 min', () => {
        let session = newTimer(230);

        session = add(session, 10, T0);
        session = add(session, 10, T0);
        expect(remaining(session, T0)).toBe(MAX_MINUTES * MINUTE);
        expect(session.total).toBe(MAX_MINUTES * MINUTE);

        const converted = add(noLimit(newTimer(10)), 500, T0);

        expect(remaining(converted, T0)).toBe(MAX_MINUTES * MINUTE);
    });

    it('restores only the same lesson, saved < 4 h ago, not ended > 30 min ago', () => {
        const session = {
            ...createSession(timerCfg(10), T0, {
                ambient: 'minimal',
                showClock: false,
                lessonUlid: 'L1',
            }),
        };

        expect(isRestorable(session, 'L1', T0 + MINUTE)).toBe(true);
        expect(isRestorable(session, 'L2', T0 + MINUTE)).toBe(false);
        expect(isRestorable(session, null, T0 + MINUTE)).toBe(false);
        expect(isRestorable(session, 'L1', T0 + 4 * 60 * MINUTE)).toBe(false);
        // Ended at T0+10 min: fine 20 min later, discarded 31 min later.
        expect(isRestorable(session, 'L1', T0 + 30 * MINUTE)).toBe(true);
        expect(isRestorable(session, 'L1', T0 + 41 * MINUTE)).toBe(false);

        const ended = finish(session, T0 + 5 * MINUTE);

        expect(isRestorable(ended, 'L1', T0 + 36 * MINUTE)).toBe(false);
        expect(isRestorable(ended, 'L1', T0 + 20 * MINUTE)).toBe(true);
    });
});
