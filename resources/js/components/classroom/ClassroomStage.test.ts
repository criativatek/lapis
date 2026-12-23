import { mount } from '@vue/test-utils';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { nextTick } from 'vue';
import {
    beginSession,
    myActivityConfig,
    quickTimerConfig,
    summaryConfig,
} from '@/classroom/activities';
import type { StageConfig } from '@/classroom/engine';
import { createClassroomStore } from '@/classroom/preferences';
import ClassroomStage from './ClassroomStage.vue';

const NINE_LINES = Array.from(
    { length: 9 },
    (_, index) => `${index + 1}. Passo número ${index + 1}`,
).join('\n');

function setup(cfg: 'timer' | 'instructions' | StageConfig = 'timer') {
    const store = createClassroomStore('test-scope');
    const config =
        cfg === 'instructions'
            ? myActivityConfig({
                  id: 'a1',
                  nome: 'Atividade experimental',
                  dur: 20,
                  instr: NINE_LINES,
                  amb: 'pref',
              })
            : cfg === 'timer'
              ? quickTimerConfig(store.state, 10)
              : cfg;

    store.setRun(beginSession(config, store.state, Date.now(), null).session);

    const wrapper = mount(ClassroomStage, {
        props: { store, context: null },
        attachTo: document.body,
    });

    return { store, wrapper };
}

const press = async (key: string, init: KeyboardEventInit = {}) => {
    document.dispatchEvent(
        new KeyboardEvent('keydown', { key, bubbles: true, ...init }),
    );
    await nextTick();
};

beforeEach(() => {
    localStorage.clear();
    vi.useFakeTimers();
    vi.setSystemTime(new Date('2026-12-23T09:00:00Z'));
});

afterEach(() => {
    vi.useRealTimers();
    document.body.innerHTML = '';
});

describe('ClassroomStage — curtain', () => {
    it('Ctrl+. puts the curtain; Esc and clicks do not lift it', async () => {
        const { store, wrapper } = setup();

        await press('.', { ctrlKey: true });
        expect(store.state.run?.curtain).toBe(true);
        expect(wrapper.find('[data-test="stage-curtain"]').exists()).toBe(true);

        await press('Escape');
        await wrapper.find('[data-test="stage-curtain"]').trigger('click');
        await press(' ');
        expect(store.state.run?.curtain).toBe(true);
        // With the curtain on, no other key acts (space did not pause).
        expect(store.state.run?.state).toBe('running');

        await press('b');
        expect(store.state.run?.curtain).toBe(false);
        wrapper.unmount();
    });

    it('persists when another activity starts and when the countdown ends', async () => {
        const { store, wrapper } = setup();

        await press('B');
        expect(store.state.run?.curtain).toBe(true);

        // Change activity (from the "Outra atividade" menu, via the store path).
        const next = beginSession(
            quickTimerConfig(store.state, 1),
            store.state,
            Date.now(),
            store.state.run,
        ).session;

        store.setRun(next);
        await nextTick();
        expect(store.state.run?.curtain).toBe(true);

        // The countdown ends under the curtain.
        vi.advanceTimersByTime(61_000);
        await nextTick();
        expect(store.state.run?.state).toBe('ended');
        expect(store.state.run?.curtain).toBe(true);

        await wrapper.find('[data-test="stage-lift"]').trigger('click');
        expect(store.state.run?.curtain).toBe(false);
        wrapper.unmount();
    });

    it('the ⋯ menu can put the curtain', async () => {
        const { store, wrapper } = setup();

        // Open the menu first, then put the curtain via the menu.
        await wrapper.find('[data-test="stage-more"]').trigger('click');
        await wrapper.find('[data-test="stage-menu-curtain"]').trigger('click');
        expect(store.state.run?.curtain).toBe(true);
        wrapper.unmount();
    });
});

describe('ClassroomStage — keyboard', () => {
    it('space pauses and resumes; arrows add and remove minutes', async () => {
        const { store, wrapper } = setup();

        await press(' ');
        expect(store.state.run?.state).toBe('paused');
        await press(' ');
        expect(store.state.run?.state).toBe('running');

        const before = store.state.run!.endAt;

        await press('ArrowUp');
        expect(store.state.run!.endAt).toBe(before + 60_000);
        await press('ArrowUp', { shiftKey: true });
        expect(store.state.run!.endAt).toBe(before + 6 * 60_000);
        await press('ArrowDown');
        expect(store.state.run!.endAt).toBe(before + 5 * 60_000);
        wrapper.unmount();
    });

    it('no shortcut acts while typing in a field', async () => {
        const { store, wrapper } = setup();
        const input = document.createElement('input');

        document.body.appendChild(input);
        input.dispatchEvent(
            new KeyboardEvent('keydown', { key: ' ', bubbles: true }),
        );
        input.dispatchEvent(
            new KeyboardEvent('keydown', { key: 'b', bubbles: true }),
        );
        await nextTick();
        expect(store.state.run?.state).toBe('running');
        expect(store.state.run?.curtain).toBe(false);
        wrapper.unmount();
    });
});

describe('ClassroomStage — instructions', () => {
    it('paginates 9 lines without losing any line', async () => {
        const { wrapper } = setup('instructions');

        await nextTick();

        const collected: string[] = [];
        const readPage = () =>
            wrapper
                .findAll('[data-test="stage-instructions"] li')
                .map((item) => item.text());

        collected.push(...readPage());
        expect(wrapper.find('[data-test="stage-instr-next"]').exists()).toBe(
            true,
        );
        expect(wrapper.text()).toContain('Instruções 1 de 2');

        await press(']');
        await nextTick();
        collected.push(...readPage());
        expect(wrapper.text()).toContain('Instruções 2 de 2');

        expect(collected).toEqual(
            Array.from(
                { length: 9 },
                (_, index) => `Passo número ${index + 1}`,
            ),
        );

        // The second page keeps the numbering going.
        expect(
            wrapper
                .find('[data-test="stage-instructions"] ol li')
                .attributes('value'),
        ).toBe('8');

        await wrapper.find('[data-test="stage-instr-prev"]').trigger('click');
        await nextTick();
        expect(readPage()[0]).toBe('Passo número 1');
        wrapper.unmount();
    });
});

describe('ClassroomStage — end and exit', () => {
    it('ends with the live announcement and can be extended', async () => {
        const { store, wrapper } = setup();

        vi.advanceTimersByTime(10 * 60_000 + 500);
        await nextTick();
        await nextTick();
        expect(store.state.run?.state).toBe('ended');
        expect(store.state.run?.chimed).toBe(true);
        expect(wrapper.find('[data-test="stage-live"]').text()).toBe(
            'Tempo terminado.',
        );

        await wrapper.find('[data-test="stage-extend1"]').trigger('click');
        expect(store.state.run?.state).toBe('running');
        wrapper.unmount();
    });

    it('«Sair» emits exit (the page goes back to the hub)', async () => {
        const { wrapper } = setup();

        await wrapper.find('[data-test="stage-more"]').trigger('click');
        await wrapper.find('[data-test="stage-exit"]').trigger('click');
        expect(wrapper.emitted('exit')).toHaveLength(1);
        wrapper.unmount();
    });
});

const lessonContext = {
    lesson_ulid: 'L1',
    class_label: '7.º B',
    subject: 'Português',
    lesson_number: 42,
    date_label: 'hoje',
    ends_at: null,
    summary: 'Leitura orientada.',
    homework: null,
    lesson_url: '/lessons/L1',
};

describe('ClassroomStage — review fixes', () => {
    it('ignores held-down (repeated) keys', async () => {
        const { store, wrapper } = setup();
        const before = store.state.run!.endAt;

        await press('ArrowUp', { repeat: true });
        await press(' ', { repeat: true });
        await press('.', { ctrlKey: true, repeat: true });
        expect(store.state.run!.endAt).toBe(before);
        expect(store.state.run?.state).toBe('running');
        expect(store.state.run?.curtain).toBe(false);
        wrapper.unmount();
    });

    it('arrows and space on a summary screen do not replace it with a timer', async () => {
        const { store, wrapper } = setup(summaryConfig(lessonContext));
        const sid = store.state.run!.sid;

        await press('ArrowUp');
        await press('ArrowUp', { shiftKey: true });
        await press('ArrowDown');
        await press(' ');
        expect(store.state.run?.sid).toBe(sid);
        expect(store.state.run?.kind).toBe('text');
        wrapper.unmount();
    });

    it('with the curtain on, Tab/Enter on a control underneath end nothing', async () => {
        const { store, wrapper } = setup();

        await press('B');

        const layer = wrapper.find('[data-test="stage-layer"]');

        expect(layer.attributes('inert')).toBeDefined();
        expect(layer.attributes('aria-hidden')).toBe('true');

        const toggleButton = wrapper.find('[data-test="stage-toggle"]')
            .element as HTMLButtonElement;

        for (const key of ['Tab', 'Enter', ' ']) {
            toggleButton.dispatchEvent(
                new KeyboardEvent('keydown', { key, bubbles: true }),
            );
        }

        await nextTick();
        expect(store.state.run?.state).toBe('running');
        expect(store.state.run?.curtain).toBe(true);

        await press('B');
        expect(
            wrapper.find('[data-test="stage-layer"]').attributes('inert'),
        ).toBeUndefined();
        wrapper.unmount();
    });

    it('space on a focused button does not also toggle the timer', async () => {
        const { store, wrapper } = setup();
        const add1 = wrapper.find('[data-test="stage-add1"]')
            .element as HTMLButtonElement;

        add1.dispatchEvent(
            new KeyboardEvent('keydown', { key: ' ', bubbles: true }),
        );
        await nextTick();
        expect(store.state.run?.state).toBe('running');
        wrapper.unmount();
    });

    it('accepts [ and ] typed with AltGr', async () => {
        const { store, wrapper } = setup('instructions');

        await nextTick();

        const event = new KeyboardEvent('keydown', {
            key: ']',
            ctrlKey: true,
            altKey: true,
            bubbles: true,
        });

        Object.defineProperty(event, 'getModifierState', {
            value: (key: string) => key === 'AltGraph',
        });
        document.dispatchEvent(event);
        await nextTick();
        expect(store.state.run?.instrPage).toBe(1);
        wrapper.unmount();
    });

    it('contrast during the lesson is session state; saving it is explicit', async () => {
        const { store, wrapper } = setup();

        await wrapper.find('[data-test="stage-more"]').trigger('click');
        await wrapper
            .find('[data-test="stage-menu-contrast"]')
            .trigger('click');
        expect(store.state.run?.contrast).toBe(true);
        expect(store.state.prefs.contraste).toBe(false);

        await wrapper
            .find('[data-test="stage-menu-save-contrast"]')
            .trigger('click');
        expect(store.state.prefs.contraste).toBe(true);
        wrapper.unmount();
    });

    it('announces the pause politely and traps focus in the shortcuts dialog', async () => {
        const { wrapper } = setup();
        const status = wrapper.find('[data-test="stage-status"]');

        expect(status.attributes('aria-live')).toBe('polite');
        await press(' ');
        expect(wrapper.find('[data-test="stage-status"]').text()).toBe(
            'Em pausa',
        );

        const opener = wrapper.find('[data-test="stage-more"]')
            .element as HTMLButtonElement;

        opener.focus();
        await press('?');
        await nextTick();

        const close = wrapper.find('[data-test="stage-help-close"]').element;

        expect(document.activeElement).toBe(close);

        const tab = new KeyboardEvent('keydown', {
            key: 'Tab',
            bubbles: true,
            cancelable: true,
        });

        close.dispatchEvent(tab);
        expect(tab.defaultPrevented).toBe(true);
        expect(document.activeElement).toBe(close);

        await press('Escape');
        await nextTick();
        expect(wrapper.find('[data-test="stage-help"]').exists()).toBe(false);
        expect(document.activeElement).toBe(opener);
        wrapper.unmount();
    });

    it('a 1200-character instruction line keeps all its text across pages', async () => {
        const long = Array.from(
            { length: 40 },
            (_, index) =>
                `Frase ${index + 1} de uma instrução longa e cheia de palavras.`,
        )
            .join(' ')
            .slice(0, 1200);
        const { store, wrapper } = setup({
            kind: 'timer',
            name: 'Longa',
            durationMinutes: 10,
            instructions: long,
            category: 'nenhuma',
        });

        await nextTick();

        const pages = Number(
            /Instruções \d+\/(\d+)/.exec(wrapper.text())?.[1] ?? '1',
        );
        const collected: string[] = [];

        for (let page = 0; page < pages; page++) {
            collected.push(
                ...wrapper
                    .findAll(
                        '[data-test="stage-instructions"] .st-instr-single',
                    )
                    .map((item) => item.text().replace(/^… /, '')),
            );
            await press(']');
            await nextTick();
        }

        expect(store.state.run).not.toBeNull();
        expect(collected.join(' ').split(/\s+/)).toEqual(
            long.trim().split(/\s+/),
        );
        wrapper.unmount();
    });
});
