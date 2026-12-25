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
import { remaining } from '@/classroom/engine';
import { createClassroomStore } from '@/classroom/preferences';
import { resetProjectionConfirmations } from '@/classroom/privacy';
import {
    projectionForTests,
    reportProjectionNotice,
    resetProjectionForTests,
} from '@/lib/projection';
import ClassroomStage from './ClassroomStage.vue';

const { playSound } = vi.hoisted(() => ({
    playSound: vi.fn(() => Promise.resolve(true)),
}));

vi.mock('@/classroom/sound', async (original) => ({
    ...((await original()) as Record<string, unknown>),
    playSound,
}));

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
    playSound.mockClear();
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

describe('ClassroomStage — texto livre com o que parece um dado pessoal', () => {
    const flagged = {
        ...lessonContext,
        summary:
            'Leitura orientada. Ligar ao encarregado de educação: 912 345 678.',
    };

    function mountWith(context: typeof lessonContext) {
        const store = createClassroomStore('test-scope');

        store.setRun(
            beginSession(
                quickTimerConfig(store.state, 10),
                store.state,
                Date.now(),
                null,
            ).session,
        );

        const wrapper = mount(ClassroomStage, {
            props: { store, context },
            attachTo: document.body,
        });

        return { store, wrapper };
    }

    afterEach(() => resetProjectionConfirmations());

    async function openSummary(wrapper: ReturnType<typeof mount>) {
        await wrapper.find('[data-test="stage-other"]').trigger('click');
        await wrapper.find('[data-test="stage-menu-summary"]').trigger('click');
    }

    it('pergunta antes de projetar, diz só a categoria e deixa recusar', async () => {
        const { store, wrapper } = mountWith(flagged);

        await openSummary(wrapper);
        const check = wrapper.find('[data-test="stage-projection-check"]');

        expect(check.exists()).toBe(true);
        expect(check.text()).toContain('um número de telefone');
        expect(check.text()).not.toContain('912');
        expect(check.text()).not.toContain('Leitura orientada');
        expect(store.state.run?.kind).toBe('timer');

        await wrapper
            .find('[data-test="stage-projection-cancel"]')
            .trigger('click');
        expect(
            wrapper.find('[data-test="stage-projection-check"]').exists(),
        ).toBe(false);
        expect(store.state.run?.kind).toBe('timer');
        wrapper.unmount();
    });

    it('«Mostrar assim» projeta e não volta a perguntar pelo mesmo texto', async () => {
        const { store, wrapper } = mountWith(flagged);

        await openSummary(wrapper);
        await wrapper
            .find('[data-test="stage-projection-confirm"]')
            .trigger('click');
        expect(store.state.run?.kind).toBe('text');

        store.setRun(
            beginSession(
                quickTimerConfig(store.state, 5),
                store.state,
                Date.now(),
                store.state.run,
            ).session,
        );
        await nextTick();
        await openSummary(wrapper);
        expect(
            wrapper.find('[data-test="stage-projection-check"]').exists(),
        ).toBe(false);
        expect(store.state.run?.kind).toBe('text');
        wrapper.unmount();
    });

    it('um sumário sem nada a assinalar projeta-se logo, sem perguntas', async () => {
        const { store, wrapper } = mountWith(lessonContext);

        await openSummary(wrapper);
        expect(
            wrapper.find('[data-test="stage-projection-check"]').exists(),
        ).toBe(false);
        expect(store.state.run?.kind).toBe('text');
        wrapper.unmount();
    });

    it('depois do fim, sozinho, nunca projeta um texto por confirmar: fica neutro', async () => {
        const { store, wrapper } = mountWith(flagged);

        store.updatePrefs({ depoisDoFim: 'sumario' });
        vi.advanceTimersByTime(10 * 60_000 + 500);
        await nextTick();
        vi.advanceTimersByTime(13_000);
        await nextTick();

        expect(store.state.run?.kind).toBe('neutral');
        expect(document.body.textContent).not.toContain('912 345 678');
        wrapper.unmount();
    });

    it('D-7: depois do fim, o sumário nunca se mostra sozinho, mesmo sem nada a assinalar', async () => {
        const { store, wrapper } = mountWith(lessonContext);

        store.updatePrefs({ depoisDoFim: 'sumario' });
        vi.advanceTimersByTime(10 * 60_000 + 500);
        await nextTick();
        vi.advanceTimersByTime(13_000);
        await nextTick();

        expect(store.state.run?.kind).toBe('neutral');
        wrapper.unmount();
    });

    it('com a pergunta aberta, Esc cancela e os atalhos não atuam', async () => {
        const { store, wrapper } = mountWith(flagged);

        await openSummary(wrapper);
        expect(
            wrapper.find('[data-test="stage-projection-check"]').exists(),
        ).toBe(true);
        await press(' ');
        await press('ArrowUp');
        expect(store.state.run?.state).toBe('running');
        expect(
            Math.round(remaining(store.state.run!, Date.now()) / 60_000),
        ).toBe(10);
        await press('Escape');
        expect(
            wrapper.find('[data-test="stage-projection-check"]').exists(),
        ).toBe(false);
        expect(store.state.run?.kind).toBe('timer');
        wrapper.unmount();
    });
});

/**
 * O professor decide: cada momento pode ser alterado, interrompido, prolongado,
 * substituído ou dispensado a qualquer altura, com um gesto, sem justificação,
 * sem confirmação e sem nada a ficar registado como «incumprido».
 */
describe('ClassroomStage — liberdade do professor', () => {
    const minutesLeft = (store: ReturnType<typeof setup>['store']) =>
        Math.round(remaining(store.state.run!, Date.now()) / 60_000);
    const button = (
        wrapper: ReturnType<typeof setup>['wrapper'],
        label: string,
    ) =>
        wrapper
            .findAll('button')
            .find((candidate) => candidate.text() === label)!;

    it('altera e prolonga: −1, +1, +5, +10 e uma nova duração, a meio', async () => {
        const { store, wrapper } = setup();

        vi.advanceTimersByTime(3 * 60_000);
        await nextTick();
        expect(minutesLeft(store)).toBe(7);

        await wrapper.find('[data-test="stage-sub1"]').trigger('click');
        expect(minutesLeft(store)).toBe(6);
        await wrapper.find('[data-test="stage-add1"]').trigger('click');
        await button(wrapper, '+5 min').trigger('click');
        await button(wrapper, '+10 min').trigger('click');
        expect(minutesLeft(store)).toBe(22);

        await wrapper.find('[data-test="stage-more"]').trigger('click');
        await wrapper.find('[data-test="stage-duration-15"]').trigger('click');
        expect(minutesLeft(store)).toBe(15);
        expect(wrapper.find('[role="alertdialog"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('interrompe e retoma; passa a sem limite; termina antes do tempo', async () => {
        const { store, wrapper } = setup();

        await wrapper.find('[data-test="stage-toggle"]').trigger('click');
        expect(store.state.run?.state).toBe('paused');
        vi.advanceTimersByTime(5 * 60_000);
        await nextTick();
        expect(minutesLeft(store)).toBe(10);
        await wrapper.find('[data-test="stage-toggle"]').trigger('click');
        expect(store.state.run?.state).toBe('running');

        await wrapper.find('[data-test="stage-nolimit"]').trigger('click');
        expect(store.state.run?.kind).toBe('open');

        const { store: other, wrapper: second } = setup();

        wrapper.unmount();
        await second.find('[data-test="stage-more"]').trigger('click');
        await second.find('[data-test="stage-menu-endnow"]').trigger('click');
        expect(other.state.run?.state).toBe('ended');
        second.unmount();
    });

    it('substitui a atividade a meio, sem perguntar nada', async () => {
        const { store, wrapper } = setup('instructions');

        await wrapper.find('[data-test="stage-other"]').trigger('click');
        await wrapper
            .find('[data-test="stage-other-reading"]')
            .trigger('click');
        expect(store.state.run?.cfg.name).not.toBe('Atividade experimental');

        await wrapper.find('[data-test="stage-other"]').trigger('click');
        await wrapper
            .find('[data-test="stage-other-neutral"]')
            .trigger('click');
        expect(store.state.run?.kind).toBe('neutral');
        expect(wrapper.find('[role="alertdialog"]').exists()).toBe(false);
        wrapper.unmount();
    });

    it('dispensa: sai a qualquer momento, mesmo com o tempo a correr', async () => {
        const { wrapper } = setup();

        vi.advanceTimersByTime(60_000);
        await wrapper.find('[data-test="stage-more"]').trigger('click');
        await wrapper.find('[data-test="stage-exit"]').trigger('click');
        expect(wrapper.emitted('exit')).toHaveLength(1);
        wrapper.unmount();
    });
});

describe('ClassroomStage — ocultar já e a linha neutra', () => {
    afterEach(() => resetProjectionForTests());

    it('«Ocultar» está na barra e tapa o ecrã num só clique', async () => {
        const { store, wrapper } = setup();

        await wrapper.find('[data-test="stage-hide"]').trigger('click');
        expect(store.state.run?.curtain).toBe(true);
        expect(wrapper.find('[data-test="stage-curtain"]').exists()).toBe(true);
        wrapper.unmount();
    });

    it('a linha neutra de ligação aparece no palco, sem detalhes', async () => {
        projectionForTests.enter();
        const { wrapper } = setup();

        reportProjectionNotice('Não foi possível falar com a aplicação.');
        await nextTick();
        expect(wrapper.find('[data-test="stage-notice"]').text()).toContain(
            'Não foi possível falar com a aplicação.',
        );
        wrapper.unmount();
    });
});

describe('ClassroomStage — silêncio inicial', () => {
    it('abrir o palco não toca; o sinal só soa quando o tempo acaba à vista', async () => {
        const { wrapper } = setup();

        await vi.advanceTimersByTimeAsync(2_000);
        expect(playSound).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(10 * 60_000);
        expect(playSound).toHaveBeenCalledTimes(1);
        wrapper.unmount();
    });

    it('recarregar depois de o tempo ter acabado não toca', async () => {
        const store = createClassroomStore('test-scope');

        store.setRun(
            beginSession(
                quickTimerConfig(store.state, 1),
                store.state,
                Date.now(),
                null,
            ).session,
        );
        vi.advanceTimersByTime(5 * 60_000);

        const wrapper = mount(ClassroomStage, {
            props: { store, context: null },
            attachTo: document.body,
        });

        await vi.advanceTimersByTimeAsync(2_000);
        expect(store.state.run?.state).toBe('ended');
        expect(playSound).not.toHaveBeenCalled();
        wrapper.unmount();
    });
});

describe('ClassroomStage — Esc sem cortina', () => {
    it('não sai da apresentação nem mexe na contagem', async () => {
        const { store, wrapper } = setup();

        await press('Escape');
        await press('Escape');
        expect(wrapper.emitted('exit')).toBeUndefined();
        expect(store.state.run?.state).toBe('running');
        expect(store.state.run?.curtain).toBe(false);
        expect(wrapper.find('[data-test="stage-curtain"]').exists()).toBe(
            false,
        );
        wrapper.unmount();
    });
});

describe('ClassroomStage — D-7: nomes guardados fora do ecrã projetado', () => {
    it('«Outra atividade» não mostra os nomes das atividades guardadas nem o da leitura até se abrir a lista', async () => {
        const { store, wrapper } = setup();

        store.state.minhas = [
            {
                id: 'a1',
                nome: 'Apoio ao aluno Martim',
                dur: 10,
                instr: '',
                amb: 'pref',
            },
        ];
        store.state.leitura = {
            ...store.state.leitura,
            nome: 'Leitura do Martim',
        };
        await nextTick();
        await wrapper.find('[data-test="stage-other"]').trigger('click');

        expect(
            wrapper.find('[data-test="stage-other-menu"]').text(),
        ).not.toContain('Martim');
        expect(wrapper.find('[data-test="stage-other-mine"]').exists()).toBe(
            false,
        );

        await wrapper
            .find('[data-test="stage-other-mine-toggle"]')
            .trigger('click');
        expect(wrapper.find('[data-test="stage-other-mine"]').text()).toContain(
            'Apoio ao aluno Martim',
        );

        // Fechar o menu volta a fechar a lista.
        await wrapper.find('[data-test="stage-other"]').trigger('click');
        await wrapper.find('[data-test="stage-other"]').trigger('click');
        expect(wrapper.find('[data-test="stage-other-mine"]').exists()).toBe(
            false,
        );
        wrapper.unmount();
    });

    it('com o palco montado, o modo de projeção está ligado; ao sair, desliga', async () => {
        const { useProjectionMode } = await import('@/lib/projection');
        const { active } = useProjectionMode();
        const { wrapper } = setup();

        expect(active.value).toBe(true);
        wrapper.unmount();
        expect(active.value).toBe(false);
    });
});
