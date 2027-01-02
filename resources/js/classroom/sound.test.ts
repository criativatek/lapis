import { afterEach, describe, expect, it, vi } from 'vitest';

/** Um AudioContext de faz de conta: conta os nós que cada sinal cria e arranca. */
function fakeAudio(state: 'running' | 'suspended') {
    const started: number[] = [];
    const param = () => ({
        value: 0,
        setValueAtTime: vi.fn(),
        exponentialRampToValueAtTime: vi.fn(),
    });
    const node = () => {
        const self = {
            type: '',
            buffer: null,
            gain: param(),
            frequency: param(),
            Q: param(),
            connect: (target: unknown) => target,
            start: (at: number) => started.push(at),
            stop: vi.fn(),
        };

        return self;
    };
    class Context {
        state = state;
        currentTime = 0;
        sampleRate = 8000;
        destination = {};
        resume = vi.fn(() => Promise.resolve());
        createOscillator = node;
        createGain = node;
        createBiquadFilter = node;
        createBufferSource = node;
        createBuffer = (_channels: number, length: number) => ({
            getChannelData: () => new Float32Array(length),
        });
    }

    vi.stubGlobal('AudioContext', Context);

    return started;
}

afterEach(() => {
    vi.unstubAllGlobals();
    vi.resetModules();
});

describe('os sinais sonoros da Sala de Aula', () => {
    it('cada um dos cinco sinais arranca nós de áudio e diz que tocou', async () => {
        const started = fakeAudio('running');
        const { playSound, SOUNDS } = await import('./sound');

        expect(Object.keys(SOUNDS)).toEqual([
            'cristal',
            'campainha',
            'taca',
            'pagina',
            'gotas',
        ]);

        for (const id of Object.keys(SOUNDS)) {
            const before = started.length;

            await expect(playSound(id)).resolves.toBe(true);
            expect(started.length).toBeGreaterThan(before);
        }
    });

    it('«sem som» não toca nada', async () => {
        const started = fakeAudio('running');
        const { playSound } = await import('./sound');

        await expect(playSound('nenhum')).resolves.toBe(true);
        expect(started).toEqual([]);
    });

    it('sem um gesto do professor o navegador não deixa: devolve false, sem tocar', async () => {
        const started = fakeAudio('suspended');
        const { playSound } = await import('./sound');

        await expect(playSound('cristal')).resolves.toBe(false);
        expect(started).toEqual([]);
    });
});
