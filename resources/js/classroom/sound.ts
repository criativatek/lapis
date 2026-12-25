/**
 * Sinais sonoros da Sala de Aula — sintetizados no navegador (Web Audio API).
 * Sem gravações, sem ficheiros descarregados e sem serviços externos: cada som
 * é uma receita de osciladores e ruído (porta de `som.js`, sem a importação de
 * ficheiros, que fica fora da Fase 1).
 *
 * Os navegadores só deixam tocar depois de um gesto: `unlockAudio()` chama-se
 * no clique em «Iniciar» (ou na pré-escuta). Nunca se toca ao abrir, recuperar
 * ou recarregar — essa decisão é do motor (`shouldChime`), não daqui.
 */

export type SoundId = 'cristal' | 'campainha' | 'taca' | 'pagina' | 'gotas';
export type SoundPreference = SoundId | 'nenhum';

type Recipe = {
    name: string;
    seconds: number;
    /** Normalização do volume percebido (picos medidos no protótipo). */
    gain: number;
    play: (context: AudioContext, out: AudioNode, at: number) => void;
};

type AudioContextConstructor = new () => AudioContext;

let audioContext: AudioContext | null = null;

function audioContextClass(): AudioContextConstructor | null {
    if (typeof window === 'undefined') {
        return null;
    }

    const candidate = window as unknown as {
        AudioContext?: AudioContextConstructor;
        webkitAudioContext?: AudioContextConstructor;
    };

    return candidate.AudioContext ?? candidate.webkitAudioContext ?? null;
}

function ensureContext(): AudioContext | null {
    if (!audioContext) {
        const Constructor = audioContextClass();

        if (!Constructor) {
            return null;
        }

        try {
            audioContext = new Constructor();
        } catch {
            return null;
        }
    }

    if (audioContext.state === 'suspended') {
        void audioContext.resume().catch(() => undefined);
    }

    return audioContext;
}

function partial(
    context: AudioContext,
    out: AudioNode,
    at: number,
    frequency: number,
    gain: number,
    decay: number,
    type: OscillatorType = 'sine',
): void {
    const oscillator = context.createOscillator();
    const envelope = context.createGain();

    oscillator.type = type;
    oscillator.frequency.value = frequency;
    envelope.gain.setValueAtTime(0.0001, at);
    envelope.gain.exponentialRampToValueAtTime(gain, at + 0.008);
    envelope.gain.exponentialRampToValueAtTime(0.0001, at + decay);
    oscillator.connect(envelope).connect(out);
    oscillator.start(at);
    oscillator.stop(at + decay + 0.05);
}

function noise(context: AudioContext, seconds: number): AudioBuffer {
    const buffer = context.createBuffer(
        1,
        Math.floor(context.sampleRate * seconds),
        context.sampleRate,
    );
    const data = buffer.getChannelData(0);

    for (let index = 0; index < data.length; index++) {
        data[index] = Math.random() * 2 - 1;
    }

    return buffer;
}

export const SOUNDS: Record<SoundId, Recipe> = {
    cristal: {
        name: 'Sino de cristal',
        seconds: 2.6,
        gain: 0.85,
        play(context, out, at) {
            const base = 1046.5;

            (
                [
                    [1, 0.5, 2.6],
                    [2.76, 0.18, 1.6],
                    [5.4, 0.08, 1.0],
                    [8.93, 0.035, 0.6],
                ] as const
            ).forEach(([multiple, gain, decay]) =>
                partial(context, out, at, base * multiple, gain, decay),
            );
        },
    },
    campainha: {
        name: 'Campainha suave',
        seconds: 2.6,
        gain: 1.1,
        play(context, out, at) {
            (
                [
                    [784, 0],
                    [659.3, 0.42],
                ] as const
            ).forEach(([frequency, delay]) => {
                partial(context, out, at + delay, frequency, 0.42, 1.9);
                partial(context, out, at + delay, frequency * 2, 0.07, 0.9);
                partial(context, out, at + delay, frequency * 3.01, 0.03, 0.5);
            });
        },
    },
    taca: {
        name: 'Taça de ressonância',
        seconds: 3.2,
        gain: 0.9,
        play(context, out, at) {
            (
                [
                    [220, 0.3, 3.2],
                    [221.6, 0.22, 3.0],
                    [528, 0.1, 2.4],
                    [529.5, 0.08, 2.2],
                    [880, 0.03, 1.4],
                ] as const
            ).forEach(([frequency, gain, decay]) =>
                partial(context, out, at, frequency, gain, decay),
            );
        },
    },
    pagina: {
        name: 'Virar de página',
        seconds: 1.0,
        gain: 1.25,
        play(context, out, at) {
            (
                [
                    [0, 0.32, 1800, 5200],
                    [0.36, 0.42, 1200, 4200],
                ] as const
            ).forEach(([delay, duration, from, to]) => {
                const source = context.createBufferSource();
                const filter = context.createBiquadFilter();
                const envelope = context.createGain();
                const start = at + delay;

                source.buffer = noise(context, duration);
                filter.type = 'bandpass';
                filter.Q.value = 0.8;
                filter.frequency.setValueAtTime(from, start);
                filter.frequency.exponentialRampToValueAtTime(
                    to,
                    start + duration,
                );
                envelope.gain.setValueAtTime(0.0001, start);
                envelope.gain.exponentialRampToValueAtTime(
                    0.5,
                    start + duration * 0.35,
                );
                envelope.gain.exponentialRampToValueAtTime(
                    0.0001,
                    start + duration,
                );
                source.connect(filter).connect(envelope).connect(out);
                source.start(start);
                source.stop(start + duration + 0.02);
            });
        },
    },
    gotas: {
        name: 'Gotas de água',
        seconds: 1.6,
        gain: 1.3,
        play(context, out, at) {
            (
                [
                    [0, 1180],
                    [0.38, 1480],
                    [0.9, 1320],
                ] as const
            ).forEach(([delay, frequency]) => {
                const oscillator = context.createOscillator();
                const envelope = context.createGain();
                const start = at + delay;

                oscillator.type = 'sine';
                oscillator.frequency.setValueAtTime(frequency * 0.6, start);
                oscillator.frequency.exponentialRampToValueAtTime(
                    frequency,
                    start + 0.07,
                );
                envelope.gain.setValueAtTime(0.0001, start);
                envelope.gain.exponentialRampToValueAtTime(0.35, start + 0.01);
                envelope.gain.exponentialRampToValueAtTime(
                    0.0001,
                    start + 0.32,
                );
                oscillator.connect(envelope).connect(out);
                oscillator.start(start);
                oscillator.stop(start + 0.4);
            });
        },
    },
};

export function isSoundPreference(value: unknown): value is SoundPreference {
    return (
        value === 'nenhum' ||
        (typeof value === 'string' &&
            Object.prototype.hasOwnProperty.call(SOUNDS, value))
    );
}

/**
 * Desbloqueia o áudio. Chamar SÓ dentro de um gesto do professor (clique em
 * «Iniciar», pré-escuta, «Ativar o som do fim»).
 */
export function unlockAudio(): boolean {
    const context = ensureContext();

    if (!context) {
        return false;
    }

    try {
        const buffer = context.createBuffer(1, 1, 22050);
        const source = context.createBufferSource();

        source.buffer = buffer;
        source.connect(context.destination);
        source.start(0);
    } catch {
        return false;
    }

    return context.state === 'running';
}

/** O áudio já está desbloqueado (não precisa de outro gesto para tocar). */
export function audioReady(): boolean {
    return !!audioContext && audioContext.state === 'running';
}

/**
 * Toca uma vez. Devolve `false` se o navegador não deixou (áudio por
 * desbloquear) — quem chama mostra a alternativa visual.
 */
export async function playSound(
    id: SoundPreference | string | null | undefined,
    volume = 0.55,
): Promise<boolean> {
    if (!id || id === 'nenhum') {
        return true;
    }

    const recipe = SOUNDS[id as SoundId];

    if (!recipe) {
        return false;
    }

    const context = ensureContext();

    if (!context) {
        return false;
    }

    if (context.state !== 'running') {
        try {
            await context.resume();
        } catch {
            // Sem gesto: o navegador recusa.
        }
    }

    if (context.state !== 'running') {
        return false;
    }

    const out = context.createGain();

    out.gain.value = Math.max(0, Math.min(1, volume)) * 0.9 * recipe.gain;
    out.connect(context.destination);
    recipe.play(context, out, context.currentTime + 0.03);

    return true;
}
