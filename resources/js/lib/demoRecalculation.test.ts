import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { buildBody, createRecalculator, originalCell, parsePoints, sendRecalculation, weightsTotal } from './demoRecalculation';
import type { DemoEditor, DemoRecalculationBody, DemoRecalculationResult, DemoSend } from './demoRecalculation';

const editor: DemoEditor = {
    scenario: 'portugues-7',
    maxChanges: 40,
    instruments: [{ key: 'opin', title: 'Texto de opinião', applied_on: '2026-12-03', items: [{ code: 'E1', label: 'Texto', points: 20, bonus: false }] }],
    cells: { opin: { s1: { E1: 15 }, s11: { E1: 'absent' } } },
    weights: { ORALIDADE: '20', LEITURA: '25', EDUCACAOLITERARIA: '20', ESCRITA: '20', GRAMATICA: '15' },
};

function result(tag: number): DemoRecalculationResult {
    return { sheet: { domains: [], students: [], scale: null }, instruments: [], domains: [], analysis: { global: {} as never, domains: {} }, changes: tag };
}

function body(points: number): DemoRecalculationBody {
    return { scenario: 'portugues-7', cells: [{ instrument: 'opin', student: 's1', item: 'E1', state: 'assessed', points }] };
}

describe('demoRecalculation — leitura dos campos', () => {
    it('lê vírgula ou ponto, até duas casas, e recusa o resto', () => {
        expect(parsePoints('19,5')).toBe(19.5);
        expect(parsePoints(' 7.25 ')).toBe(7.25);
        expect(parsePoints('7.125')).toBeNull();
        expect(parsePoints('-1')).toBeNull();
        expect(parsePoints('')).toBeNull();
        expect(parsePoints('dezanove')).toBeNull();
    });

    it('soma as ponderações sem erros de vírgula flutuante', () => {
        expect(weightsTotal({ a: '33,33', b: '33,33', c: '33,34' })).toBe(100);
        expect(weightsTotal({ a: '0.1', b: '0.2', c: '99.7' })).toBe(100);
        expect(weightsTotal({ a: 'x' })).toBeNull();
    });

    it('lê o valor de partida do cenário, e «por registar» quando não há célula', () => {
        expect(originalCell(editor, 'opin', 's1', 'E1')).toEqual({ state: 'assessed', points: 15 });
        expect(originalCell(editor, 'opin', 's11', 'E1')).toEqual({ state: 'absent', points: null });
        expect(originalCell(editor, 'opin', 's2', 'E1')).toEqual({ state: 'pending', points: null });
    });

    it('só envia pontos numa célula avaliada e só envia ponderações quando mudaram', () => {
        const built = buildBody(
            editor,
            [
                { instrument: 'opin', student: 's1', item: 'E1', state: 'assessed', points: 18 },
                { instrument: 'opin', student: 's2', item: 'E1', state: 'pending', points: null },
            ],
            null,
        );

        expect(built).toEqual({
            scenario: 'portugues-7',
            cells: [
                { instrument: 'opin', student: 's1', item: 'E1', state: 'assessed', points: 18 },
                { instrument: 'opin', student: 's2', item: 'E1', state: 'pending' },
            ],
        });
        expect(buildBody(editor, [], { ...editor.weights, GRAMATICA: '15,5' }).weights?.GRAMATICA).toBe(15.5);
    });
});

describe('demoRecalculation — o agendador', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    it('espera a pausa depois de uma alteração concluída e junta as seguidas num só pedido', async () => {
        const send = vi.fn<DemoSend>(async () => result(1));
        const onResult = vi.fn();
        const recalculator = createRecalculator(send, { onPending: vi.fn(), onResult, onError: vi.fn() }, 300);

        recalculator.schedule(body(10));
        recalculator.schedule(body(11));
        recalculator.schedule(body(12));
        expect(send).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(299);
        expect(send).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(1);
        expect(send).toHaveBeenCalledTimes(1);
        expect(send.mock.calls[0]?.[0]).toEqual(body(12));
        expect(onResult).toHaveBeenCalledTimes(1);
    });

    it('cancela o pedido anterior e descarta uma resposta antiga que chega depois da nova', async () => {
        const resolvers: ((value: DemoRecalculationResult) => void)[] = [];
        const signals: AbortSignal[] = [];
        const send = vi.fn(
            (_body: DemoRecalculationBody, signal: AbortSignal) =>
                new Promise<DemoRecalculationResult>((resolve) => {
                    signals.push(signal);
                    resolvers.push(resolve);
                }),
        );
        const onResult = vi.fn();
        const onError = vi.fn();
        const recalculator = createRecalculator(send, { onPending: vi.fn(), onResult, onError }, 0);

        const first = recalculator.now(body(10));
        const second = recalculator.now(body(11));

        expect(signals[0].aborted).toBe(true);
        expect(signals[1].aborted).toBe(false);

        // A resposta nova chega primeiro; a antiga chega depois e é ignorada.
        resolvers[1](result(2));
        resolvers[0](result(1));
        await Promise.all([first, second]);

        expect(onResult).toHaveBeenCalledTimes(1);
        expect(onResult).toHaveBeenCalledWith(result(2));
        expect(onError).not.toHaveBeenCalled();
    });

    it('«Repor» cancela o que estava agendado e o que estava em curso, e ignora a resposta que chegar', async () => {
        let resolveInFlight: (value: DemoRecalculationResult) => void = () => {};
        let inFlightSignal: AbortSignal | null = null;
        const send = vi.fn(
            (_body: DemoRecalculationBody, signal: AbortSignal) =>
                new Promise<DemoRecalculationResult>((resolve) => {
                    inFlightSignal = signal;
                    resolveInFlight = resolve;
                }),
        );
        const onResult = vi.fn();
        const recalculator = createRecalculator(send, { onPending: vi.fn(), onResult, onError: vi.fn() }, 300);

        const running = recalculator.now(body(10));
        recalculator.schedule(body(11));
        recalculator.reset();

        expect(inFlightSignal!.aborted).toBe(true);
        resolveInFlight(result(1));
        await running;
        await vi.advanceTimersByTimeAsync(1000);

        expect(send).toHaveBeenCalledTimes(1);
        expect(onResult).not.toHaveBeenCalled();
    });

    it('um cancelamento não é um erro a mostrar, uma recusa do servidor é', async () => {
        const onError = vi.fn();
        const abortError = new DOMException('cancelado', 'AbortError');
        const recalculator = createRecalculator(
            vi.fn().mockRejectedValueOnce(abortError).mockRejectedValueOnce(new Error('As ponderações têm de somar 100 %.')),
            { onPending: vi.fn(), onResult: vi.fn(), onError },
            0,
        );

        await recalculator.now(body(1));
        expect(onError).not.toHaveBeenCalled();

        await recalculator.now(body(2));
        expect(onError).toHaveBeenCalledWith(new Error('As ponderações têm de somar 100 %.'));
    });
});

describe('sendRecalculation — o motivo real de uma recusa', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    const body: DemoRecalculationBody = { scenario: 'portugues-7', cells: [] };

    it('uma recusa 403 com motivo (assinatura suspensa) diz esse motivo, não «Tente de novo»', async () => {
        const reason = 'Este módulo está temporariamente só para consulta — a assinatura da organização está suspensa. Reative a assinatura para voltar a alterar dados.';
        vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ message: reason }), { status: 403, headers: { 'Content-Type': 'application/json' } })));

        await expect(sendRecalculation(body, new AbortController().signal)).rejects.toMatchObject({ message: reason, status: 403 });
    });

    it('uma recusa 403 sem motivo legível diz que não há acesso; um erro do servidor continua a pedir nova tentativa', async () => {
        vi.stubGlobal('fetch', vi.fn(async () => new Response('', { status: 403 })));
        await expect(sendRecalculation(body, new AbortController().signal)).rejects.toMatchObject({ status: 403, message: 'Não tem acesso ao recálculo da demonstração nesta organização.' });

        vi.stubGlobal('fetch', vi.fn(async () => new Response('', { status: 500 })));
        await expect(sendRecalculation(body, new AbortController().signal)).rejects.toMatchObject({ status: 500, message: 'Não foi possível recalcular. Tente de novo.' });
    });
});
